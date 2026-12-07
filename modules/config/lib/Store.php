<?php
namespace RposConfig;

require_once __DIR__ . '/Checks.php';

/**
 * The Settings writes, each in one transaction (modules/db Db::transaction: the write lock first):
 * - app_config rows (Appconfig::batch_save: update the key, or insert it), values always text, never NULL;
 * - the office icon (modules.sort of "office": 999 shown, 0 hidden; Module::set_show_office_group);
 * - the category dropdown attribute (definition -1, saved or marked deleted);
 * - stock locations with their permissions and grants, rewards (customers_packages), tables (dinner_tables).
 */
final class Store
{
    /** The category dropdown attribute's definition id */
    public const CATEGORY_DEFINITION_ID = -1;

    /** The modules a stock location gets a permission for (Stock_location::save) */
    public const LOCATION_MODULES = ['items', 'sales', 'receivings'];

    /** @return array<string, string> */
    public static function config(object $db): array
    {
        $values = [];
        foreach ($db->select('SELECT `key`, `value` FROM {app_config}') as $row) {
            $values[(string) $row['key']] = (string) $row['value'];
        }

        return $values;
    }

    /**
     * Appconfig::batch_save, all or nothing; the keys that changed are logged, old -> new (core/Activity::settings,
     * #97: a password or key only as "changed"), by $person_id (null: the signed-in person; a paired device's, #320)
     */
    public static function save_config(object $db, array $values, ?int $person_id = null): void
    {
        $db->transaction(static function ($db) use ($values, $person_id): void {
            \Radiance\Activity::settings($db, array_intersect_key(self::config($db), $values), $values, $person_id);
            foreach ($values as $key => $value) {
                $key = (string) $key;
                $value = $value === null ? '' : (string) $value;
                if ((int) $db->value('SELECT COUNT(*) FROM {app_config} WHERE `key` = :k', ['k' => $key]) > 0) {
                    $db->update('app_config', ['value' => $value], '`key` = :k', ['k' => $key]);
                } else {
                    $db->insert('app_config', ['key' => $key, 'value' => $value]);
                }
            }
        });
        // the admin mirrors the shop's settings: tell Flow once the response is out
        \Radiance\Flow\Notify::settings_changed();
    }

    public static function office_group_shown(object $db): bool
    {
        return (int) $db->value("SELECT sort FROM {modules} WHERE module_id = 'office'") !== 0;
    }

    public static function set_office_group(object $db, bool $shown): void
    {
        $db->update('modules', ['sort' => $shown ? 999 : 0], "module_id = 'office'");
    }

    /**
     * Config::save_general: ticked saves (or brings back) the category DROPDOWN definition -1; unticked marks it
     * deleted
     */
    public static function set_category_dropdown(object $db, bool $on): void
    {
        $id = self::CATEGORY_DEFINITION_ID;
        if (!$on) {
            $db->update('attribute_definitions', ['deleted' => 1], 'definition_id = :id', ['id' => $id]);

            return;
        }
        $row = $db->row('SELECT definition_id FROM {attribute_definitions} WHERE definition_id = :id', ['id' => $id]);
        $data = ['definition_name' => 'category', 'definition_flags' => 0, 'definition_type' => 'DROPDOWN', 'deleted' => 0];
        if ($row === null) {
            $db->insert('attribute_definitions', $data + ['definition_id' => $id]);
        } else {
            $db->update('attribute_definitions', $data, 'definition_id = :id', ['id' => $id]);
        }
    }

