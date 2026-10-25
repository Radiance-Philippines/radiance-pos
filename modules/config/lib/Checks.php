<?php
namespace RposConfig;

require_once dirname(__DIR__, 2) . '/reports/bir/Bir_shop.php';

use Radiance\Lang;

/**
 * The checks that keep a shop's BIR setup right (owner, 2026-10-25: "make sure that clients will never have a penalty
 * on BIR. please make sure the setup are correct.", #89 / #90). Each problem is
 *   ['id' => …, 'level' => 'refuse' | 'warn', 'fields' => setting keys, 'message' => what is wrong and what to change]
 * Every problem of the STORED settings is listed at the top of its tab and of the setup wizard's step (Form::checks).
 * A refusal also stops a save that posts one of its fields (refusals()): the save is refused with the message, nothing
 * is written. Which check is which, and why: DECISIONS.md "BIR setup checks". Nothing here changes a setting.
 * Plain PHP: the settings ($config, key => text, the posted values over the stored ones) and what the shop's taxes
 * charge ($vat, Store::vat_facts; null when not known) come in; unit-tested.
 */
final class Checks
{
    /** BIR's VAT rate (NIRC Sec. 106 / 108) */
    public const VAT_RATE = '12';

    /**
     * What a BIR receipt (invoice) cannot be printed without (RR 7-2024 Sec. 6(B) items 2 and 20): setting => its label
     * (the VAT registration too: its own check, vat_status_missing)
     */
    public const BIR_RECEIPT_NEEDS = ['business_tin' => 'config_business_tin', 'business_min' => 'config_business_min', 'business_sn' => 'config_business_sn', 'provider_ptu_no' => 'config_provider_ptu_no'];

    /** The receipt template that is the shop's BIR invoice (Settings > Resibo) */
    public const BIR_RECEIPT = 'receipt_bir';

    /**
     * A TIN as BIR writes it: 9 digits, then the branch code of 3 or 5 digits (or none), with or without the "-" or
     * spaces between the groups ("123-456-789-00000", "123 456 789 000", "123456789"). Empty is not malformed (it is
     * missing: a warning of its own).
     */
    public static function tin_ok(string $tin): bool
    {
        $tin = trim($tin);
        if ($tin === '') {
            return true;
        }

        return preg_match('/^\d[\d \-]*$/', $tin) === 1 && in_array(strlen(self::digits($tin)), [9, 12, 14], true);
    }

    /** The branch code typed inside a TIN, padded to BIR's 5 digits ("000" -> "00000"); '' when only 9 digits */
    public static function tin_branch(string $tin): string
    {
        $rest = substr(self::digits($tin), 9);

        return $rest === '' ? '' : str_pad($rest, 5, '0', STR_PAD_LEFT);
    }

    /** "VAT REG TIN 123-456-789-00000": what the BIR documents print for these settings ('' without a TIN) */
    public static function tin_line(array $config): string
    {
        $shop = new \Bir_shop($config);
        $tin = $shop->tin();

        return $tin === '' ? '' : $shop->tin_label() . ' ' . $tin;
    }

    /** What the BIR receipt prints from the machine's permit: the shop's setting => the machine's column (#86) */
    public const PERMIT = ['business_min' => 'min', 'business_sn' => 'serial_no', 'provider_ptu_no' => 'ptu_no'];

