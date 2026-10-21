<?php
namespace RposConfig;

/**
 * The Settings writes, each in one transaction (modules/db Db::transaction: the write lock first):
 * - app_config rows (Appconfig::batch_save: update the key, or insert it), values always text, never NULL;
 * - the office icon (modules.sort of "office": 999 shown, 0 hidden; Module::set_show_office_group);
 * - the category dropdown attribute (definition -1, "ospos_category"; Attribute::save_definition / delete_definition);
 * - stock locations with their permissions and grants, rewards (customers_packages), tables (dinner_tables).
 */
final class Store
{
    /** OSPOS's CATEGORY_DEFINITION_ID */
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

    /** Appconfig::batch_save, all or nothing */
    public static function save_config(object $db, array $values): void
    {
        $db->transaction(static function ($db) use ($values): void {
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
     * Config::save_general: ticked saves (or brings back) the "ospos_category" DROPDOWN definition -1; unticked marks it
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
        $data = ['definition_name' => 'ospos_category', 'definition_flags' => 0, 'definition_type' => 'DROPDOWN', 'deleted' => 0];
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
     * - a location no longer posted: marked deleted, its permissions removed (their grants go with them).
     * Fixed from OSPOS (data integrity): a new location keeps the id it was given (OSPOS looked it up again by name and
     * could delete it at once), a rename no longer hands the location to every employee, and a new one is granted only to
     * the people who hold the module (OSPOS granted it to all, which opened Items / Sales / Receivings to everyone).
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

            // the grants a renamed location carries, to give back under its new permission ids
            $carried = [];
            foreach (array_keys($renamed) as $id) {
                $carried[$id] = $db->select(
                    'SELECT p.module_id, g.person_id, g.menu_group FROM {permissions} p JOIN {grants} g ON g.permission_id = p.permission_id WHERE p.location_id = :id',
                    ['id' => $id]
                );
            }
            foreach (array_merge(array_keys($renamed), array_keys($deleted)) as $id) {
                $db->exec('DELETE FROM {grants} WHERE permission_id IN (SELECT permission_id FROM {permissions} WHERE location_id = :id)', ['id' => $id]);
                $db->exec('DELETE FROM {permissions} WHERE location_id = :id', ['id' => $id]);
            }
            foreach (array_keys($deleted) as $id) {
                $db->update('stock_locations', ['deleted' => 1], 'location_id = :id', ['id' => $id]);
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
    }

    /** A location name whose permission id another permission already holds (e.g. "delete" -> sales_delete) */
    private static function check_permission_ids(object $db, string $name): void
    {
        foreach (self::LOCATION_MODULES as $module) {
            if ((int) $db->value('SELECT COUNT(*) FROM {permissions} WHERE permission_id = :p', ['p' => self::permission_id($module, $name)]) > 0) {
                throw new ReservedName($name);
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
     */
    public static function save_rewards(object $db, bool $enabled, array $rows): void
    {
        $db->transaction(static function ($db) use ($enabled, $rows): void {
            self::save_config($db, ['customer_reward_enable' => $enabled ? '1' : '0']);
            if (!$enabled) {
                return;
            }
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

    /** Config::save_tables: dinner_table_enable always; when on, the posted tables are saved and the rest deleted */
    public static function save_tables(object $db, bool $enabled, array $rows): void
    {
        $db->transaction(static function ($db) use ($enabled, $rows): void {
            self::save_config($db, ['dinner_table_enable' => $enabled ? '1' : '0']);
            if (!$enabled) {
                return;
            }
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
        });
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
    public function __construct(public readonly string $name)
    {
        parent::__construct('radiance-pos: the permission for location "' . $name . '" exists already');
    }
}
