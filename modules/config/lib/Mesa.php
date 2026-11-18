<?php
namespace RposConfig;

/**
 * Settings > Table (Mesa): the floor's areas and tables (#392, T2; docs/KITCHEN.md section 2). The rules and the writes
 * behind the tab, no framework: the web (Config::mesa_*) and the tests call them the same way.
 * - Areas ("Main hall", "Terrace"): a name (at most 30 characters, one of each among the active ones, case aside), an
 *   order (sort), archived with `deleted` (archive by default, never deleted). An area that still has active tables is not
 *   archived (move or archive them first), and the last active area stays.
 * - Tables: a name (at most 30 characters, the column's varchar(30); no "_", as the tab has always said; unique among the
 *   active tables, case aside), an area, seats (a whole number 1 to SEATS_MAX), a shape (round, square, long), the order
 *   inside the area (sort).
 * - A table is never deleted: it is archived (deleted = 1), so a sale that names it (sales.dinner_table_id, a RESTRICT
 *   foreign key) keeps its table, its name and its area. Restoring one whose name an active table has taken is refused.
 * Errors are `field => [language key, [arguments]]` (the tab's forms print them with rpos_t). Every write is one
 * transaction and goes in the activity log (settings.saved).
 */
final class Mesa
{
    /** A name fits the column (dinner_tables.name is varchar(30)), an area's the same */
    public const NAME_MAX = 30;
    /** The most seats one table takes (the design's "upper limit, to confirm") */
    public const SEATS_MAX = 99;
    public const SHAPES = ['round', 'square', 'long'];

    // ------------------------------------------------------------------ reads

