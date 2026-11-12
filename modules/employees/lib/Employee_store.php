<?php
require_once dirname(__DIR__, 2) . '/people/lib/People_store.php';

/**
 * The employee writes: the person, the employee and the grants in one Db::transaction()
 * (the grants are replaced by the form's), and the delete (the grants removed, the employee
 * marked deleted). Password hashes are written here and never read back to a page. Each also
 * writes Radiance ID's outbox in its transaction while the shop's switch is on (#321,
 * core/RadianceIdOutbox).
 */
final class Employee_store
{
    /** @param object $db modules/db Db */
    public function __construct(private object $db)
    {
    }

    /** Employee::get_info: the employee with its person, or null (the password hash is left out) */
    public function employee(int $person_id): ?array
    {
        return $this->db->row(
            'SELECT e.person_id, e.username, e.deleted, e.hash_version, e.language, e.language_code, p.first_name, p.last_name, p.gender,
                    p.phone_number, p.email, p.address_1, p.address_2, p.city, p.state, p.zip, p.country, p.comments
             FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE e.person_id = :id',
            ['id' => $person_id]
        );
    }

    /** @return array<string, string> permission => menu group */
    public function grants(int $person_id): array
    {
        return array_map('strval', array_column($this->db->select('SELECT permission_id, menu_group FROM {grants} WHERE person_id = :id', ['id' => $person_id]), 'menu_group', 'permission_id'));
    }

