<?php
/**
 * The gift card reads and writes (RadOSPOS models/Giftcard.php) on the shop's file. Every write is one
 * Db::transaction(). Deleting marks the card deleted (deleted = 1); the row stays for the sales that were paid with
 * it, as in RadOSPOS. The register (modules/sales, core/Pos) reads and charges the cards as it always has.
 */
final class Giftcard_store
{
    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /** Giftcard::get_info(): the card (not deleted) with its customer's names, or null */
    public function card(int $giftcard_id): ?array
    {
        return $this->db->row(
            'SELECT g.giftcard_id, g.giftcard_number, g.value, g.person_id, g.record_time, p.first_name, p.last_name
             FROM {giftcards} g LEFT JOIN {people} p ON p.person_id = g.person_id
             WHERE g.giftcard_id = :id AND g.deleted = 0',
            ['id' => $giftcard_id]
        );
    }

    /** Another card (deleted ones too: the unique key covers them, without regard to case) has this number */
    public function number_taken(string $number, ?int $giftcard_id): bool
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM {giftcards} WHERE giftcard_number = :n' . ($giftcard_id !== null ? ' AND giftcard_id != :id' : ''),
            ['n' => $number] + ($giftcard_id !== null ? ['id' => $giftcard_id] : [])
        ) > 0;
    }

    /**
     * Giftcards::view's next series number: the highest all-digit number (Giftcard::get_max_number, deleted cards
     * included) plus one; 1 when there is none
     */
    public function next_number(): string
    {
        $max = $this->db->value(
            "SELECT giftcard_number FROM {giftcards} WHERE giftcard_number != '' AND giftcard_number NOT GLOB '*[^0-9]*'
             ORDER BY length(ltrim(giftcard_number, '0')) DESC, ltrim(giftcard_number, '0') DESC LIMIT 1"
        );
        $digits = ltrim((string) ($max ?? '0'), '0');

        return self::plus_one($digits === '' ? '0' : $digits);
    }

    /** "999" -> "1000" on the digits (a long card number never turns into a float) */
    public static function plus_one(string $digits): string
    {
        $out = '';
        $carry = 1;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i] + $carry;
            $carry = intdiv($d, 10);
            $out = ($d % 10) . $out;
        }

        return ($carry > 0 ? (string) $carry : '') . $out;
    }

    /** A customer the gift card may be given to (Customers::suggest lists those not deleted) */
    public function customer(int $person_id): ?array
    {
        return $this->db->row(
            'SELECT c.person_id, p.first_name, p.last_name FROM {customers} c JOIN {people} p ON p.person_id = c.person_id WHERE c.person_id = :id AND c.deleted = 0',
            ['id' => $person_id]
        );
    }

    /**
     * Customer::get_search_suggestions($term, unique = true): names, "first last", email, phone and company, not
     * deleted, by last name, at most 25; the label "First Last [Company] [Phone]"
     * @return list<array{value: int, label: string}>
     */
    public function customer_suggestions(string $term): array
    {
        $like = ['t' => Office_rules::like($term)];
        $rows = $this->db->select(
            "SELECT c.person_id, p.first_name, p.last_name, p.phone_number, c.company_name
             FROM {customers} c JOIN {people} p ON p.person_id = c.person_id
             WHERE c.deleted = 0 AND (p.first_name LIKE :t ESCAPE '!' OR p.last_name LIKE :t ESCAPE '!'
                OR (p.first_name || ' ' || p.last_name) LIKE :t ESCAPE '!' OR p.email LIKE :t ESCAPE '!'
                OR p.phone_number LIKE :t ESCAPE '!' OR c.company_name LIKE :t ESCAPE '!')
             ORDER BY p.last_name, c.person_id LIMIT 25",
            $like
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'value' => (int) $row['person_id'],
                'label' => $row['first_name'] . ' ' . $row['last_name'] . (!empty($row['company_name']) ? ' [' . $row['company_name'] . ']' : '') . (!empty($row['phone_number']) ? ' [' . $row['phone_number'] . ']' : ''),
            ];
        }

        return $out;
    }

    /**
     * Giftcard::save(): a new card ($giftcard_id null) or the changed one; record_time is the time of the save, as
     * Giftcards::save sets it. A new card without a number gets one made by $make_number inside the same transaction.
     * @param array{giftcard_number: ?string, value: int, person_id: ?int} $card
     * @param callable(callable(string): bool): string $make_number
     * @return array{giftcard_id: int, giftcard_number: string}
     */
    public function save(?int $giftcard_id, array $card, string $now, ?callable $make_number = null): array
    {
        return $this->db->transaction(function (object $db) use ($giftcard_id, $card, $now, $make_number): array {
            if ($card['giftcard_number'] === null) {
                $card['giftcard_number'] = ($make_number)(fn (string $n): bool => $this->number_taken($n, null));
            }
            $row = ['record_time' => $now, 'giftcard_number' => $card['giftcard_number'], 'value' => $card['value'], 'person_id' => $card['person_id']];
            if ($giftcard_id !== null && $this->card($giftcard_id) !== null) {
                $db->update('giftcards', $row, 'giftcard_id = :id', ['id' => $giftcard_id]);
            } else {
                $giftcard_id = $db->insert('giftcards', $row + ['deleted' => 0]);
            }

            return ['giftcard_id' => $giftcard_id, 'giftcard_number' => $card['giftcard_number']];
        });
    }

    /** Giftcard::delete_list(): the ticked cards marked deleted, in one transaction */
    public function delete(array $giftcard_ids): int
    {
        if ($giftcard_ids === []) {
            return 0;
        }

        return $this->db->transaction(function (object $db) use ($giftcard_ids): int {
            $done = 0;
            foreach ($giftcard_ids as $id) {
                $done += $db->exec('UPDATE {giftcards} SET deleted = 1 WHERE giftcard_id = :id AND deleted = 0', ['id' => (int) $id]);
            }

            return $done;
        });
    }
}
