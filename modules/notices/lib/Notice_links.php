<?php
use Radiance\Grants;
use Radiance\Lang;

/**
 * Where a notice goes (#207; owner, 2026-11-01, on the Notice Board's "Phone waiting for approval": "dapat yung mga
 * gantong notice rekta may link na daretso eh"). A notice that says where to go stores that place when it is made
 * (notices.target_route and target_id, migrations/0037): the route of one of PLACES and the record there. The board
 * draws a button in the notice's footer, with its icon, that opens it: the record itself (a DR, a receiving), or the
 * page with the record ringed (Phones: that phone's person, data-rpos-focus). Whoever may not open it reads why
 * instead, never a button that goes nowhere.
 *
 * A notice made before the place was stored opens the place its own text names, where it is known: the receiving
 * its title links to (data-receiving-id), the DR its title links to, a page named the way the menu names it ("Office >
 * Phones", "Opisina > Mga phone": every language radiance-pos speaks). Nothing stored is changed.
 *
 * Only these places: a stored route that is not one of them is no place, so nothing read from the shop file becomes a
 * link unchecked. The inventory, SRP and receiving cards keep their own links (Home::notice_page draws no footer button
 * for a notice drawn as cards). Unit-tested: tests/NoticeLinksTest.php.
 */
final class Notice_links
{
    /**
     * The places a notice may point to: route => its button's icon (rpos_icon), its words (a page: "Open" and its
     * menu path, each part a [language file, key]; a record: its own line) and whether it is always a record
     */
    public const PLACES = [
        // a phone waiting for approval (modules/api, #194): Office > Phones, that phone's person ringed
        'phones' => ['icon' => 'smartphone', 'path' => [['module', 'module_office'], ['rpos_phones', 'rpos_phones_title']], 'record' => false],
        // the time clock's timesheet (#173): Office > Time clock
        'timesheet' => ['icon' => 'calendar-clock', 'path' => [['module', 'module_office'], ['rpos_timesheet', 'rpos_timesheet_title']], 'record' => false],
        // a DR still waiting for approval (Draft_store::notify_overdue, #195): the DR
        'receiving_drafts/show' => ['icon' => 'file-text', 'label' => 'rpos_home_notice_go_draft', 'record' => true],
        // a receiving's notices (Receivings_store::after_save): its receipt
        'receivings/receipt' => ['icon' => 'receipt', 'label' => 'rpos_home_notice_go_receiving', 'record' => true],
        // an inventory or SRP change (Item_store): the item in Items
        'items' => ['icon' => 'tag', 'label' => 'rpos_home_notice_go_item', 'record' => true],
    ];

    /**
     * The columns a new notice stores for its place: Notice_store::save's $notice, the automatic notices' inserts
     * @return array{target_route: string, target_id: ?int}
     */
    public static function target(string $route, ?int $id = null): array
    {
        if (!isset(self::PLACES[$route])) {
            throw new InvalidArgumentException('not a notice place: ' . $route);
        }
        $id = $id !== null && $id > 0 ? $id : null;
        if ($id === null && self::PLACES[$route]['record']) {
            throw new InvalidArgumentException('a notice about ' . $route . ' names its record');
        }

        return ['target_route' => $route, 'target_id' => $id];
    }

