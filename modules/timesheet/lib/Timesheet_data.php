<?php
use Radiance\TimeClock;

/**
 * Office > Timesheet's data and its two fixes (#273), for the page (modules/timesheet) and for a paired device (GET
 * sync/office/timesheet, POST sync/office/punches/<id>/void and sync/office/punches/add): the range asked for, the
 * shop's people and branches, the punches the clock refused, a punch voided with its reason, a missed punch added.
 * Each fix goes in the activity log as clock.fix by $by.
 */
final class Timesheet_data
{
    /**
     * from, to (Y-m-d) and the branch (null: all) of a request; the last 7 days to today by default
     * @param array<string, mixed> $in the request's own values (from, to, location)
     * @param array<int, string> $branches
     * @return array{0: string, 1: string, 2: ?int}
     */
    public static function range(array $in, string $today, array $branches): array
    {
        $valid = static fn (mixed $d): ?string => is_string($d) && DateTimeImmutable::createFromFormat('!Y-m-d', $d) !== false ? $d : null;
        $to = $valid($in['to'] ?? null) ?? $today;
        $from = $valid($in['from'] ?? null) ?? date('Y-m-d', strtotime($to . ' -6 days'));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $location = (int) ($in['location'] ?? 0);

        return [$from, $to, isset($branches[$location]) ? $location : null];
    }

    /** @return list<array<string, mixed>> the punches the clock refused in the range, the latest 100 */
    public static function refusals(object $db, string $from, string $to, ?int $location): array
    {
        return $db->select('SELECT person_id, location_id, at, reason, distance FROM {rpos_punch_refusals} WHERE at >= :from AND at < :to' . ($location !== null ? ' AND location_id = :l' : '') . ' ORDER BY refusal_id DESC LIMIT 100',
            ['from' => $from . ' 00:00:00', 'to' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00'] + ($location !== null ? ['l' => $location] : []));
    }

    /** @return array<int, string> the shop's people (not Radiance support): person_id => name */
    public static function people(object $db): array
    {
        $out = [];
        foreach ($db->select('SELECT e.person_id, p.first_name, p.last_name FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE 1 = 1' . \Radiance\Support::not_sql($db, 'e.person_id') . ' ORDER BY p.first_name, p.last_name') as $r) {
            $out[(int) $r['person_id']] = trim((string) $r['first_name'] . ' ' . (string) $r['last_name']);
        }

        return $out;
    }

    /** @return array<int, string> the branches not archived: location_id => name */
    public static function branches(object $db): array
    {
        $out = [];
        foreach ($db->select('SELECT location_id, location_name FROM {stock_locations} WHERE deleted = 0 ORDER BY location_id') as $r) {
            $out[(int) $r['location_id']] = (string) $r['location_name'];
        }

        return $out;
    }

    /**
     * A punch voided with its reason (once): the person it was about, or null when there is nothing to void (no such
     * punch, no reason, voided already)
     */
    public static function void(object $db, int $punch_id, string $reason, int $by, string $now): ?int
    {
        $punch = $db->row('SELECT punch_id, person_id, location_id, kind, at FROM {rpos_punches} WHERE punch_id = :id', ['id' => $punch_id]);
        $reason = trim($reason);
        if ($punch === null || $reason === '' || (int) $db->value("SELECT COUNT(*) FROM {rpos_punch_fixes} WHERE punch_id = :id AND kind = 'void'", ['id' => $punch_id]) > 0) {
            return null;
        }
        TimeClock::fix($db, $punch_id, (int) $punch['person_id'], (int) $punch['location_id'], 'void', (string) $punch['at'], $reason, $by, $now);
        \Radiance\Activity::log($db, 'clock.fix', 'rpos_punches', (string) $punch_id, (self::people($db)[(int) $punch['person_id']] ?? '') . ' · ' . $punch['kind'] . ' ' . $punch['at'] . ' · ' . $reason, null, null, $by);

        return (int) $punch['person_id'];
    }

    /** A missed punch added (in or out, at a time not ahead of now, with its reason): true when added */
    public static function add(object $db, int $person_id, int $location_id, string $kind, string $date, string $time, string $reason, int $by, string $now): bool
    {
        $kind = in_array($kind, ['in', 'out'], true) ? $kind : '';
        $reason = trim($reason);
        $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time);
        $people = self::people($db);
        if (!isset($people[$person_id]) || !isset(self::branches($db)[$location_id]) || $kind === '' || $at === false || $reason === '' || $at->format('Y-m-d H:i:s') > $now) {
            return false;
        }
        TimeClock::fix($db, null, $person_id, $location_id, $kind, $at->format('Y-m-d H:i:s'), $reason, $by, $now);
        \Radiance\Activity::log($db, 'clock.fix', 'employees', (string) $person_id, $people[$person_id] . ' · + ' . $kind . ' ' . $at->format('Y-m-d H:i') . ' · ' . $reason, null, null, $by);

        return true;
    }
}