    /**
     * The Tax tab's problems (Settings > Buwis, the wizard's BIR and VAT steps)
     * @param array<string, string> $config
     * @param array<string, mixed>|null $vat Store::vat_facts()
     * @param list<array<string, mixed>> $machines the shop's BIR machines, not removed (#86, Store::machines()): each
     *        sale rung on one prints its MIN, serial no. and PTU in place of the shop's
     * @return list<array{id: string, level: string, fields: list<string>, message: string}>
     */
    public static function tax(array $config, ?array $vat, string $today = '', array $machines = []): array
    {
        $get = static fn (string $key): string => trim((string) ($config[$key] ?? ''));
        // fields: the settings a problem is about ('taxes': the Taxes module, where the rates are)
        $out = [];
        $add = static function (string $id, string $level, array $fields, string $message) use (&$out): void {
            $out[] = ['id' => $id, 'level' => $level, 'fields' => $fields, 'message' => $message];
        };
        $status = $get('bir_vat_status');
        $bir_receipt = $get('receipt_template') === self::BIR_RECEIPT;

        // ---- the TIN (business with BIR)
        $tin = $get('business_tin');
        if ($tin === '') {
            // while the BIR receipt is in use the invoice cannot be printed without it: refused (bir_receipt_missing
            // names the rest of what it needs)
            $add('tin_missing', $bir_receipt ? 'refuse' : 'warn', $bir_receipt ? ['business_tin', 'receipt_template'] : ['business_tin'], Lang::line('rpos_setup_check_tin_missing'));
        } elseif (!self::tin_ok($tin)) {
            $add('tin_format', 'refuse', ['business_tin'], Lang::line('rpos_setup_check_tin_format', $tin));
        } else {
            $typed = self::tin_branch($tin);
            $branch = preg_replace('/\D/', '', $get('bir_branch_code')) ?? '';
            if ($typed !== '' && $branch !== '' && $typed !== str_pad($branch, 5, '0', STR_PAD_LEFT)) {
                $add('tin_branch_differs', 'refuse', ['business_tin', 'bir_branch_code'], Lang::line('rpos_setup_check_tin_branch_differs', $typed, str_pad($branch, 5, '0', STR_PAD_LEFT)));
            } elseif ($typed === '' && $branch === '') {
                $add('branch_missing', 'warn', ['bir_branch_code'], Lang::line('rpos_setup_check_branch_missing'));
            } elseif ($typed === '' && $bir_receipt) {
                // the BIR receipt prints the TIN as typed (receipt_bir.php): without its branch code there
                $add('tin_without_branch', 'refuse', ['business_tin', 'receipt_template'], Lang::line('rpos_setup_check_tin_without_branch', \Bir_shop::format_tin($tin, $get('bir_branch_code'))));
            }
        }
        foreach (['provider_tin' => 'config_provider_tin', 'bir_signatory_tin' => 'rpos_bir_setting_signatory_tin'] as $key => $label) {
            if (!self::tin_ok($get($key))) {
                $add($key . '_format', 'refuse', [$key], Lang::line('rpos_setup_check_other_tin_format', Lang::line($label), $get($key)));
            }
        }
        // OSPOS's "Tax Id" on the standard receipts: another TIN than the BIR one is a warning (it is not the invoice)
        $tax_id = $get('tax_id');
        if ($tax_id !== '' && (!self::tin_ok($tax_id) || ($tin !== '' && self::tin_ok($tin) && substr(self::digits($tax_id), 0, 9) !== substr(self::digits($tin), 0, 9)))) {
            $add('tax_id_differs', 'warn', ['tax_id'], Lang::line('rpos_setup_check_tax_id_differs', $tax_id));
        }

        // ---- the seller's name and address (Settings > Impormasyon): OSPOS's placeholders are not a registered seller
        foreach (['company' => ['Company Name', 'rpos_setup_check_placeholder_company'], 'address' => ['Company Address', 'rpos_setup_check_placeholder_address']] as $key => [$placeholder, $message]) {
            if (strcasecmp($get($key), $placeholder) === 0) {
                $add('placeholder_' . $key, 'warn', [$key], Lang::line($message, $placeholder));
            }
        }
        // a receipt that is not the BIR invoice must not call itself one (RR 7-2024: only a registered invoice is)
        if (!$bir_receipt && stripos($get('return_policy'), 'invoice') !== false) {
            $add('footer_says_invoice', 'warn', ['return_policy'], Lang::line('rpos_setup_check_footer_says_invoice'));
        }

        // ---- VAT or non-VAT
        if ($status === '') {
            $charging = $vat !== null && self::charges_rate($vat, self::VAT_RATE);
            $add('vat_status_missing', $bir_receipt ? 'refuse' : 'warn', $bir_receipt ? ['bir_vat_status', 'receipt_template'] : ['bir_vat_status'],
                Lang::line($charging ? 'rpos_setup_check_vat_status_missing_charging' : 'rpos_setup_check_vat_status_missing'));
        }
        $destination = in_array($get('use_destination_based_tax'), ['1', 'use_destination_based_tax'], true);
        if ($status === \Bir_shop::NON_VAT) {
            // the tab's own fields: the tax a new item gets (OSPOS's Tax 1 / Tax 2, the items' own taxes only)
            if (!$destination) {
                foreach (['1', '2'] as $n) {
                    $rate = $get('default_tax_' . $n . '_rate');
                    if (is_numeric($rate) && (float) $rate != 0.0) {
                        // refused when the rate itself is posted (the Tax tab); elsewhere (the wizard) it is listed
                        $add('non_vat_default_rate_' . $n, 'refuse', ['default_tax_' . $n . '_rate'], Lang::line('rpos_setup_check_non_vat_default_rate', Lang::line('config_default_tax_rate_' . $n), self::rate($rate)));
                    }
                }
            }
            if ($vat !== null && self::charges($vat)) {
                $add('non_vat_charges_vat', 'warn', ['bir_vat_status', 'taxes'], Lang::line('rpos_setup_check_non_vat_charges_vat', self::where($vat, self::all_rates($vat))));
            }
        } elseif ($status === \Bir_shop::VAT) {
            if ($vat !== null && !self::charges_rate($vat, self::VAT_RATE)) {
                $add('vat_without_vat', 'warn', ['taxes'], Lang::line('rpos_setup_check_vat_without_vat'));
            }
            $odd = $vat === null ? [] : array_values(array_filter(self::all_rates($vat), static fn (array $r): bool => (float) $r['rate'] != (float) self::VAT_RATE));
            if ($odd !== []) {
                $add('vat_odd_rate', 'warn', ['taxes'], Lang::line('rpos_setup_check_vat_odd_rate', self::where($vat, $odd)));
            }
            if ($vat !== null && (int) ($vat['items'] ?? 0) > 0 && (int) ($vat['untaxed'] ?? 0) === 0 && self::charges_rate($vat, self::VAT_RATE)) {
                $add('vat_on_every_item', 'warn', ['taxes'], Lang::line('rpos_setup_check_vat_on_every_item'));
            }
            if ($get('sc_pwd_vat_exempt') !== '1') {
                $add('sc_pwd_vat_off', 'warn', ['sc_pwd_vat_exempt'], Lang::line('rpos_setup_check_sc_pwd_vat_off'));
            }
        }

        // ---- the machine and its permit: the shop's own (Settings > Tax), or, for a shop with BIR machines (#86), each
        // machine's; the BIR receipt cannot be the shop's receipt without them
        foreach ($machines as $machine) {
            $lacks = [];
            foreach (self::PERMIT as $key => $column) {
                if (trim((string) ($machine[$column] ?? '')) === '') {
                    $lacks[] = Lang::line(self::BIR_RECEIPT_NEEDS[$key]);
                }
            }
            if ($lacks !== []) {
                $add('machine_incomplete_' . (int) ($machine['machine_id'] ?? 0), $bir_receipt ? 'refuse' : 'warn', $bir_receipt ? ['machines', 'receipt_template'] : ['machines'],
                    Lang::line('rpos_setup_check_machine_incomplete', (string) ($machine['name'] ?? ''), implode(', ', $lacks)));
            }
        }
        if ($bir_receipt) {
            $missing = [];
            foreach (self::PERMIT as $key => $column) {
                // with machines, their permits stand in for the shop's (each machine is checked above); a missing TIN
                // is its own check (tin_missing)
                if ($get($key) === '' && $machines === []) {
                    $missing[$key] = Lang::line(self::BIR_RECEIPT_NEEDS[$key]);
                }
            }
            if ($missing !== []) {
                $add('bir_receipt_missing', 'refuse', array_merge(array_keys($missing), ['receipt_template']), Lang::line('rpos_setup_check_bir_receipt_missing', implode(', ', $missing)));
            }
        }

        // ---- the provider's accreditation, the withholding agent, the inventory list
        $until = self::day($get('provider_expire_date'));
        if ($until !== null && $today !== '' && $until < $today) {
            $add('accreditation_expired', 'warn', ['provider_expire_date'], Lang::line('rpos_setup_check_accreditation_expired', $get('provider_expire_date')));
        }
        if ($get('bir_twa') === '1' && $get('bir_twa_since') === '') {
            $add('twa_since_missing', 'warn', ['bir_twa_since'], Lang::line('rpos_setup_check_twa_since_missing'));
        }
        $method = $get('bir_inventory_method');
        if ($method === '' && $get('receiving_calculate_average_price') === '1') {
            $add('method_fallback', 'warn', ['bir_inventory_method'], Lang::line('rpos_setup_check_method_fallback'));
        } elseif ($method !== '' && $method !== 'fifo' && isset(\Bir_shop::METHODS[$method])) {
            $add('method_not_pos', 'warn', ['bir_inventory_method'], Lang::line('rpos_setup_check_method_not_pos', Lang::line(\Bir_shop::METHODS[$method])));
        }

        return $out;
    }

