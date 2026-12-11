<?php
require_once __DIR__ . '/Employee_rules.php';
require_once __DIR__ . '/Employee_store.php';
require_once dirname(__DIR__, 2) . '/people/lib/People_rules.php';
require_once dirname(__DIR__, 2) . '/people/lib/People_store.php';

/**
 * The employee form's rules for one editor, the web's (modules/employees) and a paired device's (sync/office/employees,
 * #273) alike: the permissions as this editor may change them, save's checks (the person, the login, the grants), who
 * may not be deleted. Who holds which module is the system user's (core/Support::SYSTEM_ONLY; owner, 2026-11-09): to
 * anyone else an employee's grants stay as they are, and a new employee gets one of the jobs exactly ("Role on add
 * only").
 */
final class Employee_form
{
    public function __construct(private object $db, private int $editor)
    {
    }

    public function store(): Employee_store
    {
        return new Employee_store($this->db);
    }

    /** Whether the editor changes who holds which module: the system user alone (core/Support::SYSTEM_ONLY) */
    public function system(): bool
    {
        return \Radiance\Support::edits_modules($this->db, $this->editor);
    }

    /** The permissions editor's rows for this employee ($target: what they hold), as this editor may change them */
    public function tree(array $target): array
    {
        // the wording of every module and sub-permission (all these language files)
        foreach (['module', 'reports', 'sales', 'items', 'receivings', 'item_kits', 'giftcards', 'expenses', 'expenses_categories', 'cashups', 'taxes', 'attributes', 'notices', 'config'] as $file) {
            \Radiance\Lang::load($file);
        }
        $store = $this->store();
        $modules_of = $store->offered_permissions();
        $permissions = [];
        foreach ($modules_of as $permission => $module) {
            $permissions[] = ['permission_id' => (string) $permission, 'module_id' => $module];
        }

        $own = Employee_rules::OWN_PERMISSIONS;
        // a module radiance-pos no longer has (the SMS texting, Guard::RETIRED) is not on the form: whoever holds it keeps it
        $modules = array_values(array_filter($store->modules(), static fn (array $m): bool => !in_array((string) $m['module_id'], \Guard::RETIRED, true)));
        $locations = $store->locations();
        $branches = $store->branches();

        return Employee_rules::tree($modules, $permissions, $target, $store->grants($this->editor), \Radiance\Support::is($this->db, $this->editor), static function (string $permission_id) use ($modules_of, $own, $locations, $branches): ?string {
            if (isset($own[$permission_id])) {
                return \Radiance\Lang::line($own[$permission_id][0]);
            }
            // a branch's permission: the branch's own name
            if (isset($locations[$permission_id], $branches[$locations[$permission_id]])) {
                return $branches[$locations[$permission_id]];
            }
            [$key, $fallback] = Employee_rules::label_key((string) ($modules_of[$permission_id] ?? ''), $permission_id);
            $line = \Radiance\Lang::line($key);

            return $line === $key ? $fallback : $line;
        }, static fn (string $permission_id): ?string => isset($own[$permission_id]) ? \Radiance\Lang::line($own[$permission_id][1]) : null, $locations);
    }

    /**
     * The tree with the boxes as $post ticks them (Employee_rules::ticked: the branches picked once given to every part
     * that is on): what the form draws when it comes back, and the job checked() reads
     */
    public static function with_ticked(array $tree, array $post): array
    {
        $ticked = Employee_rules::ticked($post, $tree);
        foreach ($tree as &$module) {
            $module['granted'] = isset($ticked[$module['module_id']]);
            foreach ($module['subs'] as &$sub) {
                $sub['granted'] = isset($ticked[$sub['permission_id']]);
            }
            unset($sub);
        }
        unset($module);

        return $tree;
    }

    /** A new employee's permission layout, as the form draws it: its jobs ('roles': job => its switches), its branches */
    public function new_layout(): array
    {
        return Employee_rules::layout($this->tree([]), $this->store()->branches(), false, true);
    }

