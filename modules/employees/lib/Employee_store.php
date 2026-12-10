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

    /** @return list<array{module_id: string, sort: int}> Module::get_all_modules */
    public function modules(): array
    {
        $modules = $this->db->select('SELECT module_id, sort FROM {modules} ORDER BY sort, module_id');
        // a module of a feature the admin has off for the shop (#326, core/Features): not on the form, so whoever holds it
        // keeps it (Employee_rules::parse_grants keeps what the form does not list), and has it again when it's back
        $modules = array_values(array_filter($modules, static fn (array $m): bool => \Radiance\Features::module_on((string) $m['module_id'])));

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
     * works in; who held it keeps it, as a permission the form does not list stays as it was, Employee_rules::parse_grants)
     * @return array<string, string> permission => its module
     */
    public function offered_permissions(): array
    {
        $offered = array_map('strval', array_column($this->db->select('SELECT p.permission_id, p.module_id FROM {permissions} p
            LEFT JOIN {stock_locations} l ON l.location_id = p.location_id WHERE p.location_id IS NULL OR l.deleted = 0'), 'module_id', 'permission_id'));

        // e-wallets off (#212, core/Wallets): "Cash-in and cash-out" is not offered, so whoever holds it keeps it
        if (!\Radiance\Wallets::on($this->db)) {
            unset($offered[\Radiance\Wallets::PERMISSION]);
        }
        // the shop doesn't use tables (its Table switch is off, or the admin has the feature off: core/AppConfig reads it as off,
        // #392): "Serve tables" and "Void sent items" are not offered, so whoever holds them keeps them
        if (!\Radiance\AppConfig::enabled('dinner_table_enable')) {
            unset($offered[\Radiance\Grants::TABLES_SERVE], $offered[\Radiance\Grants::TABLES_VOID]);
        }
        // a feature the admin has off for the shop (#326, core/Features): its permissions are not offered (Expenses'
        // report too), so whoever holds them keeps them
        $offered = array_filter($offered, static fn (string $module, int|string $permission): bool => \Radiance\Features::module_on($module) && \Radiance\Features::permission_on((string) $permission),
            ARRAY_FILTER_USE_BOTH);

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
     * At a Retired shop (IAM P3a, #366: core/RadianceIdAccount) Radiance ID is told FIRST, in its own call with no shop transaction
     * open, and the shop writes only when it said ok: a password becomes the marker (never a hash here), the answer's entry goes into
     * the cache. Refused or unreachable: nothing is written (a reserved people row is deleted again) and RadianceIdAccountRefused is
     * thrown ("try again in a minute", or reason username_taken). What Radiance ID doesn't keep (grants, language, phone) never waits.
     * @param array<string, mixed> $employee username, language, and password + hash_version when one was typed
     * @param array<string, string> $grants permission => menu group, replacing the employee's
     * @param int|null $by who saves it, in the activity log (null: the session's person; a paired device names its person)
     * @param string $via where from, for Radiance ID: web, windows or android
     * @return int the employee's person id
     * @throws \Radiance\RadianceIdAccountRefused
     * @throws \Radiance\PlanLimit a new employee past the free plan's limit (core/Plan)
     */
    public function save(?int $person_id, array $person, array $employee, array $grants, ?int $by = null, string $via = 'web'): int
    {
        $now = time();
        // the free plan's two people who sign in (core/Plan, owner 2026-12-07): a new employee is refused before anything is
        // sent to Radiance ID, and again inside the write below; the existing ones are never touched
        if ($person_id === null || $this->employee($person_id) === null) {
            \Radiance\Plan::check($this->db, 'people');
        }
        $retired = \Radiance\RadianceIdAccount::active($this->db);
        $entry = null;
        $reserved = null;
        if ($retired) {
            if ($person_id !== null && $this->employee($person_id) === null) {
                $person_id = null;
            }
            if ($person_id === null) {
                // a new person: their id reserved first, the people row alone in its own short transaction (nothing refers to it yet)
                $reserved = (int) $this->db->transaction(static fn (object $db): int => People_store::save($db, null, $person));
                $person_id = $reserved;
            }
            $set = array_intersect_key($person, array_flip(['first_name', 'last_name', 'email'])) + array_intersect_key($employee, array_flip(['username']));
            if (isset($employee['password'])) {
                $set += ['password' => (string) $employee['password'], 'hash_version' => 2];
            }
            try {
                $entry = \Radiance\RadianceIdAccount::first($this->db, $person_id,
                    \Radiance\RadianceIdAccount::plan($this->db, $person_id, $set, $now, ['deleted' => 0]), $by, $via, $now);
            } catch (\Throwable $e) {
                if ($e instanceof \Radiance\RadianceIdAccountRefused && $reserved !== null) {
                    if ($e->unanswered) {
                        // Radiance ID may have made the account: an undo (deleted, via undo) waits for iam-send's cron (amendment H1)
                        \Radiance\RadianceIdAccount::queue_undo($this->db, $reserved, (string) ($employee['username'] ?? ''), $now);
                    } elseif ($e->reason === 'username_taken' && \Radiance\RadianceIdAccount::undo_pending($this->db, (string) ($employee['username'] ?? ''))) {
                        $e = new \Radiance\RadianceIdAccountRefused('later'); // H3: the name is held by an account being undone
                    }
                }
                $this->release($reserved);
                throw $e;
            }
            if (isset($employee['password'])) {
                $employee['password'] = \Radiance\RadianceIdCache::MARKER;
                $employee['hash_version'] = 0;
            }
        }
        try {
            $saved = $this->db->transaction(function (object $db) use ($person_id, $person, $employee, $grants, $by, $now, $retired, $entry, $reserved): int {
                if ($retired) {
                    \Radiance\RadianceIdAccount::land($db, $entry, $now); // the file stepped back meanwhile: nothing is written
                }
                // a person reserved first (their people row only) is the new employee's id: never a second people row
                $new = $person_id === null || $person_id === $reserved;
                if (!$new && $this->employee($person_id) === null) {
                    $person_id = null;
                    $new = true;
                }
                $before = $new ? null : ['employee' => array_intersect_key((array) $this->employee($person_id), array_flip(['username', 'language_code', 'language', 'deleted'])), 'grants' => array_keys($this->grants($person_id))];
                // Radiance ID's copy (#321, core/RadianceIdOutbox: only while the shop's switch is on): the account before
                $mirrored = $new ? null : \Radiance\RadianceIdOutbox::snapshot($db, $person_id);
                $person_id = People_store::save($db, $person_id, $person);
                if ($new) {
                    \Radiance\Plan::check($db, 'people');
                    $db->insert('employees', ['person_id' => $person_id, 'deleted' => 0] + $employee + ['hash_version' => 2]);
                } else {
                    $db->update('employees', $employee, 'person_id = :id', ['id' => $person_id]);
                }
                if (isset($employee['password'])) {
                    // a password set: its date for the devices' 30 days, the person's device tokens ended (core/Passkeys)
                    \Radiance\Passkeys::password_changed($db, $person_id, $now);
                }
                $db->exec('DELETE FROM {grants} WHERE person_id = :id', ['id' => $person_id]);
                foreach ($grants as $permission => $menu_group) {
                    $db->insert('grants', ['permission_id' => (string) $permission, 'person_id' => $person_id, 'menu_group' => $menu_group]);
                }
                // the activity log (#97): who got or lost which permission, a username or password changed (never the password)
                $added = array_values(array_diff(array_map('strval', array_keys($grants)), $before['grants'] ?? []));
                $removed = array_values(array_diff($before['grants'] ?? [], array_map('strval', array_keys($grants))));
                \Radiance\Activity::log($db, 'employee.saved', 'employees', $person_id, (string) ($employee['username'] ?? $before['employee']['username'] ?? '') . ($new ? ' (new)' : '') . ($added !== [] ? ' · +' . implode(', +', $added) : '') . ($removed !== [] ? ' · −' . implode(', −', $removed) : '') . (isset($employee['password']) ? ' · password changed' : '') . ($retired && $entry !== null ? ' · Radiance ID' : ''),
                    $before, ['employee' => array_diff_key($employee, array_flip(['password', 'hash_version'])), 'grants' => array_map('strval', array_keys($grants)), 'password_changed' => isset($employee['password'])], $by);
                // ... and what changed in it, in this transaction: made (or back), renamed, password_set, updated (name, email)
                \Radiance\RadianceIdOutbox::changed($db, $person_id, $mirrored, $now);

                return $person_id;
            });
        } catch (\Throwable $e) {
            $this->release($reserved);
            throw $e;
        }
        if ($retired) {
            \Radiance\RadianceIdAccount::afterwards($this->db, $entry);
        }
        // the admin mirrors who the shop's people are and what they may see: tell Flow once the response is out
        \Radiance\Flow\Notify::access_changed();

        return $saved;
    }

    /** A people row reserved for a new person at a Retired shop, deleted again because the change wasn't made (nothing refers to it) */
    private function release(?int $reserved): void
    {
        if ($reserved !== null && (int) $this->db->value('SELECT COUNT(*) FROM {employees} WHERE person_id = :p', ['p' => $reserved]) === 0) {
            $this->db->exec('DELETE FROM {people} WHERE person_id = :p', ['p' => $reserved]);
        }
    }

    /**
     * Employee::delete_list: their grants removed and the employees marked deleted, all or none ($by: as save()'s). At a Retired
     * shop (#366) a list goes ONE PERSON AT A TIME, Radiance ID first, and stops at the first that can't be sent: the thrown
     * RadianceIdAccountRefused says how many were deleted (`done`)
     * @throws \Radiance\RadianceIdAccountRefused
     */
    public function delete(array $person_ids, ?int $by = null, string $via = 'web'): int
    {
        if ($person_ids === []) {
            return 0;
        }
        // asked before the work, as a list at a Retired shop can stop half way having deleted some (shutdown sends it)
        \Radiance\Flow\Notify::access_changed();
        if (\Radiance\RadianceIdAccount::active($this->db)) {
            $done = 0;
            foreach ($person_ids as $id) {
                $now = time();
                try {
                    $entry = \Radiance\RadianceIdAccount::first($this->db, (int) $id, \Radiance\RadianceIdAccount::plan($this->db, (int) $id, ['deleted' => 1], $now), $by, $via, $now);
                    $done += $this->db->transaction(function (object $db) use ($id, $by, $now, $entry): int {
                        \Radiance\RadianceIdAccount::land($db, $entry, $now);

                        return $this->delete_one($db, (int) $id, $by, $now, true);
                    });
                    \Radiance\RadianceIdAccount::afterwards($this->db, $entry);
                } catch (\Radiance\RadianceIdAccountRefused $e) {
                    $e->done = $done;
                    throw $e;
                }
            }

            return $done;
        }

        return $this->db->transaction(function (object $db) use ($person_ids, $by): int {
            $done = 0;
            foreach ($person_ids as $id) {
                $done += $this->delete_one($db, (int) $id, $by, time(), false);
            }

            return $done;
        });
    }

    /** One employee deleted inside the caller's transaction (grants and Google link removed, the employee marked deleted) */
    private function delete_one(object $db, int $id, ?int $by, int $now, bool $retired): int
    {
        $mirrored = \Radiance\RadianceIdOutbox::snapshot($db, $id);
        \Radiance\Activity::log($db, 'employee.deleted', 'employees', $id, (string) ($this->employee($id)['username'] ?? '') . ($retired ? ' · Radiance ID' : ''), ['grants' => array_keys($this->grants($id))], ['deleted' => 1], $by);
        $db->exec('DELETE FROM {grants} WHERE person_id = :id', ['id' => $id]);
        $done = $db->exec('UPDATE {employees} SET deleted = 1 WHERE person_id = :id', ['id' => $id]);
        // their Google link goes with them (core/GoogleLinks: removed, never deleted; its Google sign-ins end)
        if (\Radiance\GoogleLinks::ready($db)) {
            \Radiance\GoogleLinks::unlink($db, $id, (int) ($by ?? 0), 'person_removed', date('Y-m-d H:i:s'));
        }
        // Radiance ID's copy is closed with it (#321, core/RadianceIdOutbox: deleted, in this transaction)
        \Radiance\RadianceIdOutbox::changed($db, $id, $mirrored, $now);

        return $done;
    }
}