    /**
     * The "BIR Compliant" badge (#100, owner 2026-10-25: "add a BIR Compliant badge", earned only when the shop's BIR
     * setup checks all pass): every problem of Checks::tax, plus what a BIR-registered POS needs besides: the BIR
     * receipt (invoice) as the shop's receipt, and the machine's permit (MIN, serial no., PTU) on the shop or on each of
     * its BIR machines. ok: no problem at all; count: how many to fix; ptu: the PTU number(s), null when none.
     * The public sign-in page shows only the earned badge, never the problems (Badge views).
     * @param array<string, mixed> $vat Store::vat_facts() (the VAT charged must agree with the VAT registration)
     * @param list<array<string, mixed>> $machines Store::machines()
     * @return array{ok: bool, count: int, problems: list<array{id: string, level: string, fields: list<string>, message: string}>, ptu: string|null}
     */
    public static function bir_badge(array $config, array $vat, array $machines = [], string $today = ''): array
    {
        $get = static fn (string $key): string => trim((string) ($config[$key] ?? ''));
        $problems = self::tax($config, $vat, $today, $machines);
        $bir_receipt = $get('receipt_template') === self::BIR_RECEIPT;
        if (!$bir_receipt) {
            $problems[] = ['id' => 'bir_receipt_off', 'level' => 'warn', 'fields' => ['receipt_template'], 'message' => Lang::line('rpos_setup_check_bir_receipt_off')];
            // while the BIR receipt is in use, Checks::tax names a missing permit itself (bir_receipt_missing)
            if ($machines === []) {
                $missing = [];
                foreach (array_keys(self::PERMIT) as $key) {
                    if ($get($key) === '') {
                        $missing[$key] = Lang::line(self::BIR_RECEIPT_NEEDS[$key]);
                    }
                }
                if ($missing !== []) {
                    $problems[] = ['id' => 'permit_missing', 'level' => 'warn', 'fields' => array_keys($missing), 'message' => Lang::line('rpos_setup_check_permit_missing', implode(', ', $missing))];
                }
            }
        }
        $ptus = $get('provider_ptu_no') !== '' ? [$get('provider_ptu_no')] : array_values(array_filter(array_map(static fn (array $m): string => trim((string) ($m['ptu_no'] ?? '')), $machines), static fn (string $p): bool => $p !== ''));

        return ['ok' => $problems === [], 'count' => count($problems), 'problems' => $problems, 'ptu' => $ptus === [] ? null : implode(', ', array_unique($ptus))];
    }

