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
 * only"). A job is given in full, its grants of a feature that's off for the shop too, hidden until it's back (#342;
 * owner, 2026-11-12: "Ibigay pa rin, nakatago"; Employee_rules::with_hidden): a new employee's job, and another job the
 * system user gives an employee.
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

    /**
     * The permissions editor's rows for this employee ($target: what they hold), as this editor may change them;
     * $all_features: as if the admin had every feature on (a job's grants given in full, #342), never drawn
     */
    public function tree(array $target, bool $all_features = false): array
    {
        // the wording of every module and sub-permission (all these language files)
        foreach (['module', 'reports', 'sales', 'items', 'receivings', 'item_kits', 'giftcards', 'expenses', 'expenses_categories', 'cashups', 'taxes', 'attributes', 'notices', 'config'] as $file) {
            \Radiance\Lang::load($file);
        }
        $store = $this->store();
        $modules_of = $store->offered_permissions($all_features);
        $permissions = [];
        foreach ($modules_of as $permission => $module) {
            $permissions[] = ['permission_id' => (string) $permission, 'module_id' => $module];
        }

        $own = Employee_rules::OWN_PERMISSIONS;
        // a module radiance-pos no longer has (the SMS texting, Guard::RETIRED) is not on the form: whoever holds it keeps it
        $modules = array_values(array_filter($store->modules($all_features), static fn (array $m): bool => !in_array((string) $m['module_id'], \Guard::RETIRED, true)));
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
            // the job the posted tab is exactly (null: nothing ticked; else "custom")
            $role = $grants['errors'] === [] ? (string) Employee_rules::layout(self::with_ticked($tree, $post), $store->branches(), ($post['branches_mode'] ?? null) === 'parts', $id === null)['role'] : '';
            if ($id === null && !$super && $grants['errors'] === [] && !isset(Employee_rules::ROLES[$role])) {
                // a new employee from the shop's people: one of the jobs exactly (owner's dialog: "Role on add only")
                $grants['errors']['grants'] = ['rpos_people_role_only', []];
            } elseif (isset(Employee_rules::ROLES[$role]) && \Radiance\Features::off_list() !== [] && ($id === null || $role !== Employee_rules::layout($tree, [])['role'])) {
                // a job given (a new employee's, or another job for an employee, the system user's) while a feature is off
                // for the shop: its grants of that feature too, hidden until it's back (#342; owner: "Ibigay pa rin, nakatago")
                $grants['grants'] = Employee_rules::with_hidden($role, $grants['grants'], $tree, $this->tree($target, true));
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
        $shown = \Radiance\Demo::on() ? array_map('intval', array_column($this->db->select('SELECT person_id, username FROM {employees}'), 'person_id', 'username')) : [];
        $shown = array_intersect_key($shown, array_flip(array_column(\Radiance\Demo::on() ? \Radiance\Demo::signins() : [], 'username')));

        return in_array($this->editor, $ids, true) || in_array(\Radiance\Support::person_id($this->db), $ids, true) || array_intersect($ids, $shown) !== []
            || array_intersect($ids, array_keys(\Radiance\AccessKey::people($this->db))) !== [];
    }
}
