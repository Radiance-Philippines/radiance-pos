<?php
/**
 * Office > Phones' list (#194, #273), for the page (modules/phones) and a paired device (GET sync/office/phones): the
 * shop's people (not deleted, not Radiance support) with their phone now and their phone waiting for approval,
 * whoever has one waiting first. core/Phones::of() and waiting_of() give no key and no push token.
 */
final class Phone_list
{
    /** @return list<array{person_id: int, name: string, username: string, phone: ?array<string, mixed>, waiting: ?array<string, mixed>}> */
    public static function people(object $db): array
    {
        $rows = $db->select('SELECT e.person_id, e.username, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id'
            . ' WHERE e.deleted = 0' . \Radiance\Support::not_sql($db, 'e.person_id') . ' ORDER BY p.first_name, p.last_name');
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'person_id' => (int) $r['person_id'],
                'name' => trim((string) $r['first_name'] . ' ' . (string) $r['last_name']),
                'username' => (string) $r['username'],
                'phone' => \Radiance\Phones::of($db, (int) $r['person_id']),
                'waiting' => \Radiance\Phones::waiting_of($db, (int) $r['person_id']),
            ];
        }
        // stable: the alphabetical order inside each group
        usort($out, static fn (array $a, array $b): int => ($b['waiting'] !== null) <=> ($a['waiting'] !== null));

        return $out;
    }

    /** @return array{person_id: int, name: string}|null one of the shop's people (not Radiance support) */
    public static function person(object $db, int $id): ?array
    {
        foreach (self::people($db) as $p) {
            if ($p['person_id'] === $id) {
                return $p;
            }
        }

        return null;
    }
}