    /**
     * The areas with their number of active tables, in their order
     * @return list<array{area_id: int, name: string, sort: int, deleted: int, tables: int}>
     */
    public static function areas(object $db, bool $archived = false): array
    {
        $rows = $db->select('SELECT a.area_id, a.name, a.sort, a.deleted,
                (SELECT COUNT(*) FROM {dinner_tables} t WHERE t.area_id = a.area_id AND t.deleted = 0) AS tables
            FROM {rpos_table_areas} a WHERE a.deleted = :d ORDER BY a.sort, a.area_id', ['d' => $archived ? 1 : 0]);

        return array_map(static fn (array $r): array => ['area_id' => (int) $r['area_id'], 'name' => (string) $r['name'], 'sort' => (int) $r['sort'],
            'deleted' => (int) $r['deleted'], 'tables' => (int) $r['tables']], $rows);
    }

    /** @return array{area_id: int, name: string, sort: int, deleted: int}|null */
    public static function area(object $db, int $id): ?array
    {
        $r = $db->row('SELECT area_id, name, sort, deleted FROM {rpos_table_areas} WHERE area_id = :id', ['id' => $id]);

        return $r === null ? null : ['area_id' => (int) $r['area_id'], 'name' => (string) $r['name'], 'sort' => (int) $r['sort'], 'deleted' => (int) $r['deleted']];
    }

    /** @return array{dinner_table_id: int, name: string, area_id: ?int, seats: int, shape: string, sort: int, deleted: int}|null */
    public static function table(object $db, int $id): ?array
    {
        $r = $db->row('SELECT dinner_table_id, name, area_id, seats, shape, sort, deleted FROM {dinner_tables} WHERE dinner_table_id = :id', ['id' => $id]);
        if ($r === null) {
            return null;
        }

        return ['dinner_table_id' => (int) $r['dinner_table_id'], 'name' => (string) $r['name'], 'area_id' => $r['area_id'] === null ? null : (int) $r['area_id'],
            'seats' => (int) $r['seats'], 'shape' => (string) $r['shape'], 'sort' => (int) $r['sort'], 'deleted' => (int) $r['deleted']];
    }

    /** Sales that name the table: any is a reason it is archived, never deleted */
    public static function sales(object $db, int $table_id): int
    {
        return (int) $db->value('SELECT COUNT(*) FROM {sales} WHERE dinner_table_id = :id', ['id' => $table_id]);
    }

    /** An active area (not archived) has this name, another than $except */
    public static function area_name_taken(object $db, string $name, ?int $except = null): bool
    {
        return (int) $db->value('SELECT COUNT(*) FROM {rpos_table_areas} WHERE deleted = 0 AND name = :n COLLATE NOCASE AND area_id <> :id', ['n' => $name, 'id' => $except ?? 0]) > 0;
    }

    /** An active table has this name, another than $except */
    public static function table_name_taken(object $db, string $name, ?int $except = null): bool
    {
        return (int) $db->value('SELECT COUNT(*) FROM {dinner_tables} WHERE deleted = 0 AND name = :n COLLATE NOCASE AND dinner_table_id <> :id', ['n' => $name, 'id' => $except ?? 0]) > 0;
    }

    // ------------------------------------------------------------------ the checks (pure)

    /**
     * An area's name
     * @return array{name: string, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse_area(array $post, callable $taken): array
    {
        $name = self::text($post, 'name');
        $errors = [];
        if ($name === '') {
            $errors['name'] = ['rpos_mesa_area_required', []];
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'] = ['rpos_mesa_too_long', [(string) self::NAME_MAX]];
        } elseif ($taken($name)) {
            $errors['name'] = ['rpos_mesa_area_duplicate', [$name]];
        }

        return ['name' => $name, 'errors' => $errors];
    }

    /**
     * A table's form: name, area, seats, shape
     * @param list<int> $area_ids the active areas
     * @return array{table: array{name: string, area_id: int, seats: int, shape: string}, values: array<string, string>, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public static function parse_table(array $post, array $area_ids, callable $taken): array
    {
        $name = self::text($post, 'name');
        $area = self::text($post, 'area_id');
        $seats = self::text($post, 'seats');
        $shape = self::text($post, 'shape');
        $errors = [];
        if ($name === '') {
            $errors['name'] = ['rpos_mesa_required', []];
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'] = ['rpos_mesa_too_long', [(string) self::NAME_MAX]];
        } elseif (str_contains($name, '_')) {
            $errors['name'] = ['rpos_mesa_invalid_chars', []];
        } elseif ($taken($name)) {
            $errors['name'] = ['rpos_mesa_duplicate', [$name]];
        }
        if (!ctype_digit($area) || !in_array((int) $area, $area_ids, true)) {
            $errors['area_id'] = ['rpos_mesa_area_choose', []];
        }
        if (!ctype_digit($seats) || (int) $seats < 1 || (int) $seats > self::SEATS_MAX || strlen($seats) > 3) {
            $errors['seats'] = ['rpos_mesa_seats_range', [(string) self::SEATS_MAX]];
        }
        if (!in_array($shape, self::SHAPES, true)) {
            $errors['shape'] = ['rpos_mesa_shape_choose', []];
        }

        return ['table' => ['name' => $name, 'area_id' => ctype_digit($area) ? (int) $area : 0, 'seats' => ctype_digit($seats) && strlen($seats) <= 3 ? (int) $seats : 0,
            'shape' => in_array($shape, self::SHAPES, true) ? $shape : 'square'],
            'values' => ['name' => $name, 'area_id' => $area, 'seats' => $seats, 'shape' => $shape], 'errors' => $errors];
    }

    private static function text(array $post, string $key): string
    {
        return is_string($post[$key] ?? null) ? trim($post[$key]) : '';
    }

    // ------------------------------------------------------------------ writes: areas

    /** @return int the area's id (a new one goes last) */
    public static function save_area(object $db, ?int $id, string $name, ?int $person_id = null): int
    {
        return (int) $db->transaction(static function ($db) use ($id, $name, $person_id): int {
            if ($id !== null && self::area($db, $id) !== null) {
                $before = self::area($db, $id);
                $db->update('rpos_table_areas', ['name' => $name], 'area_id = :id', ['id' => $id]);
                \Radiance\Activity::log($db, 'settings.saved', 'rpos_table_areas', $id, $name, ['area' => $before['name']], ['area' => $name], $person_id);

                return $id;
            }
            $sort = (int) $db->value('SELECT COALESCE(MAX(sort), 0) FROM {rpos_table_areas}') + 1;
            $new = $db->insert('rpos_table_areas', ['name' => $name, 'sort' => $sort, 'deleted' => 0]);
            \Radiance\Activity::log($db, 'settings.saved', 'rpos_table_areas', $new, $name, null, ['area' => $name], $person_id);

            return $new;
        });
    }

    /**
     * An active area one place earlier ($by -1) or later (+1) in the order; the order is written 1..n first, so equal values
     * never stay. @return bool whether it moved
     */
    public static function move_area(object $db, int $id, int $by): bool
    {
        return (bool) $db->transaction(static function ($db) use ($id, $by): bool {
            $ids = array_column(self::areas($db), 'area_id');
            $at = array_search($id, $ids, true);
            if ($at === false) {
                return false;
            }
            $to = $at + ($by < 0 ? -1 : 1);
            if ($to < 0 || $to >= count($ids)) {
                return false;
            }
            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
            foreach ($ids as $i => $area_id) {
                $db->update('rpos_table_areas', ['sort' => $i + 1], 'area_id = :id AND sort <> :s', ['id' => $area_id, 's' => $i + 1]);
            }

            return true;
        });
    }

    /**
     * Archive an area; its history (the tables' areas, sales) stays
     * @throws \DomainException 'missing', 'last' (the only active area) or 'tables' (active tables are still in it)
     */
    public static function archive_area(object $db, int $id, ?int $person_id = null): string
    {
        return (string) $db->transaction(static function ($db) use ($id, $person_id): string {
            $area = self::area($db, $id);
            if ($area === null || $area['deleted'] === 1) {
                throw new \DomainException('missing');
            }
            if (count(self::areas($db)) < 2) {
                throw new \DomainException('last');
            }
            if ((int) $db->value('SELECT COUNT(*) FROM {dinner_tables} WHERE area_id = :id AND deleted = 0', ['id' => $id]) > 0) {
                throw new \DomainException('tables');
            }
            $db->update('rpos_table_areas', ['deleted' => 1], 'area_id = :id', ['id' => $id]);
            \Radiance\Activity::log($db, 'settings.saved', 'rpos_table_areas', $id, $area['name'], ['archived' => 0], ['archived' => 1], $person_id);

            return $area['name'];
        });
    }

    /**
     * Restore an archived area, last in the order
     * @throws \DomainException 'missing' or 'taken' (an active area has the name now)
     */
    public static function restore_area(object $db, int $id, ?int $person_id = null): string
    {
        return (string) $db->transaction(static function ($db) use ($id, $person_id): string {
            $area = self::area($db, $id);
            if ($area === null || $area['deleted'] === 0) {
                throw new \DomainException('missing');
            }
            if (self::area_name_taken($db, $area['name'], $id)) {
                throw new \DomainException('taken');
            }
            $sort = (int) $db->value('SELECT COALESCE(MAX(sort), 0) FROM {rpos_table_areas} WHERE deleted = 0') + 1;
            $db->update('rpos_table_areas', ['deleted' => 0, 'sort' => $sort], 'area_id = :id', ['id' => $id]);
            \Radiance\Activity::log($db, 'settings.saved', 'rpos_table_areas', $id, $area['name'], ['archived' => 1], ['archived' => 0], $person_id);

            return $area['name'];
        });
    }

    // ------------------------------------------------------------------ writes: tables

    /**
     * @param array{name: string, area_id: int, seats: int, shape: string} $table checked by parse_table
     * @return int the table's id (a new one goes last in its area; a changed area puts it last in the new one)
     */
    public static function save_table(object $db, ?int $id, array $table, ?int $person_id = null): int
    {
        return (int) $db->transaction(static function ($db) use ($id, $table, $person_id): int {
            $before = $id !== null ? self::table($db, $id) : null;
            $last = static fn (): int => (int) $db->value('SELECT COALESCE(MAX(sort), 0) FROM {dinner_tables} WHERE area_id = :a', ['a' => $table['area_id']]) + 1;
            if ($before !== null) {
                $row = $table + ['sort' => $before['area_id'] === $table['area_id'] ? $before['sort'] : $last()];
                $db->update('dinner_tables', $row, 'dinner_table_id = :id', ['id' => $id]);
                $new = (int) $id;
            } else {
                $new = $db->insert('dinner_tables', $table + ['status' => 0, 'sort' => $last(), 'deleted' => 0]);
            }
            \Radiance\Activity::log($db, 'settings.saved', 'dinner_tables', $new, $table['name'], $before === null ? null : ['table' => $before], ['table' => $table], $person_id);

            return $new;
        });
    }

    /**
     * The ticked tables to Archived (deleted = 1). Never a DELETE: a table with sales keeps its row, and so does one without
     * (archive by default; what an archived table was stays readable, its name free to reuse)
     * @param list<int> $ids
     * @return int how many were archived
     */
    public static function archive_tables(object $db, array $ids, ?int $person_id = null): int
    {
        return (int) $db->transaction(static function ($db) use ($ids, $person_id): int {
            $done = [];
            foreach ($ids as $id) {
                $table = self::table($db, $id);
                if ($table !== null && $table['deleted'] === 0) {
                    $db->update('dinner_tables', ['deleted' => 1], 'dinner_table_id = :id', ['id' => $id]);
                    $done[] = $table['name'];
                }
            }
            if ($done !== []) {
                \Radiance\Activity::log($db, 'settings.saved', 'dinner_tables', '', implode('; ', $done), ['archived' => 0], ['archived' => 1], $person_id);
            }

            return count($done);
        });
    }

    /**
     * The ticked archived tables back to Active; one whose name an active table has now, or whose area is archived, stays
     * archived and is named
     * @param list<int> $ids
     * @return array{restored: int, refused: list<string>}
     */
    public static function restore_tables(object $db, array $ids, ?int $person_id = null): array
    {
        return $db->transaction(static function ($db) use ($ids, $person_id): array {
            $done = [];
            $refused = [];
            foreach ($ids as $id) {
                $table = self::table($db, $id);
                if ($table === null || $table['deleted'] === 0) {
                    continue;
                }
                $area = $table['area_id'] !== null ? self::area($db, $table['area_id']) : null;
                if (self::table_name_taken($db, $table['name'], $id) || ($area !== null && $area['deleted'] === 1)) {
                    $refused[] = $table['name'];
                    continue;
                }
                $db->update('dinner_tables', ['deleted' => 0], 'dinner_table_id = :id', ['id' => $id]);
                $done[] = $table['name'];
            }
            if ($done !== []) {
                \Radiance\Activity::log($db, 'settings.saved', 'dinner_tables', '', implode('; ', $done), ['archived' => 1], ['archived' => 0], $person_id);
            }

            return ['restored' => count($done), 'refused' => $refused];
        });
    }

    /**
     * The ticked active tables into an active area, last in its order
     * @param list<int> $ids
     * @return int how many moved
     */
    public static function move_tables(object $db, array $ids, int $area_id, ?int $person_id = null): int
    {
        return (int) $db->transaction(static function ($db) use ($ids, $area_id, $person_id): int {
            $area = self::area($db, $area_id);
            if ($area === null || $area['deleted'] === 1) {
                return 0;
            }
            $done = [];
            foreach ($ids as $id) {
                $table = self::table($db, $id);
                if ($table !== null && $table['deleted'] === 0 && $table['area_id'] !== $area_id) {
                    $sort = (int) $db->value('SELECT COALESCE(MAX(sort), 0) FROM {dinner_tables} WHERE area_id = :a', ['a' => $area_id]) + 1;
                    $db->update('dinner_tables', ['area_id' => $area_id, 'sort' => $sort], 'dinner_table_id = :id', ['id' => $id]);
                    $done[] = $table['name'];
                }
            }
            if ($done !== []) {
                \Radiance\Activity::log($db, 'settings.saved', 'dinner_tables', '', implode('; ', $done), null, ['area' => $area['name']], $person_id);
            }

            return count($done);
        });
    }
}