    /**
     * What a page shows of the badge (#100): the earned badge to everyone; "N to fix" only to who may fix it (the
     * "config" grant), never on a public page (the sign-in); otherwise nothing
     * @param array{ok: bool, count: int} $badge
     * @return array{ok: bool, count: int}|null
     */
    public static function badge_view(array $badge, bool $may_fix, bool $public = false): ?array
    {
        if (!empty($badge['ok'])) {
            return ['ok' => true, 'count' => 0];
        }

        return !$public && $may_fix ? ['ok' => false, 'count' => (int) ($badge['count'] ?? 0)] : null;
    }

    /**
     * The Locale tab's problems (Settings > Wika at rehiyon): a clock that is not Philippine time puts the wrong date
     * and time on every invoice and reading; an amount that is not in pesos
     * @return list<array{id: string, level: string, fields: list<string>, message: string}>
     */
    public static function locale(array $config, ?int $now = null): array
    {
        $out = [];
        $zone = trim((string) ($config['timezone'] ?? ''));
        if ($zone !== '' && in_array($zone, timezone_identifiers_list(), true)) {
            $offset = (new \DateTimeZone($zone))->getOffset(new \DateTimeImmutable('@' . ($now ?? time())));
            if ($offset !== 8 * 3600) {
                $out[] = ['id' => 'timezone_not_ph', 'level' => 'warn', 'fields' => ['timezone'], 'message' => Lang::line('rpos_setup_check_timezone_not_ph', $zone)];
            }
        }
        $code = strtoupper(trim((string) ($config['currency_code'] ?? '')));
        if ($code !== '' && $code !== 'PHP') {
            $out[] = ['id' => 'currency_not_php', 'level' => 'warn', 'fields' => ['currency_code'], 'message' => Lang::line('rpos_setup_check_currency_not_php', $code)];
        }

        return $out;
    }

