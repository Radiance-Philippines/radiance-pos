<?php
/**
 * The {people} row behind a customer, supplier or employee (RadOSPOS models/Person.php): written inside the caller's
 * Db::transaction(), so the person and the customer / supplier / employee row are saved together or not at all.
 */
final class People_store
{
    /** The {people} columns a form may write */
    public const COLUMNS = ['first_name', 'last_name', 'gender', 'email', 'phone_number', 'address_1', 'address_2', 'city', 'state', 'zip', 'country', 'comments'];

    /**
     * Person::save: a new row when $person_id is null, else that row updated
     * @param object $db modules/db Db
     * @param array<string, mixed> $person People_rules::parse()'s person
     * @return int the person id
     */
    public static function save(object $db, ?int $person_id, array $person): int
    {
        $row = array_intersect_key($person, array_flip(self::COLUMNS));
        if ($person_id === null) {
            return $db->insert('people', $row);
        }
        $db->update('people', $row, 'person_id = :id', ['id' => $person_id]);

        return $person_id;
    }

    /** The people ids of a posted selection (ids[]), whole numbers above 0, each once */
    public static function ids(array $source): array
    {
        $ids = is_array($source['ids'] ?? null) ? $source['ids'] : [];

        return array_values(array_unique(array_filter(array_map(static fn ($v): int => is_scalar($v) && ctype_digit((string) $v) ? (int) $v : 0, $ids), static fn (int $id): bool => $id > 0)));
    }
}