    /** Employee::username_exists: another employee (deleted ones too) has this username (case-insensitive, as MySQL) */
    public function username_taken(string $username, ?int $person_id): bool
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM {employees} WHERE username = :u' . ($person_id !== null ? ' AND person_id != :id' : ''),
            ['u' => $username] + ($person_id !== null ? ['id' => $person_id] : [])
        ) > 0;
    }

    /**
     * Module::get_all_modules; $all_features: as if the admin had every feature on (a job's grants given in full, #342)
     * @return list<array{module_id: string, sort: int}>
     */
    public function modules(bool $all_features = false): array
    {
        $modules = $this->db->select('SELECT module_id, sort FROM {modules} ORDER BY sort, module_id');
        // a module of a feature the admin has off for the shop (#326, core/Features): not on the form, so whoever holds it
        // keeps it (Employee_rules::parse_grants keeps what the form does not list), and has it again when it's back
        if (!$all_features) {
            $modules = array_values(array_filter($modules, static fn (array $m): bool => \Radiance\Features::module_on((string) $m['module_id'])));
        }

        // item attributes hidden (#155): not on the form either
        return \Radiance\ItemAttributes::shown() ? $modules : array_values(array_filter($modules, static fn (array $m): bool => $m['module_id'] !== 'attributes'));
    }

    /** @return array<string, string> every permission => its module (Module::get_all_permissions) */
    public function permissions(): array
    {
        return array_map('strval', array_column($this->db->select('SELECT permission_id, module_id FROM {permissions}'), 'module_id', 'permission_id'));
    }

    /**
     * The permissions the form offers: all but an archived stock location's (#123: nobody is given a branch that no one
     * works in; who held it keeps it, as a permission the form does not list stays as it was, Employee_rules::parse_grants).
     * $all_features: as if the admin had every feature on (a job's grants given in full, #342), the shop's own e-wallets
     * switch read as it is
     * @return array<string, string> permission => its module
     */
    public function offered_permissions(bool $all_features = false): array
    {
        $offered = array_map('strval', array_column($this->db->select('SELECT p.permission_id, p.module_id FROM {permissions} p
            LEFT JOIN {stock_locations} l ON l.location_id = p.location_id WHERE p.location_id IS NULL OR l.deleted = 0'), 'module_id', 'permission_id'));

        // e-wallets off (#212, core/Wallets): "Cash-in and cash-out" is not offered, so whoever holds it keeps it
        if (!($all_features ? \Radiance\Wallets::switched_on($this->db) : \Radiance\Wallets::on($this->db))) {
            unset($offered[\Radiance\Wallets::PERMISSION]);
        }
        // a feature the admin has off for the shop (#326, core/Features): its permissions are not offered (Expenses'
        // report too), so whoever holds them keeps them
        if (!$all_features) {
            $offered = array_filter($offered, static fn (string $module, int|string $permission): bool => \Radiance\Features::module_on($module) && \Radiance\Features::permission_on((string) $permission),
                ARRAY_FILTER_USE_BOTH);
        }

        // item attributes hidden (#155): the Attributes permission is not offered, so whoever holds it keeps it
        return \Radiance\ItemAttributes::shown() ? $offered : array_filter($offered, static fn (string $module): bool => $module !== 'attributes');
    }

    /**
     * A branch's permission => its branch (#177: the tab's "Which branch?" names the branch, not the permission: the
     * first branch's permissions are sales_stock / items_stock, so it would read "Stock" whatever its name)
     * @return array<string, int>
     */
    public function locations(): array
    {
        return array_map('intval', array_column($this->db->select('SELECT permission_id, location_id FROM {permissions} WHERE location_id IS NOT NULL'), 'location_id', 'permission_id'));
    }

    /** @return array<int, string> the shop's branches (not archived): location_id => name, in their order */
    public function branches(): array
    {
        return array_map('strval', array_column($this->db->select('SELECT location_id, location_name FROM {stock_locations} WHERE deleted = 0 ORDER BY location_id'), 'location_name', 'location_id'));
    }

    /**
     * Employee::save_employee: $person_id null (or not an employee) adds one
     * @param array<string, mixed> $employee username, language, and password + hash_version when one was typed
     * @param array<string, string> $grants permission => menu group, replacing the employee's
     * @param int|null $by who saves it, in the activity log (null: the session's person; a paired device names its person)
     * @return int the employee's person id
     */
    public function save(?int $person_id, array $person, array $employee, array $grants, ?int $by = null): int
    {
        return $this->db->transaction(function (object $db) use ($person_id, $person, $employee, $grants, $by): int {
            if ($person_id !== null && $this->employee($person_id) === null) {
                $person_id = null;
            }
            $new = $person_id === null;
            $before = $new ? null : ['employee' => array_intersect_key((array) $this->employee($person_id), array_flip(['username', 'language_code', 'language', 'deleted'])), 'grants' => array_keys($this->grants($person_id))];
            // Radiance ID's copy (#321, core/RadianceIdOutbox: only while the shop's switch is on): the account before
            $mirrored = $new ? null : \Radiance\RadianceIdOutbox::snapshot($db, $person_id);
            $person_id = People_store::save($db, $person_id, $person);
            if ($new) {
                $db->insert('employees', ['person_id' => $person_id, 'deleted' => 0] + $employee + ['hash_version' => 2]);
            } else {
                $db->update('employees', $employee, 'person_id = :id', ['id' => $person_id]);
            }
            if (isset($employee['password'])) {
                // a password set: its date for the devices' 30 days, the person's device tokens ended (core/Passkeys)
                \Radiance\Passkeys::password_changed($db, $person_id, time());
            }
            $db->exec('DELETE FROM {grants} WHERE person_id = :id', ['id' => $person_id]);
            foreach ($grants as $permission => $menu_group) {
                $db->insert('grants', ['permission_id' => (string) $permission, 'person_id' => $person_id, 'menu_group' => $menu_group]);
            }
            // the activity log (#97): who got or lost which permission, a username or password changed (never the password)
            $added = array_values(array_diff(array_map('strval', array_keys($grants)), $before['grants'] ?? []));
            $removed = array_values(array_diff($before['grants'] ?? [], array_map('strval', array_keys($grants))));
            \Radiance\Activity::log($db, 'employee.saved', 'employees', $person_id, (string) ($employee['username'] ?? $before['employee']['username'] ?? '') . ($new ? ' (new)' : '') . ($added !== [] ? ' · +' . implode(', +', $added) : '') . ($removed !== [] ? ' · −' . implode(', −', $removed) : '') . (isset($employee['password']) ? ' · password changed' : ''),
                $before, ['employee' => array_diff_key($employee, array_flip(['password', 'hash_version'])), 'grants' => array_map('strval', array_keys($grants)), 'password_changed' => isset($employee['password'])], $by);
            // ... and what changed in it, in this transaction: made (or back), renamed, password_set, updated (name, email)
            \Radiance\RadianceIdOutbox::changed($db, $person_id, $mirrored, time());

            return $person_id;
        });
    }

    /** Employee::delete_list: their grants removed and the employees marked deleted, all or none ($by: as save()'s) */
    public function delete(array $person_ids, ?int $by = null): int
    {
        if ($person_ids === []) {
            return 0;
        }

        return $this->db->transaction(function (object $db) use ($person_ids, $by): int {
            $done = 0;
            foreach ($person_ids as $id) {
                $mirrored = \Radiance\RadianceIdOutbox::snapshot($db, (int) $id);
                \Radiance\Activity::log($db, 'employee.deleted', 'employees', (int) $id, (string) ($this->employee((int) $id)['username'] ?? ''), ['grants' => array_keys($this->grants((int) $id))], ['deleted' => 1], $by);
                $db->exec('DELETE FROM {grants} WHERE person_id = :id', ['id' => (int) $id]);
                $done += $db->exec('UPDATE {employees} SET deleted = 1 WHERE person_id = :id', ['id' => (int) $id]);
                // their Google link goes with them (core/GoogleLinks: removed, never deleted; its Google sign-ins end)
                if (\Radiance\GoogleLinks::ready($db)) {
                    \Radiance\GoogleLinks::unlink($db, (int) $id, (int) ($by ?? 0), 'person_removed', date('Y-m-d H:i:s'));
                }
                // Radiance ID's copy is closed with it (#321, core/RadianceIdOutbox: deleted, in this transaction)
                \Radiance\RadianceIdOutbox::changed($db, (int) $id, $mirrored, time());
            }

            return $done;
        });
    }
}