    /**
     * The shop's own checks for the setup check of a running shop (#95), none of them about BIR's forms: the opening
     * cash is not counted before selling (owner, 2026-10-25: "we should make the opening cash before operating."), and
     * SC/PWD customers saved with a FIXED discount (the register then takes that amount off every item instead of
     * 20 percent: BIR audit S7); they are listed, never changed here. And which goods the special discounts cover (#99):
     * categories whose name does not look like medicine still covered by every code, or a small child's goods still
     * covered by PWD or NAAC, never reviewed (listed, never changed); Solo Parent still covering every item. Also the
     * items that look VAT-exempt by law but are charged 12% VAT (#101: medicines on the FDA's list, NIRC Sec. 109(1)(AA);
     * Vat_exempt_store, counted by the caller), with a link ('href', inside the shop) to Items' "Suggested VAT-exempt"
     * filter. Warnings only.
     * @param list<array{person_id: int, name: string, discount: string, code: string}> $fixed Store::fixed_sc_pwd()
     * @param array{categories?: list<array{category: string, items: int, codes: list<string>}>, sp_everything?: bool} $coverage Store::coverage_review()
     */
    public static function shop(array $config, array $fixed = [], array $coverage = [], int $vat_exempt = 0): array
    {
        $out = [];
        if (trim((string) ($config['rpos_cash_open_required'] ?? '')) !== '1') {
            $out[] = ['id' => 'cash_open_off', 'level' => 'warn', 'fields' => ['rpos_cash_open_required'], 'message' => Lang::line('rpos_setup_check_cash_open_off')];
        }
        if ($fixed !== []) {
            $out[] = ['id' => 'sc_pwd_fixed', 'level' => 'warn', 'fields' => ['customers'], 'message' => Lang::line('rpos_setup_check_sc_pwd_fixed', (string) count($fixed))];
        }
        if (($coverage['categories'] ?? []) !== []) {
            $out[] = ['id' => 'coverage_review', 'level' => 'warn', 'fields' => ['item_categories'], 'message' => Lang::line('rpos_setup_check_coverage_review', (string) count($coverage['categories']))];
        }
        if (!empty($coverage['sp_everything'])) {
            $out[] = ['id' => 'coverage_sp_everything', 'level' => 'warn', 'fields' => ['item_categories'], 'message' => Lang::line('rpos_setup_check_coverage_sp_everything')];
        }
        if ($vat_exempt > 0) {
            $out[] = ['id' => 'vat_exempt_items', 'level' => 'warn', 'fields' => ['items'], 'message' => Lang::line('rpos_vat_exempt_check', number_format($vat_exempt)),
                'href' => 'items?filters%5B%5D=vat_exempt'];
        }

        return $out;
    }