    /** @return array<int, string> location_id => name, not deleted (Stock_location::get_all) */
    public static function locations(object $db): array
    {
        $rows = [];
        foreach ($db->select('SELECT location_id, location_name FROM {stock_locations} WHERE deleted = 0 ORDER BY location_id') as $row) {
            $rows[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $rows;
    }

    /**
     * The archived stock locations (#123; owner, 2026-10-26: "branch archive only not deleted. contact radiance support to
     * return."): stock_locations.deleted = 1, a soft delete, kept with their sales, stock history and grants
     * @return array<int, string> location_id => name
     */
    public static function archived_locations(object $db): array
    {
        $rows = [];
        foreach ($db->select('SELECT location_id, location_name FROM {stock_locations} WHERE deleted <> 0 ORDER BY location_id') as $row) {
            $rows[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $rows;
    }

    /**
     * Each branch's time-clock spot (#204, core/TimeClock): where its people's phones must be to time in, set on the map
     * here or from a phone standing at the branch (the app). Branches without one are left out. A shop file from before
     * the time clock (no table) has none.
     * @return array<int, array{lat: float, lng: float, radius: int, by: string, at: string}> location_id => spot
     */
    public static function clock_spots(object $db): array
    {
        if ($db->driver() !== 'sqlite' || (int) $db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :t", ['t' => (defined('DB_PREFIX') ? DB_PREFIX : '') . 'rpos_clock_spots']) === 0) {
            return [];
        }
        $spots = [];
        foreach ($db->select('SELECT s.location_id, s.lat, s.lng, s.radius, s.set_at, TRIM(COALESCE(p.first_name, \'\') || \' \' || COALESCE(p.last_name, \'\')) AS by_name'
            . ' FROM {rpos_clock_spots} s JOIN {stock_locations} l ON l.location_id = s.location_id AND l.deleted = 0'
            . ' LEFT JOIN {people} p ON p.person_id = s.set_by ORDER BY s.location_id') as $row) {
            $spots[(int) $row['location_id']] = ['lat' => (float) $row['lat'], 'lng' => (float) $row['lng'], 'radius' => (int) $row['radius'],
                'by' => (string) $row['by_name'], 'at' => (string) $row['set_at']];
        }

        return $spots;
    }

    /**
     * Archive a stock location (#123): deleted = 1 and nothing else. It keeps its sales, stock history, reports and BIR
     * records, and its permissions and grants (who held it keeps holding it, for the reports); no operation offers it
     * any more (the register, receivings, item quantities, orders: every list of the person's own locations reads
     * deleted = 0). The last location the shop sells from is never archived. Logged.
     * @throws \DomainException when it is not an active location, or the last one
     */
    public static function archive_location(object $db, int $id): string
    {
        return $db->transaction(static function ($db) use ($id): string {
            $active = self::locations($db);
            if (!isset($active[$id])) {
                throw new \DomainException('not_active');
            }
            if (count($active) < 2) {
                throw new \DomainException('last');
            }
            $db->update('stock_locations', ['deleted' => 1], 'location_id = :id', ['id' => $id]);
            \Radiance\Activity::log($db, 'settings.location_archived', 'stock_locations', $id, $active[$id], ['deleted' => 0], ['deleted' => 1]);
            \Radiance\Flow\Notify::access_changed();

            return $active[$id];
        });
    }

    /**
     * Restore an archived stock location (#123: Radiance support only, checked by the caller): deleted = 0. A location
     * archived before #123 lost its permissions (deleted then): they are made again under its name, granted to no
     * one; and an item added since gets its 0 quantity there. Logged.
     * @throws ReservedName when another location (or permission) holds its name now
     * @throws \DomainException when it is not archived
     */
    public static function restore_location(object $db, int $id): string
    {
        return $db->transaction(static function ($db) use ($id): string {
            $archived = self::archived_locations($db);
            if (!isset($archived[$id])) {
                throw new \DomainException('not_archived');
            }
            $name = $archived[$id];
            \Radiance\Plan::check($db, 'locations'); // the free plan's one branch: an archived one comes back only if it fits
            foreach (self::LOCATION_MODULES as $module) {
                $permission = self::permission_id($module, $name);
                $holder = $db->row('SELECT location_id FROM {permissions} WHERE permission_id = :p', ['p' => $permission]);
                if ($holder === null) {
                    $db->insert('permissions', ['permission_id' => $permission, 'module_id' => $module, 'location_id' => $id]);
                } elseif ((int) ($holder['location_id'] ?? 0) !== $id) {
                    throw new ReservedName($name);
                }
            }
            $db->update('stock_locations', ['deleted' => 0], 'location_id = :id', ['id' => $id]);
            $db->exec('INSERT INTO {item_quantities} (item_id, location_id, quantity) SELECT i.item_id, :id, 0 FROM {items} i
                WHERE i.deleted = 0 AND NOT EXISTS (SELECT 1 FROM {item_quantities} q WHERE q.item_id = i.item_id AND q.location_id = :id2)', ['id' => $id, 'id2' => $id]);
            \Radiance\Activity::log($db, 'settings.location_restored', 'stock_locations', $id, $name, ['deleted' => 1], ['deleted' => 0]);
            \Radiance\Flow\Notify::access_changed();

            return $name;
        });
    }

    /** The permission id of a location for a module (Stock_location::_insert_new_permission) */
    public static function permission_id(string $module, string $location_name): string
    {
        return $module . '_' . str_replace(' ', '_', $location_name);
    }

    /**
     * Config::save_locations (only person 1 may: register C-033, checked by the caller) with Stock_location::save and
     * ::delete, as one transaction:
     * - a new location: its row, its permissions items_/sales_/receivings_<name> (location_id set), a grant of each to
     *   every employee who holds that module (menu_group copied from their module grant), and a 0 quantity for every
     *   item not deleted;
     * - a renamed location: its permissions are re-created under the new name and every grant they had is given back
     *   to the same people with the same menu group;
     * - a location no longer posted: archived (#123), as archive_location(): marked deleted, its permissions and grants
     *   kept (never removed), logged as archived.
     * Data integrity: a new location keeps the id it was given (never looked up again by name, which could delete it
     * at once), a rename no longer hands the location to every employee, and a new one is granted only to
     * the people who hold the module (granting it to all would open Items / Sales / Receivings to everyone).
     * A name whose permission id another permission holds (a location called "delete" would be sales_delete) throws
     * ReservedName and nothing is saved.
     * @param array<int, array{id: int|null, name: string}> $rows
     */
    public static function save_locations(object $db, array $rows): void
    {
        $db->transaction(static function ($db) use ($rows): void {
            $existing = self::locations($db);
            $keep = [];
            $renamed = [];
            $new = [];
            foreach ($rows as $row) {
                if ($row['id'] !== null && isset($existing[$row['id']])) {
                    $keep[$row['id']] = true;
                    if ($existing[$row['id']] !== $row['name']) {
                        $renamed[$row['id']] = $row['name'];
                    }
                } else {
                    $new[] = $row['name'];
                }
            }
            $deleted = array_diff_key($existing, $keep);
            if ($renamed !== [] || $new !== []) {
                // the activity log (#97): a stock location added or renamed (who holds it changes with it); an archived
                // one has its own entry (settings.location_archived, below)
                \Radiance\Activity::log($db, 'settings.locations', 'stock_locations', '', implode('; ', array_merge(
                    array_map(static fn (string $n): string => '+ ' . $n, $new),
                    array_map(static fn (int $id): string => $existing[$id] . ' → ' . $renamed[$id], array_keys($renamed))
                )), ['locations' => $existing], ['added' => $new, 'renamed' => $renamed]);
            }

            // the grants a renamed location carries, to give back under its new permission ids
            $carried = [];
            foreach (array_keys($renamed) as $id) {
                $carried[$id] = $db->select(
                    'SELECT p.module_id, g.person_id, g.menu_group FROM {permissions} p JOIN {grants} g ON g.permission_id = p.permission_id WHERE p.location_id = :id',
                    ['id' => $id]
                );
            }
            foreach (array_keys($renamed) as $id) {
                $db->exec('DELETE FROM {grants} WHERE permission_id IN (SELECT permission_id FROM {permissions} WHERE location_id = :id)', ['id' => $id]);
                $db->exec('DELETE FROM {permissions} WHERE location_id = :id', ['id' => $id]);
            }
            // archived (#123): only marked; its permissions and grants stay, for the reports
            foreach ($deleted as $id => $name) {
                $db->update('stock_locations', ['deleted' => 1], 'location_id = :id', ['id' => $id]);
                \Radiance\Activity::log($db, 'settings.location_archived', 'stock_locations', $id, $name, ['deleted' => 0], ['deleted' => 1]);
            }

            foreach ($renamed as $id => $name) {
                self::check_permission_ids($db, $name);
                $db->update('stock_locations', ['location_name' => $name, 'deleted' => 0], 'location_id = :id', ['id' => $id]);
                foreach (self::LOCATION_MODULES as $module) {
                    $db->insert('permissions', ['permission_id' => self::permission_id($module, $name), 'module_id' => $module, 'location_id' => $id]);
                }
                foreach ($carried[$id] as $grant) {
                    $db->insert('grants', ['permission_id' => self::permission_id((string) $grant['module_id'], $name), 'person_id' => (int) $grant['person_id'], 'menu_group' => $grant['menu_group']]);
                }
            }

            foreach ($new as $name) {
                // the free plan's one branch (core/Plan, owner 2026-12-07): a new one is refused, nothing of this save is kept
                \Radiance\Plan::check($db, 'locations');
                self::check_permission_ids($db, $name);
                $id = $db->insert('stock_locations', ['location_name' => $name, 'deleted' => 0]);
                foreach (self::LOCATION_MODULES as $module) {
                    $permission = self::permission_id($module, $name);
                    $db->insert('permissions', ['permission_id' => $permission, 'module_id' => $module, 'location_id' => $id]);
                    $db->exec(
                        'INSERT INTO {grants} (permission_id, person_id, menu_group)
                         SELECT :permission, g.person_id, g.menu_group FROM {grants} g JOIN {employees} e ON e.person_id = g.person_id
                         WHERE g.permission_id = :module AND e.deleted = 0',
                        ['permission' => $permission, 'module' => $module]
                    );
                }
                // one statement for every item, so a shop with thousands of items holds the lock only briefly
                $db->exec('INSERT INTO {item_quantities} (item_id, location_id, quantity) SELECT item_id, :id, 0 FROM {items} WHERE deleted = 0', ['id' => $id]);
            }
        });
        // location permissions are part of what the admin shows of who may see what
        \Radiance\Flow\Notify::access_changed();
    }

    /**
     * A location name whose permission id another permission already holds (e.g. "delete" -> sales_delete), or an
     * archived location's (#123: its permissions are kept; Radiance support restores it instead)
     */
    private static function check_permission_ids(object $db, string $name): void
    {
        foreach (self::LOCATION_MODULES as $module) {
            $holder = $db->row('SELECT p.location_id, l.deleted FROM {permissions} p LEFT JOIN {stock_locations} l ON l.location_id = p.location_id WHERE p.permission_id = :p',
                ['p' => self::permission_id($module, $name)]);
            if ($holder !== null) {
                throw new ReservedName($name, $holder['location_id'] !== null && (int) ($holder['deleted'] ?? 0) !== 0);
            }
        }
    }

    /** @return array<int, array{name: string, points: float}> package_id => row, not deleted */
    public static function rewards(object $db): array
    {
        $rows = [];
        foreach ($db->select('SELECT package_id, package_name, points_percent FROM {customers_packages} WHERE deleted = 0 ORDER BY package_id') as $row) {
            $rows[(int) $row['package_id']] = ['name' => (string) $row['package_name'], 'points' => (float) $row['points_percent']];
        }

        return $rows;
    }

    /**
     * Config::save_rewards: customer_reward_enable always; when it is on, the posted packages are saved (a new one
     * inserted) and every other package marked deleted. Off: the packages are left as they are.
     * @param array<int, array{id: int|null, name: string, points: float}> $rows
     * @param int|null $person_id who saved them (null: the signed-in person; a paired device's, #320)
     */
    public static function save_rewards(object $db, bool $enabled, array $rows, ?int $person_id = null): void
    {
        $db->transaction(static function ($db) use ($enabled, $rows, $person_id): void {
            self::save_config($db, ['customer_reward_enable' => $enabled ? '1' : '0'], $person_id);
            if (!$enabled) {
                return;
            }
            $before = self::rewards($db);
            $keep = [];
            foreach ($rows as $row) {
                $data = ['package_name' => $row['name'], 'points_percent' => (float) $row['points'], 'deleted' => 0];
                if ($row['id'] !== null) {
                    $db->update('customers_packages', $data, 'package_id = :id', ['id' => $row['id']]);
                    $keep[] = (int) $row['id'];
                } else {
                    $keep[] = $db->insert('customers_packages', $data);
                }
            }
            foreach (array_keys(self::rewards($db)) as $id) {
                if (!in_array($id, $keep, true)) {
                    $db->update('customers_packages', ['deleted' => 1], 'package_id = :id', ['id' => $id]);
                }
            }
            \Radiance\Activity::log($db, 'settings.saved', 'customers_packages', '', implode('; ', array_map(static fn (array $r): string => $r['name'] . ' ' . $r['points'] . '%', $rows)), ['packages' => $before], ['packages' => $rows], $person_id); // the activity log (#97)
        });
    }

    /** @return array<int, string> dinner_table_id => name, not deleted */
    public static function tables(object $db): array
    {
        $rows = [];
        foreach ($db->select('SELECT dinner_table_id, name FROM {dinner_tables} WHERE deleted = 0 ORDER BY dinner_table_id') as $row) {
            $rows[(int) $row['dinner_table_id']] = (string) $row['name'];
        }

        return $rows;
    }

    /**
     * Config::save_tables: dinner_table_enable always; when on, the posted tables are saved and the rest deleted
     * @param int|null $person_id who saved them (null: the signed-in person; a paired device's, #320)
     */
    public static function save_tables(object $db, bool $enabled, array $rows, ?int $person_id = null): void
    {
        $db->transaction(static function ($db) use ($enabled, $rows, $person_id): void {
            self::save_config($db, ['dinner_table_enable' => $enabled ? '1' : '0'], $person_id);
            if (!$enabled) {
                return;
            }
            $before = self::tables($db);
            $keep = [];
            foreach ($rows as $row) {
                if ($row['id'] !== null) {
                    $db->update('dinner_tables', ['name' => $row['name'], 'deleted' => 0], 'dinner_table_id = :id', ['id' => $row['id']]);
                    $keep[] = (int) $row['id'];
                } else {
                    $keep[] = $db->insert('dinner_tables', ['name' => $row['name'], 'status' => 0, 'deleted' => 0]);
                }
            }
            foreach (array_keys(self::tables($db)) as $id) {
                if (!in_array($id, $keep, true)) {
                    $db->update('dinner_tables', ['deleted' => 1], 'dinner_table_id = :id', ['id' => $id]);
                }
            }
            \Radiance\Activity::log($db, 'settings.saved', 'dinner_tables', '', implode('; ', array_column($rows, 'name')), ['tables' => $before], ['tables' => array_column($rows, 'name')], $person_id); // the activity log (#97)
        });
    }

    /**
     * What the shop's taxes charge at the register (#89): Settings > Buwis's summary and its BIR checks (Checks). Read
     * the way core/Pos/Tax charges a sale, nothing changed:
     * - items' own taxes (use_destination_based_tax off): each item's items_taxes, inside the price when tax_included is
     *   on, added on top otherwise; a new item gets Tax 1 / Tax 2 (default_tax_N_rate);
     * - destination tax: every sale uses the default tax code; the item's tax category (else the default one) picks its
     *   rates, each inside the price (jurisdiction tax type 0, or no jurisdiction) or added on top (type 1); a new item
     *   gets the default category.
     * Each rate: name, rate ("12"), included, items (active items it applies to), code / category (destination tax),
     * new (a rate a new item would get). Rates of 0 charge nothing and are left out.
     * @param array<string, string> $config
     * @return array{system: string, items: int, untaxed: int, included: bool, code: string, category: string, rates: list<array<string, mixed>>, new_items: list<array<string, mixed>>}
     */
    public static function vat_facts(object $db, array $config): array
    {
        $on = static fn (string $key): bool => in_array((string) ($config[$key] ?? ''), ['1', $key], true);
        $items = (int) $db->value('SELECT COUNT(*) FROM {items} WHERE deleted = 0');
        $facts = ['system' => $on('use_destination_based_tax') ? 'destination' : 'items', 'items' => $items, 'untaxed' => $items, 'included' => $on('tax_included'),
            'code' => '', 'category' => '', 'rates' => [], 'new_items' => []];
        if ($facts['system'] === 'items') {
            $rows = $db->select('SELECT t.name, t.percent, COUNT(DISTINCT t.item_id) AS n FROM {items_taxes} t JOIN {items} i ON i.item_id = t.item_id
                WHERE i.deleted = 0 AND t.percent <> 0 GROUP BY t.name, t.percent ORDER BY n DESC, t.name');
            foreach ($rows as $row) {
                $facts['rates'][] = ['name' => (string) $row['name'], 'rate' => Checks::rate(\Radiance\Pos\Schema::num('items_taxes', 'percent', $row['percent'])->text()),
                    'included' => $facts['included'], 'items' => (int) $row['n'], 'code' => '', 'category' => '', 'new' => false];
            }
            $facts['untaxed'] = $items - (int) $db->value('SELECT COUNT(DISTINCT t.item_id) FROM {items_taxes} t JOIN {items} i ON i.item_id = t.item_id WHERE i.deleted = 0 AND t.percent <> 0');
            foreach (['1', '2'] as $n) {
                $rate = trim((string) ($config['default_tax_' . $n . '_rate'] ?? ''));
                if (is_numeric($rate) && (float) $rate != 0.0) {
                    $facts['new_items'][] = ['name' => (string) ($config['default_tax_' . $n . '_name'] ?? ''), 'rate' => Checks::rate($rate), 'included' => $facts['included'],
                        'items' => 0, 'code' => '', 'category' => '', 'new' => true, 'tax' => $n];
                }
            }

            return $facts;
        }
        $code = (int) ($config['default_tax_code'] ?? 0);
        $default = (int) ($config['default_tax_category'] ?? 0);
        $facts['code'] = (string) ($db->value('SELECT tax_code FROM {tax_codes} WHERE tax_code_id = :id', ['id' => $code]) ?? '');
        $facts['category'] = (string) ($db->value('SELECT tax_category FROM {tax_categories} WHERE tax_category_id = :id', ['id' => $default]) ?? '');
        $per_category = [];
        foreach ($db->select('SELECT COALESCE(tax_category_id, :def) AS cat, COUNT(*) AS n FROM {items} WHERE deleted = 0 GROUP BY COALESCE(tax_category_id, :def2)', ['def' => $default, 'def2' => $default]) as $row) {
            $per_category[(int) $row['cat']] = (int) $row['n'];
        }
        $rows = $db->select('SELECT r.rate_tax_category_id AS cat, r.tax_rate, j.jurisdiction_id AS j_id, j.tax_type, j.tax_group, c.tax_category
            FROM {tax_rates} r LEFT JOIN {tax_jurisdictions} j ON j.jurisdiction_id = r.rate_jurisdiction_id LEFT JOIN {tax_categories} c ON c.tax_category_id = r.rate_tax_category_id
            WHERE r.rate_tax_code_id = :code ORDER BY r.rate_tax_category_id, r.rowid', ['code' => $code]);
        $taxed = [];
        foreach ($rows as $row) {
            $rate = \Radiance\Pos\Schema::num('tax_rates', 'tax_rate', $row['tax_rate']);
            if ($rate->is_zero()) {
                continue;
            }
            $cat = (int) $row['cat'];
            $entry = ['name' => (string) ($row['tax_group'] ?? '') !== '' ? (string) $row['tax_group'] : (string) ($row['tax_category'] ?? ''), 'rate' => Checks::rate($rate->text()),
                'included' => $row['j_id'] === null || (int) $row['tax_type'] === 0, 'items' => $per_category[$cat] ?? 0, 'code' => $facts['code'],
                'category' => (string) ($row['tax_category'] ?? ''), 'new' => false];
            $facts['rates'][] = $entry;
            $taxed[$cat] = true;
            if ($cat === $default) {
                $facts['new_items'][] = ['items' => 0, 'new' => true] + $entry;
            }
        }
        $facts['untaxed'] = $items - array_sum(array_intersect_key($per_category, $taxed));

        return $facts;
    }

    /**
     * SC/PWD customers saved with a FIXED discount instead of a percent (the setup check, #95; BIR audit S7): the
     * register applies the stored type, so such a customer gets that amount off every item instead of 20 percent.
     * Read only: nothing here changes them.
     * @return list<array{person_id: int, name: string, discount: string, code: string}>
     */
    public static function fixed_sc_pwd(object $db): array
    {
        $rows = $db->select("SELECT c.person_id, p.first_name, p.last_name, c.discount, c.discount_code FROM {customers} c JOIN {people} p ON p.person_id = c.person_id
            WHERE c.deleted = 0 AND c.discount_type = 1 AND UPPER(COALESCE(c.discount_code, '')) IN ('SC', 'PWD') ORDER BY p.last_name, p.first_name, c.person_id");

        return array_map(static fn (array $r): array => [
            'person_id' => (int) $r['person_id'],
            'name' => trim($r['first_name'] . ' ' . $r['last_name']),
            'discount' => \Radiance\Pos\Schema::num('customers', 'discount', $r['discount'])->text(2),
            'code' => strtoupper((string) $r['discount_code']),
        ], $rows);
    }

    /**
     * The shop's BIR machines, not removed (#86, migration 0010; none before it): what the BIR setup checks read
     * @return list<array{machine_id: int, name: string, min: string, serial_no: string, ptu_no: string}>
     */
    public static function machines(object $db): array
    {
        if (!method_exists($db, 'driver') || !\Radiance\Pos\Voids::ready($db)) {
            return [];
        }

        return array_map(static fn (array $r): array => ['machine_id' => (int) $r['machine_id'], 'name' => (string) $r['name'], 'min' => (string) $r['min'], 'serial_no' => (string) $r['serial_no'], 'ptu_no' => (string) $r['ptu_no']],
            $db->select('SELECT machine_id, name, min, serial_no, ptu_no FROM {rpos_machines} WHERE deleted = 0 ORDER BY name COLLATE NOCASE, machine_id'));
    }

    /**
     * The shop's "BIR Compliant" badge as it stands (#100): Checks::bir_badge on its settings, its taxes and machines
     * @param array<string, string>|null $config the settings, read when not given
     */
    public static function bir_badge(object $db, ?array $config = null): array
    {
        $config ??= self::config($db);

        return Checks::bir_badge($config, self::vat_facts($db, $config), self::machines($db), date('Y-m-d'));
    }

    /**
     * Every setup check of a running shop, as its setup check shows them (#95) and the admin's Config page reads them
     * (tools/shop-config.php, #98): the "BIR Compliant" badge's problems first (Checks::bir_badge, with the shop's
     * machines, #86, #100), then the locale's, then the shop's own (the SC/PWD customers with a fixed discount, the goods
     * the special discounts cover, #99, and, with $vat_exempt, the items that look VAT-exempt by law but are charged VAT,
     * #101). One list, so the admin never sees, or refuses on, a problem the shop does not have.
     * @param array<string, string>|null $config the settings, read when not given
     * @return list<array<string, mixed>>
     */
    public static function problems(object $db, ?array $config = null, bool $vat_exempt = true): array
    {
        $config ??= self::config($db);
        $badge = self::bir_badge($db, $config);
        $exempt = 0;
        if ($vat_exempt && class_exists('Vat_exempt_store') && \Vat_exempt_store::enabled($config)) {
            try {
                $exempt = count((new \Vat_exempt_store($db, $config))->all());
            } catch (\Throwable $e) {
                error_log('radiance-pos setup checks, VAT-exempt items: ' . $e->getMessage());
            }
        }

        return array_merge($badge['problems'], Checks::locale($config), Checks::shop($config, self::fixed_sc_pwd($db), self::coverage_review($db), $exempt));
    }

    /** How long a person's pages reuse the footer's badge (seconds); a Settings save works it out again at once */
    public const BIR_BADGE_TTL = 120;

    /**
     * The badge for the footer of every page (#100), kept in the person's session for BIR_BADGE_TTL seconds, so a page
     * does not work it out each time: ['ok' => bool, 'count' => int]
     */
    public static function bir_badge_cached(object $db, array &$session, ?int $now = null): array
    {
        $now ??= time();
        $kept = $session['rpos_bir_badge'] ?? null;
        if (is_array($kept) && ($kept['at'] ?? 0) > $now - self::BIR_BADGE_TTL && isset($kept['ok'], $kept['count'])) {
            return ['ok' => (bool) $kept['ok'], 'count' => (int) $kept['count']];
        }
        $badge = self::bir_badge($db);
        $session['rpos_bir_badge'] = ['at' => $now, 'ok' => $badge['ok'], 'count' => $badge['count']];

        return ['ok' => $badge['ok'], 'count' => $badge['count']];
    }

    /** A Settings save (or a machine's) changes what the badge reads: the next page works it out again */
    public static function forget_bir_badge(array &$session): void
    {
        unset($session['rpos_bir_badge']);
    }

    /**
     * Which goods the special discounts cover, for the setup check (#99, modules/items Item_coverage::review): the
     * categories a manager should look at, and whether Solo Parent still covers every item. Read only.
     * @return array{categories: list<array{category: string, items: int, codes: list<string>}>, sp_everything: bool}
     */
    public static function coverage_review(object $db): array
    {
        require_once dirname(__DIR__, 2) . '/items/Item_coverage.php';

        return \Item_coverage::review($db);
    }

    /** Tax_lib::get_tax_code_options: '' first, then the codes by name */
    public static function tax_code_options(object $db): array
    {
        $options = ['' => ''];
        foreach ($db->select('SELECT tax_code_id, tax_code_name FROM {tax_codes} WHERE deleted = 0 ORDER BY tax_code_name') as $row) {
            $options[(string) $row['tax_code_id']] = (string) $row['tax_code_name'];
        }

        return $options;
    }

    /** Tax_lib::get_tax_category_options: 0 => '' first */
    public static function tax_category_options(object $db): array
    {
        $options = ['0' => ''];
        foreach ($db->select('SELECT tax_category_id, tax_category FROM {tax_categories} WHERE deleted = 0 ORDER BY tax_group_sequence, tax_category') as $row) {
            $options[(string) $row['tax_category_id']] = (string) $row['tax_category'];
        }

        return $options;
    }

    /** Tax_lib::get_tax_jurisdiction_options: 0 => '' first */
    public static function tax_jurisdiction_options(object $db): array
    {
        $options = ['0' => ''];
        foreach ($db->select('SELECT jurisdiction_id, jurisdiction_name FROM {tax_jurisdictions} WHERE deleted = 0 ORDER BY jurisdiction_name') as $row) {
            $options[(string) $row['jurisdiction_id']] = (string) $row['jurisdiction_name'];
        }

        return $options;
    }
}

/** A stock location name whose permission id is taken by another permission */
final class ReservedName extends \RuntimeException
{
    /** @param bool $archived an archived location holds the name (#123) */
    public function __construct(public readonly string $name, public readonly bool $archived = false)
    {
        parent::__construct('radiance-pos: the permission for location "' . $name . '" exists already');
    }

    /** The person's words for it (rpos_config) */
    public function message_key(): string
    {
        return $this->archived ? 'rpos_config_stock_location_archived_name' : 'rpos_config_stock_location_reserved';
    }
}
