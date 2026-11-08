<?php
require_once dirname(__DIR__) . '/people/Persons.php';
require_once __DIR__ . '/lib/Employee_rules.php';
require_once __DIR__ . '/lib/Employee_store.php';

/**
 * Employees: the list, the
 * employee form (Information / Login / Permissions; a new one step by step, #253), deleting. Everything needs the "employees" grant; every write
 * is a POST (CSRF checked by modules/guard) in one transaction. The super user's rules (C-031, C-032, C-103), super
 * being Radiance support (core/Support, #124): only super opens or saves super; super and the person signed in cannot
 * be deleted. Super is not in the list nor its look-up (its past sales and activity stay), its login cannot change
 * (no username, no password: it signs in from admin.radianceph.com), and nobody else may take its name.
 * Who holds which module is the system user's to change (owner, 2026-11-09: "only system users", core/Support::
 * SYSTEM_ONLY): the rest see an employee's Permissions read-only (a save keeps them as they are), and add a new employee
 * with one of the jobs (Employee_rules::ROLES) and their branch, nothing switched one by one (owner's dialog: "Role on
 * add only").
 *
 *   GET  employees                  the list (modules/table): ID, last / first name, email, phone
 *   GET  employees/search           its rows (HTMX);  GET employees/export: the rows as CSV
 *   GET  employees/view/{id}        the employee form (no id: a new employee), into the slide-over dialog
 *   POST employees/save/{id}        save it, with its grants
 *   POST employees/check            the new-employee wizard's Next (#253): save's checks, nothing stored, JSON
 *   POST employees/delete           delete the ticked employees (ids[])
 *   GET  employees/suggest?term=    the employee look-up (Employee::get_search_suggestions), JSON
 */
class Employees extends Persons
{
    protected function module_id(): string
    {
        return 'employees';
    }

    /** employees/view/{id}; Trongate's own view() is still there for a call with a view name */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        if ($id !== null && \Radiance\Support::is($this->db(), $id) && !\Radiance\Support::is($this->db(), $this->person_id)) {
            $this->refuse(\Radiance\Lang::line('rpos_people_no_view_super'));
        }
        // an access key's own employee (#213, core/AccessKey) is the admin's key, not one of the shop's people: never
        // opened or changed here, so no one gives it a password
        if ($id !== null && \Radiance\AccessKey::is($this->db(), $id)) {
            $this->refuse(\Radiance\Lang::line('rpos_access_key_no_employee'));
        }
        $employee = $id !== null ? $this->store()->employee($id) : null;
        echo $this->form($employee, null, []);