    /**
     * The refusals among $problems for a save that posts $posted (the keys it writes): field => message(s), the field
     * being the first of the problem's fields that was posted (its row is marked)
     * @param list<array{id: string, level: string, fields: list<string>, message: string}> $problems
     * @param list<string> $posted
     * @return array<string, string>
     */
    public static function refusals(array $problems, array $posted): array
    {
        $errors = [];
        foreach ($problems as $problem) {
            if ($problem['level'] !== 'refuse') {
                continue;
            }
            $hit = array_values(array_intersect($problem['fields'], $posted));
            if ($hit !== []) {
                // two refusals on one field are both said
                $errors[$hit[0]] = isset($errors[$hit[0]]) ? $errors[$hit[0]] . ' ' . $problem['message'] : $problem['message'];
            }
        }

        return $errors;
    }

    /** Only the problems about $fields (a section's or a wizard step's settings) */
    public static function about(array $problems, array $fields): array
    {
        return array_values(array_filter($problems, static fn (array $p): bool => array_intersect($p['fields'], $fields) !== []));
    }

    // ---------------------------------------------------------------- what the shop's taxes charge

    /**
     * How tax is charged now, in plain words, one line each (Settings > Buwis, "VAT and SC/PWD"): which system, each
     * rate with where it is (inside the price or on top) and on how many items, the items without tax, what a new
     * item gets
     * @return list<string>
     */
    public static function summary(array $vat): array
    {
        $items = (int) ($vat['items'] ?? 0);
        $destination = ($vat['system'] ?? '') === 'destination';
        $lines = [$destination
            ? Lang::line('rpos_setup_summary_destination', (string) (($vat['code'] ?? '') !== '' ? $vat['code'] : '-'), (string) (($vat['category'] ?? '') !== '' ? $vat['category'] : '-'))
            : Lang::line('rpos_setup_summary_items_own')];
        foreach ($vat['rates'] ?? [] as $r) {
            $where = $destination && (string) $r['category'] !== '' ? ' ' . Lang::line('rpos_setup_summary_in_category', (string) $r['category']) : '';
            if ($items === 0) {
                // a new shop: the rate, without counting items it has not got yet
                $lines[] = Lang::line($r['included'] ? 'rpos_setup_summary_rate_inside_no_items' : 'rpos_setup_summary_rate_on_top_no_items', self::rate((string) $r['rate']), (string) $r['name'], $where);
                continue;
            }
            $lines[] = Lang::line($r['included'] ? 'rpos_setup_summary_rate_inside' : 'rpos_setup_summary_rate_on_top', self::rate((string) $r['rate']), (string) $r['name'], number_format((int) $r['items']), number_format($items), $where);
        }
        if (($vat['rates'] ?? []) === []) {
            $lines[] = Lang::line('rpos_setup_summary_no_tax');
        } elseif ((int) ($vat['untaxed'] ?? 0) > 0) {
            $lines[] = Lang::line('rpos_setup_summary_untaxed', number_format((int) $vat['untaxed']));
        }
        $new = [];
        foreach ($vat['new_items'] ?? [] as $r) {
            $new[] = self::rate((string) $r['rate']) . '% ' . $r['name'];
        }
        $lines[] = $new === [] ? Lang::line('rpos_setup_summary_new_none') : Lang::line('rpos_setup_summary_new', implode(', ', $new));

        return $lines;
    }