    /**
     * The checks a save makes, on $post for the employee $id (null: a new one): the person, the login, the grants
     * (People_rules, Employee_rules), field => [key, args] errors. The wizard's Next answers with these too (#253).
     * @return array{person: array, login: array, grants: array, errors: array<string, array{0: string, 1: list<string>}>}
     */
    public function checked(?int $id, ?array $existing, array $post): array
    {
        $store = $this->store();
        $target = $id !== null ? $store->grants($id) : [];
        $super = \Radiance\Support::is($this->db, $this->editor);
        $locked = $this->login_locked($id, $target);

        $person = People_rules::parse($post, true);
        $login = Employee_rules::parse_login($post, [
            'existing' => $existing,
            'locked' => $locked,
            // super's name is Radiance support's alone (#124): nobody else takes it, even where it was renamed away
            // so are the access keys' (#213): their start, "~access-key:", is never a shop employee's
            'username_taken' => static fn (string $username): bool => \Radiance\Support::is_name($username) || \Radiance\AccessKey::is_name($username) || $store->username_taken($username, $id),
        ]);
        if ($id !== null && !$super) {
            // an employee's Permissions are the system user's to change (core/Support::SYSTEM_ONLY): kept as they are
            $grants = ['grants' => $target, 'errors' => []];
        } else {
            $tree = $this->tree($target);
            $grants = Employee_rules::parse_grants($post, $tree, $target, $store->permissions());
            // a new employee from the shop's people: one of the jobs exactly (owner's dialog: "Role on add only")
            if ($id === null && !$super && $grants['errors'] === []) {
                $role = Employee_rules::layout(self::with_ticked($tree, $post), $store->branches(), ($post['branches_mode'] ?? null) === 'parts', true)['role'];
                if (!isset(Employee_rules::ROLES[(string) $role])) {
                    $grants['errors']['grants'] = ['rpos_people_role_only', []];
                }
            }
        }

        return ['person' => $person, 'login' => $login, 'grants' => $grants, 'errors' => $person['errors'] + $login['errors'] + $grants['errors']];
    }

    /**
     * Whether this editor may not change the employee's username or password: super's own record never (Radiance
     * support signs in from the admin, #124), the demo shop's shown sign-ins never (#169), else an employee holding a
     * permission the editor does not
     */
    public function login_locked(?int $id, array $target): bool
    {
        if ($id === null) {
            return false;
        }
        $username = (string) $this->db->value('SELECT username FROM {employees} WHERE person_id = :id', ['id' => $id]);
        if (\Radiance\Demo::is_signin($username)) {
            return true;
        }

        return \Radiance\Support::is($this->db, $id) || ($id !== $this->editor && Employee_rules::outranks($target, $this->store()->grants($this->editor), \Radiance\Support::is($this->db, $this->editor)));
    }

    /**
     * Whether an employee in $ids may not be deleted (Employee::delete_list): never yourself, never the super user; on
     * the demo shop never a shown sign-in (#169); nor an access key's own employee (#213), which goes with its key
     * @param list<int> $ids
     */
    public function undeletable(array $ids): bool
    {
        // the shown sign-ins by name as sign-in reads it (Demo::is_signin: any case, trimmed), so "Maria" is "maria" (Aikido)
        $shown = [];
        if (\Radiance\Demo::on()) {
            foreach ($this->db->select('SELECT person_id, username FROM {employees}') as $row) {
                if (\Radiance\Demo::is_signin((string) $row['username'])) {
                    $shown[] = (int) $row['person_id'];
                }
            }
        }

        return in_array($this->editor, $ids, true) || in_array(\Radiance\Support::person_id($this->db), $ids, true) || array_intersect($ids, $shown) !== []
            || array_intersect($ids, array_keys(\Radiance\AccessKey::people($this->db))) !== [];
    }
}