        return null;
    }

    public function save(): void
    {
        $this->open(true);
        $id = $this->segment_id();
        if ($id !== null && \Radiance\Support::is($this->db(), $id) && !\Radiance\Support::is($this->db(), $this->person_id)) {
            $this->refuse(\Radiance\Lang::line('rpos_people_no_edit_super'));
        }
        if ($id !== null && \Radiance\AccessKey::is($this->db(), $id)) {
            $this->refuse(\Radiance\Lang::line('rpos_access_key_no_employee'));
        }
        $store = $this->store();
        $existing = $id !== null ? $store->employee($id) : null;
        $id = $existing !== null ? $id : null;
        ['person' => $person, 'login' => $login, 'grants' => $grants, 'errors' => $errors] = $this->checked($id, $existing, $_POST);
        if ($errors !== []) {
            echo $this->form($existing, $_POST, $errors);

            return;
        }
        $name = $person['person']['first_name'] . ' ' . $person['person']['last_name'];
        try {
            $saved = $store->save($id, $person['person'], $login['employee'], $grants['grants']);
        } catch (Throwable $e) {
            error_log('radiance-pos employees/save: ' . $e->getMessage());
            $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line('employees_error_adding_updating') . ' ' . $name]]);
            echo $this->form($existing, $_POST, ['_' => ['employees_error_adding_updating', []]]);

            return;
        }
        $this->saved(\Radiance\Lang::line($id === null ? 'employees_successful_adding' : 'employees_successful_updating') . ' ' . $name, $saved);
    }

    /**
     * employees/check (#253): the new-employee wizard's Next. The same checks as save() on what was typed so far,
     * nothing stored: JSON {errors: [{field, step, after, message}]}, each problem with the step that fixes it and the
     * step from which it counts (a permission problem only once the last permission step is left).
     */
    public function check(): void
    {
        $this->open(true);
        $steps = self::wizard_steps($this->new_layout(), $this->system());
        $out = [];
        foreach ($this->checked(null, null, $_POST)['errors'] as $field => $error) {
            $step = self::error_step((string) $field, $error, $steps);
            $out[] = [
                'field' => (string) $field,
                'step' => $step,
                'after' => $field === 'grants' ? $steps[count($steps) - 2] : $step,
                'message' => People_rules::message($error),
            ];
        }
        $this->json(['errors' => $out]);
    }

    public function delete(): void
    {
        $this->open(true);
        $ids = People_store::ids($_POST);
        if ($ids === []) {
            $this->deleted(false, \Radiance\Lang::line('employees_none_selected'));

            return;
        }
        // Employee::delete_list: never yourself, never the super user; on the demo shop never a shown sign-in (#169)
        $shown = \Radiance\Demo::on() ? array_map('intval', array_column($this->db()->select('SELECT person_id, username FROM {employees}'), 'person_id', 'username')) : [];
        $shown = array_intersect_key($shown, array_flip(array_column(\Radiance\Demo::on() ? \Radiance\Demo::signins() : [], 'username')));
        // nor an access key's own employee (#213): it goes with its key, in the admin
        if (in_array($this->person_id, $ids, true) || in_array(\Radiance\Support::person_id($this->db()), $ids, true) || array_intersect($ids, $shown) !== []
            || array_intersect($ids, array_keys(\Radiance\AccessKey::people($this->db()))) !== []) {
            $this->deleted(false, \Radiance\Lang::line('employees_cannot_be_deleted'));

            return;
        }
        try {
            $this->store()->delete($ids);
            $this->deleted(true, \Radiance\Lang::line('employees_successful_deleted') . ' ' . count($ids) . ' ' . \Radiance\Lang::line('employees_one_or_multiple'));
        } catch (Throwable $e) {
            error_log('radiance-pos employees/delete: ' . $e->getMessage());
            $this->deleted(false, \Radiance\Lang::line('employees_cannot_be_deleted'));
        }
    }

    /** Employee::get_search_suggestions(term, include_deleted = true): names, emails, usernames, phones, at most 5 */
    public function suggest(): void
    {
        $this->open();
        $term = self::like(is_string($_GET['term'] ?? null) ? $_GET['term'] : '');
        // never Radiance support (#124)
        $base = "SELECT e.person_id, p.first_name, p.last_name, p.email, p.phone_number, e.username FROM {employees} e JOIN {people} p ON p.person_id = e.person_id WHERE 1 = 1" . \Radiance\Support::not_sql($this->db(), 'e.person_id') . ' AND ';
        $rows = [];
        foreach ($this->db()->select($base . "(p.first_name LIKE :t ESCAPE '!' OR p.last_name LIKE :t ESCAPE '!' OR (p.first_name || ' ' || p.last_name) LIKE :t ESCAPE '!') ORDER BY p.last_name, e.person_id", ['t' => $term]) as $r) {
            $rows[] = ['value' => (int) $r['person_id'], 'label' => $r['first_name'] . ' ' . $r['last_name']];
        }
        foreach (['email', 'username', 'phone_number'] as $column) {
            $table = $column === 'username' ? 'e' : 'p';
            foreach ($this->db()->select($base . "$table.$column LIKE :t ESCAPE '!' ORDER BY $table.$column, e.person_id", ['t' => $term]) as $r) {
                $rows[] = ['value' => (int) $r['person_id'], 'label' => (string) $r[$column]];
            }
        }
        $this->json(array_slice($rows, 0, 5));
    }

    // ------------------------------------------------------------------ the list

    protected function list(array $get): Table_list
    {
        $query = $this->table->query([
            'select' => 'people.person_id, people.last_name, people.first_name, people.email, people.phone_number',
            'from' => '{employees} employees JOIN {people} people ON employees.person_id = people.person_id',
            // not Radiance support (#124, core/Support): it is Radiance's, not one of the shop's people
            'where' => ['employees.deleted = 0' . \Radiance\Support::not_sql($this->db(), 'employees.person_id')],
            'sortable' => [
                'people.person_id' => 'people.person_id',
                'last_name' => 'people.last_name',
                'first_name' => 'people.first_name',
                'email' => 'people.email',
                'phone_number' => 'people.phone_number',
            ],
            // Employee::search: names, email, phone, username, "first last"
            'search' => ['people.first_name', 'people.last_name', 'people.email', 'people.phone_number', 'employees.username', "people.first_name || ' ' || people.last_name"],
            // no sort asked at first: the rows in key order
            'default_sort' => ['people.person_id', 'asc'],
            'tiebreak' => 'people.person_id',
        ]);

        // a Notice to Explain for this person (#132, modules/nte): whoever has this list may make one
        \Radiance\Lang::load('rpos_nte');
        $nte = ['nte' => ['title' => "\u{00A0}", 'action' => true, 'class' => 'print_hide', 'value' => static fn (array $r): string => '<a class="rpos-nte-link" href="' . rpos_e(rpos_url('nte/person/' . (int) $r['person_id'])) . '" title="' . rpos_t('rpos_nte_make') . '">' . rpos_t('rpos_nte_short') . '</a>']];

        // Certified Radiance (#162): each person's badges, and how far along a role they have not earned yet
        \Radiance\Lang::load('rpos_cert');
        $certified = ['certified' => ['title' => \Radiance\Lang::line('rpos_cert_team'), 'value' => static fn (array $r): string => (string) ($r['_cert'] ?? '')]];
        $prepare = function (array $rows): array {
            $db = $this->db();
            $now = date('Y-m-d H:i:s');
            // the Referrer badges (#171), the whole shop's at once
            $referrers = defined('RPOS_TENANT') && defined('RPOS_TENANT_DIR') ? \Radiance\Referrals::levels(\Radiance\ShopMode::home(RPOS_TENANT_DIR), RPOS_TENANT) : [];
            if ($referrers !== []) {
                \Radiance\Lang::load('rpos_refer');
            }
            foreach ($rows as &$r) {
                $html = '';
                foreach (array_keys(\Radiance\Certification::roles($db, (int) $r['person_id'])) as $role) {
                    $status = \Radiance\Certification::status($db, (int) $r['person_id'], $role, $now);
                    if ($status['certified'] !== null) {
                        ob_start();
                        $rpos_badge_role = $role;
                        $rpos_badge_small = true;
                        require dirname(__DIR__) . '/certification/views/badge.php';
                        $html .= (string) ob_get_clean();
                    } elseif ($status['done'] > 0) {
                        $html .= '<span class="rpos-cert-progress-chip">' . rpos_e(\Radiance\Lang::line('rpos_cert_role_' . $role)) . ' ' . (int) $status['done'] . '/' . (int) $status['total'] . '</span>';
                    }
                }
                if (isset($referrers[(int) $r['person_id']])) {
                    ob_start();
                    $rpos_badge_level = $referrers[(int) $r['person_id']];
                    $rpos_badge_small = true;
                    require dirname(__DIR__) . '/refer/views/badge.php';
                    $html .= (string) ob_get_clean();
                }
                $r['_cert'] = $html === '' ? '' : '<span class="rpos-cert-badges">' . $html . '</span>';
            }
            unset($r);

            return $rows;
        };

        return $this->define_list($query, $this->people_columns([], $certified + $nte), static fn (array $r): string => self::card_parts([$r['first_name'], $r['phone_number']], (int) $r['person_id']), $prepare);
    }

    // ------------------------------------------------------------------ the form

    /** The permissions editor's rows for this employee, as this editor may change them */
    private function tree(array $target, array $editor): array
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

        return Employee_rules::tree($modules, $permissions, $target, $editor, \Radiance\Support::is($this->db(), $this->person_id), static function (string $permission_id) use ($modules_of, $own, $locations, $branches): ?string {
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
     * The employee form (views/employees/form.php): $employee the stored one (null: new), $posted what was sent back
     * when there is something to fix
     */
    private function form(?array $employee, ?array $posted, array $errors): string
    {
        $store = $this->store();
        $id = $employee !== null ? (int) $employee['person_id'] : null;
        $target = $id !== null ? $store->grants($id) : [];
        $editor = $store->grants($this->person_id);
        $super = \Radiance\Support::is($this->db(), $this->person_id);
        $locked = $this->login_locked($id, $target, $editor, $super);
        $tree = $this->tree($target, $editor);

        $code = (string) ($employee['language_code'] ?? '');
        $language = $code . ':' . (string) ($employee['language'] ?? '');
        if ($code === '' || !isset(Employee_rules::LANGUAGES[$language])) {
            $language = ':'; // "System Language" (an unknown stored value too)
        }
        $username = (string) ($employee['username'] ?? '');
        $person = $employee ?? [];
        if ($posted !== null) {
            $person = self::posted_person($posted);
            if (!$locked && is_string($posted['username'] ?? null)) {
                $username = $posted['username'];
            }
            if (is_string($posted['language'] ?? null)) {
                $language = $posted['language'];
            }
            // the boxes as they were sent (the branches picked once given to every part that is on, Employee_rules::ticked);
            // an employee's own Permissions, read-only to the shop's people, as they are
            if ($id === null || $super) {
                $tree = self::with_ticked($tree, $posted);
            }
        }
        $not_held = false;
        foreach ($tree as $module) {
            if (in_array($module['module_id'], Employee_rules::AUTOMATIC, true)) {
                continue;
            }
            $not_held = $not_held || !$module['can_grant'] || in_array(false, array_column($module['subs'], 'can_grant'), true);
        }
        $layout = Employee_rules::layout($tree, $store->branches(), $posted !== null && ($posted['branches_mode'] ?? null) === 'parts', $id === null);
        // a new employee is added step by step (#253); sent back with a problem, it opens on the first step to fix
        $steps = $id === null ? self::wizard_steps($layout, $super) : [];
        $at = 0;
        if ($steps !== [] && $errors !== []) {
            $at = min(array_map(static fn ($field, $error): int => (int) array_search(self::error_step((string) $field, $error, $steps), $steps, true), array_keys($errors), $errors));
        }

        return $this->render('form', [
            'person_id' => $id,
            'errors' => $errors,
            'error_box' => $this->error_box($errors),
            'basic_info' => $this->basic_info($person, $errors),
            'username' => $username,
            'language' => $language,
            'locked' => $locked,
            'support' => $id !== null && \Radiance\Support::is($this->db(), $id),
            // who holds which module: the system user's to change (core/Support::SYSTEM_ONLY); a new employee's job aside
            'system' => $super,
            'layout' => $layout,
            'first_name' => trim((string) ($person['first_name'] ?? '')),
            'not_held' => $not_held,
            'steps' => $steps,
            'step_at' => $at,
            // sent back by Save, every step was already gone through: all of them open on the rail
            'step_reached' => $posted !== null && $steps !== [] ? count($steps) - 1 : $at,
        ]);
    }

    /**
     * The checks save() makes, on $post for the employee $id (null: a new one): the person, the login, the grants
     * (People_rules, Employee_rules), field => [key, args] errors. Shared with check() (#253), so the wizard's Next
     * answers exactly as Save would.
     * @return array{person: array, login: array, grants: array, errors: array<string, array{0: string, 1: list<string>}>}
     */
    private function checked(?int $id, ?array $existing, array $post): array
    {
        $store = $this->store();
        $target = $id !== null ? $store->grants($id) : [];
        $editor = $store->grants($this->person_id);
        $super = \Radiance\Support::is($this->db(), $this->person_id);
        $locked = $this->login_locked($id, $target, $editor, $super);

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
            $tree = $this->tree($target, $editor);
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
     * The tree with the boxes as $post ticks them (Employee_rules::ticked: the branches picked once given to every part
     * that is on): what form() draws when a form comes back, and the job checked() reads
     */
    private static function with_ticked(array $tree, array $post): array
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

    /** Whether the person signed in changes who holds which module: the system user alone (core/Support::SYSTEM_ONLY) */
    private function system(): bool
    {
        return \Radiance\Support::edits_modules($this->db(), $this->person_id);
    }

    /** A new employee's permission layout, as form() draws it (its groups are the wizard's permission steps) */
    private function new_layout(): array
    {
        $store = $this->store();

        return Employee_rules::layout($this->tree([], $store->grants($this->person_id)), $store->branches(), false, true);
    }

    /**
     * The new-employee wizard's steps (#253; owner: "add employee gawen na syang step by step wizard"): Information,
     * Sign-in, Job and branch, one step per permission group the form shows (Other only when the shop has more), Review.
     * The shop's people pick a job only (core/Support::SYSTEM_ONLY; "Role on add only"): no permission group steps.
     * @return list<string>
     */
    private static function wizard_steps(array $layout, bool $system = true): array
    {
        $groups = $system ? array_keys($layout['groups']) : [];
        if ($system && $layout['others'] !== []) {
            $groups[] = 'others';
        }

        return array_merge(['info', 'signin', 'job'], array_map(static fn (string $g): string => 'group-' . $g, $groups), ['review']);
    }

    /**
     * The step that fixes a problem: the login's fields Sign-in; a permission problem Job and branch (where a job and the
     * branches are picked), Reports' own the Money step; the whole form's (a save that failed) Review; the rest, the
     * person's fields, Information
     * @param list<string> $steps
     */
    private static function error_step(string $field, array $error, array $steps): string
    {
        $step = match (true) {
            $field === '_' => 'review',
            in_array($field, ['username', 'password', 'repeat_password', 'language'], true) => 'signin',
            $field === 'grants' && ($error[0] ?? '') === 'rpos_people_perm_reports_required' => 'group-money',
            $field === 'grants' => 'job',
            default => 'info',
        };

        return in_array($step, $steps, true) ? $step : 'job';
    }

    /**
     * Whether this editor may not change the employee's username or password: super's own record never (Radiance
     * support signs in from the admin, #124), else an employee holding a permission the editor does not
     */
    private function login_locked(?int $id, array $target, array $editor, bool $super): bool
    {
        if ($id === null) {
            return false;
        }
        // the demo shop's shown sign-ins (#169, core/Demo): nobody locks the next visitor out
        $username = (string) $this->db()->value('SELECT username FROM {employees} WHERE person_id = :id', ['id' => $id]);
        if (\Radiance\Demo::is_signin($username)) {
            return true;
        }

        return \Radiance\Support::is($this->db(), $id) || ($id !== $this->person_id && Employee_rules::outranks($target, $editor, $super));
    }

    private function store(): Employee_store
    {
        return new Employee_store($this->db());
    }
}