    /** Whether a sale charges any tax at all, now or on a new item */
    public static function charges(array $vat): bool
    {
        return self::all_rates($vat) !== [];
    }

    /** Whether some item (or a new one) is charged $rate percent */
    public static function charges_rate(array $vat, string $rate): bool
    {
        foreach (self::all_rates($vat) as $r) {
            if ((float) $r['rate'] == (float) $rate) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rates items are charged (rates with items), then the ones a new item would get (new_items, 'new' => true)
     * @return list<array{name: string, rate: string, included: bool, items: int, code: string, category: string, new: bool}>
     */
    public static function all_rates(array $vat): array
    {
        return array_merge(
            array_values(array_filter($vat['rates'] ?? [], static fn (array $r): bool => (int) $r['items'] > 0)),
            array_values($vat['new_items'] ?? [])
        );
    }

    /**
     * Where $rates are charged, in plain words with the screen to change each, e.g.
     * "Taxes > Tax rates: the tax code DEFAULT charges 12% VAT on the tax category VAT (1,444 items)"
     */
    public static function where(array $vat, array $rates): string
    {
        $destination = ($vat['system'] ?? '') === 'destination';
        // a rate the items have and a new item gets too is said once
        $key = static fn (array $r): string => $r['code'] . '|' . $r['category'] . '|' . $r['name'] . '|' . self::rate((string) $r['rate']);
        $new = [];
        foreach ($rates as $r) {
            if (!empty($r['new'])) {
                $new[$key($r)] = true;
            }
        }
        $said = [];
        $lines = [];
        foreach ($rates as $r) {
            $rate = self::rate((string) $r['rate']);
            if ($destination && empty($r['new']) && isset($new[$key($r)])) {
                $lines[] = Lang::line('rpos_setup_where_rate_and_new', (string) $r['code'], $rate, (string) $r['name'], (string) $r['category'], number_format((int) $r['items']));
                $said[$key($r)] = true;
                continue;
            }
            if (!empty($r['new']) && isset($said[$key($r)])) {
                continue;
            }
            if (!empty($r['new'])) {
                $lines[] = $destination
                    ? Lang::line('rpos_setup_where_new_rate', (string) $r['code'], $rate, (string) $r['name'], (string) $r['category'])
                    : Lang::line('rpos_setup_where_new_items', $rate, (string) $r['name']);
            } else {
                $lines[] = $destination
                    ? Lang::line('rpos_setup_where_rate', (string) $r['code'], $rate, (string) $r['name'], (string) $r['category'], number_format((int) $r['items']))
                    : Lang::line('rpos_setup_where_items', number_format((int) $r['items']), $rate, (string) $r['name']);
            }
        }

        return implode(' ', array_unique($lines));
    }

    /** "12" for 12.0000, "2.5" for 2.500 */
    public static function rate(string $rate): string
    {
        if (!is_numeric($rate)) {
            return $rate;
        }
        $text = number_format((float) $rate, 4, '.', '');

        return rtrim(rtrim($text, '0'), '.');
    }

    /** A date typed as the BIR settings hold them (YYYY-MM-DD or the shop's m/d/Y), as YYYY-MM-DD; null when unreadable */
    public static function day(string $text): ?string
    {
        $text = trim($text);
        foreach (['Y-m-d', 'm/d/Y', 'n/j/Y', 'F j, Y', 'M j, Y'] as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $text);
            if ($date !== false && $date->format($format) === $text) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    private static function digits(string $text): string
    {
        return preg_replace('/\D/', '', $text) ?? '';
    }
}