    /**
     * The place a notice is about: the one stored with it, else (a notice from before #207) the one its text names,
     * else null
     * @param array<string, mixed> $notice a notices row: title, message, target_route, target_id
     * @return array{route: string, id: ?int}|null
     */
    public static function of(array $notice): ?array
    {
        $route = (string) ($notice['target_route'] ?? '');
        $id = (int) ($notice['target_id'] ?? 0);
        if ($route !== '') {
            return isset(self::PLACES[$route]) && ($id > 0 || !self::PLACES[$route]['record']) ? ['route' => $route, 'id' => $id > 0 ? $id : null] : null;
        }
        $title = (string) ($notice['title'] ?? '');
        // a receiving's notice: the receiving its title links to (Receivings_rules::notices)
        if (preg_match('/\bdata-receiving-id="(\d+)"/', $title, $m) === 1 && (int) $m[1] > 0) {
            return ['route' => 'receivings/receipt', 'id' => (int) $m[1]];
        }
        // a DR still waiting: the DR its title links to (Draft_store::notify_overdue)
        if (preg_match('#\bhref="[^"]*/receiving_drafts/show/(\d+)"#', $title, $m) === 1 && (int) $m[1] > 0) {
            return ['route' => 'receiving_drafts/show', 'id' => (int) $m[1]];
        }
        // a page named the way the menu names it, in any language the shop speaks
        $text = mb_strtolower(html_entity_decode(strip_tags($title . "\n" . (string) ($notice['message'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        foreach (self::named() as $words => $page) {
            if (str_contains($text, $words)) {
                return ['route' => $page, 'id' => null];
            }
        }

        return null;
    }

    /**
     * What each notice's footer shows: the button (its address, words, icon) or, when this person may not open the
     * place, why not (url null). Notices about no place are not in it.
     * @param list<array<string, mixed>> $notices the board's rows (notice_id, title, message, target_route, target_id)
     * @param bool $linked the shop is linked to Radiance Store (Guard::linked: its receivings are there)
     * @return array<int, array{route: string, url: ?string, label: string, icon: string, denied: ?string}> by notice_id
     */
    public static function buttons(object $db, int $person_id, array $notices, bool $linked): array
    {
        $places = [];
        $item_ids = [];
        foreach ($notices as $notice) {
            $place = self::of($notice);
            if ($place !== null) {
                $places[(int) $notice['notice_id']] = $place;
                if ($place['route'] === 'items') {
                    $item_ids[] = (int) $place['id'];
                }
            }
        }
        if ($places === []) {
            return [];
        }
        $names = self::item_names($db, $item_ids);
        $why = [];
        $out = [];
        foreach ($places as $notice_id => ['route' => $route, 'id' => $id]) {
            if (!array_key_exists($route, $why)) {
                $why[$route] = self::refusal($db, $person_id, $route, $linked);
            }
            $denied = $why[$route];
            $url = null;
            if ($denied === null && $route === 'items' && !isset($names[(int) $id])) {
                $denied = Lang::line('rpos_home_notice_item_gone');
            } elseif ($denied === null) {
                $url = self::url($route, $id, $names[(int) $id] ?? '');
            }
            $out[$notice_id] = ['route' => $route, 'url' => $url, 'label' => self::label($route), 'icon' => self::PLACES[$route]['icon'], 'denied' => $denied];
        }

        return $out;
    }

    /** The address that opens the place: the record's own page, or the page with the record ringed (?focus=) */
    public static function url(string $route, ?int $id, string $item_name = ''): string
    {
        return match ($route) {
            'phones' => rpos_url('phones') . ($id !== null ? '?focus=' . $id : ''),
            'timesheet' => rpos_url('timesheet'),
            // the item as the chat's card opens it (Chat_mentions::url): Items, found by its name
            'items' => rpos_url('items') . '?search=' . rawurlencode($item_name),
            default => rpos_url($route . '/' . (int) $id),
        };
    }

    /** The button's words in the person's language: "Open Office > Phones", "Open the DR" */
    public static function label(string $route): string
    {
        $place = self::PLACES[$route];

        return isset($place['path']) ? Lang::line('rpos_home_notice_go', self::page($route)) : Lang::line($place['label']);
    }

    /** A page's menu path in the person's language ("Office > Phones") */
    public static function page(string $route): string
    {
        return self::path_in(Lang::code(), self::PLACES[$route]['path'] ?? []);
    }

    /**
     * null when the person may open the place, else why not in plain words: the page's own rule, as its module checks it
     */
    public static function refusal(object $db, int $person_id, string $route, bool $linked): ?string
    {
        $code = Lang::code();
        switch ($route) {
            case 'phones':
            case 'timesheet':
                // the owner's and the admins' pages: the Employees permission, never Radiance support (Phones::may,
                // Timesheet::may)
                return Grants::has_module($db, $person_id, 'employees') && !\Radiance\Support::is($db, $person_id) ? null : Lang::line('rpos_home_notice_go_owner_only', self::page($route));
            case 'receivings/receipt':
                if ($linked) {
                    return Lang::in($code, 'rpos_radiance', 'rpos_radiance_linked_receivings');
                }
                return Grants::has_module($db, $person_id, 'receivings') ? null : \Radiance\Refusal::no_permission(Lang::in($code, 'module', 'module_receivings'), $db, $person_id);
            case 'receiving_drafts/show':
                return Grants::has_module($db, $person_id, 'receivings') ? null : \Radiance\Refusal::no_permission(Lang::in($code, 'module', 'module_receivings'), $db, $person_id);
            case 'items':
                return Grants::has_module($db, $person_id, 'items') ? null : \Radiance\Refusal::no_permission(Lang::in($code, 'module', 'module_items'), $db, $person_id);
        }

        throw new InvalidArgumentException('not a notice place: ' . $route);
    }

    /**
     * The pages by the words the menu names them, lower case, in every language radiance-pos speaks (Lang::SUPPORTED):
     * "office > phones" => 'phones'
     * @return array<string, string>
     */
    public static function named(): array
    {
        static $named = null;
        if ($named === null) {
            $named = [];
            foreach (array_keys(Lang::SUPPORTED) as $choice) {
                foreach (self::PLACES as $route => $place) {
                    if (isset($place['path'])) {
                        $named[mb_strtolower(self::path_in(explode(':', $choice)[0], $place['path']))] = $route;
                    }
                }
            }
        }

        return $named;
    }

    /** @param list<array{0: string, 1: string}> $path */
    private static function path_in(string $code, array $path): string
    {
        return implode(' > ', array_map(static fn (array $part): string => Lang::in($code, $part[0], $part[1]), $path));
    }

    /**
     * The names of the items the notices are about, not deleted, in one query
     * @param list<int> $ids
     * @return array<int, string>
     */
    private static function item_names(object $db, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $params = [];
        foreach ($ids as $i => $id) {
            $params['i' . $i] = $id;
        }
        $names = [];
        foreach ($db->select('SELECT item_id, name FROM {items} WHERE deleted = 0 AND item_id IN (:' . implode(', :', array_keys($params)) . ')', $params) as $row) {
            $names[(int) $row['item_id']] = (string) $row['name'];
        }

        return $names;
    }
}
