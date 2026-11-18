<?php
namespace RposConfig;

require_once __DIR__ . '/Sections.php';

use Radiance\Lang;

/**
 * The Settings markup, one structure and set of classes for every tab, so the built Radiance CSS and the floating
 * labels (ts/rpos-float.ts) draw them:
 *   <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
 *       <label class="tw-form-label tw-col-2 [required]">…</label>
 *       <div class="tw-col-N">field</div>
 *   </div>
 * Every value is escaped here; labels are language keys.
 */
final class Form
{
    public const ROW = 'form-group tw-form-group form-group-sm tw-form-group-sm';

    public static function attrs(array $attrs): string
    {
        $out = '';
        foreach ($attrs as $name => $value) {
            if ($value === false || $value === null) {
                continue;
            }
            $out .= ' ' . $name . ($value === true ? '' : '="' . rpos_e((string) $value) . '"');
        }

        return $out;
    }

    /** form_label(): the label of a row */
    public static function label(string $key, string $for, bool $required = false, string $col = 'tw-col-2', array $attrs = []): string
    {
        return '<label' . self::attrs(['for' => $for, 'class' => 'tw-form-label ' . $col . ($required ? ' required' : '')] + $attrs) . '>' . rpos_t($key) . '</label>';
    }

    /** One row: label + columns (each column's HTML already built) */
    public static function row(string $label, string ...$columns): string
    {
        return '<div class="' . self::ROW . '">' . $label . implode('', $columns) . '</div>';
    }

    public static function col(string $class, string $html): string
    {
        return '<div class="' . rpos_e($class) . '">' . $html . '</div>';
    }

    /** A text input with the form classes */
    public static function input(string $name, string $value, array $attrs = []): string
    {
        $attrs += ['type' => 'text', 'name' => $name, 'id' => $name, 'class' => 'tw-input tw-input-sm'];

        return '<input' . self::attrs($attrs + ['value' => $value]) . '>';
    }

    public static function textarea(string $name, string $value, array $attrs = []): string
    {
        $attrs += ['name' => $name, 'id' => $name, 'class' => 'tw-input tw-input-sm', 'cols' => '40', 'rows' => '10'];

        // the newline after the tag is dropped by the browser, so a value that starts with one keeps it
        return '<textarea' . self::attrs($attrs) . ">\n" . rpos_e($value) . '</textarea>';
    }

    /** form_dropdown(): $options value => label (labels already in the shop's language) */
    public static function select(string $name, array $options, string $selected, array $attrs = []): string
    {
        $attrs += ['name' => $name, 'id' => $name, 'class' => 'tw-input tw-input-sm'];
        $html = '<select' . self::attrs($attrs) . '>';
        foreach ($options as $value => $label) {
            $value = (string) $value;
            $html .= '<option value="' . rpos_e($value) . '"' . ($value === $selected ? ' selected' : '') . '>' . rpos_e((string) $label) . '</option>';
        }

        return $html . '</select>';
    }

    /**
     * $options with the stored value first when the list lacks it (a missing setting: "Not set"), so the page never
     * shows another choice as chosen and a save never changes it unseen; saving that value is refused until a listed
     * choice is made (Rules: a choice must be offered)
     */
    public static function keep(array $options, string $stored): array
    {
        if (array_key_exists($stored, $options)) {
            return $options;
        }

        return [$stored => $stored === '' ? Lang::line('rpos_setup_not_set') : $stored] + $options;
    }

    /**
     * form_checkbox() plus a hidden '' of the same name before it, so an unticked box still posts (its "off" value);
     * the page's script disables both together when the box is disabled, and then neither is posted
     */
    public static function checkbox(string $name, bool $checked, array $attrs = [], ?string $value = null): string
    {
        $id = (string) ($attrs['id'] ?? $name);

        // a box drawn disabled takes its twin with it, so neither is posted and the stored value stays
        return '<input type="hidden" name="' . rpos_e($name) . '" value="" data-rpos-off-for="' . rpos_e($id) . '"' . (!empty($attrs['disabled']) ? ' disabled' : '') . '>'
            . '<input' . self::attrs(['type' => 'checkbox', 'name' => $name, 'id' => $id, 'value' => $value ?? $name, 'checked' => $checked] + $attrs) . '>';
    }

    public static function radio(string $name, string $value, bool $checked, string $label_key): string
    {
        return '<label class="tw-radio-inline"><input type="radio" name="' . rpos_e($name) . '" value="' . rpos_e($value) . '"' . ($checked ? ' checked' : '') . '> ' . rpos_t($label_key) . '</label>';
    }

    /** The (i) / (!) after a field, its text shown as a tooltip; $href: a help link around it */
    public static function tip(string $key, string $icon = 'info-sign', ?string $href = null): string
    {
        $span = '<span class="glyphicon glyphicon-' . $icon . '" data-toggle="tooltip" data-placement="right" tabindex="0" role="img" aria-label="' . rpos_t($key) . '" title="' . rpos_t($key) . '"></span>';
        if ($href !== null) {
            $span = '<a href="' . rpos_e($href) . '" target="_blank" rel="noopener">' . $span . '</a>';
        }

        return '<label class="tw-form-label rpos-tip">' . $span . '</label>';
    }

    /**
     * A text row: label + one column with the input (and an input-group addon icon when $icon is set). $help: the
     * language key of the plain-words line under the field (what it is, where to find it; #89), tied to it by
     * aria-describedby; $after: more HTML under it (a live preview, the choices explained)
     */
    public static function text_row(string $label_key, string $name, string $value, string $col = 'tw-col-2', bool $required = false, array $attrs = [], ?string $icon = null, ?string $suffix = null, ?string $help = null, string $after = ''): string
    {
        if ($required) {
            $attrs['class'] = ($attrs['class'] ?? 'tw-input tw-input-sm') . ' required';
        }
        $id = (string) ($attrs['id'] ?? $name);
        $field = self::input($name, $value, self::described($attrs, $id, $help));
        if ($icon !== null || $suffix !== null) {
            $field = '<div class="input-group tw-input-group">'
                . ($icon !== null ? '<span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-' . $icon . '"></span></span>' : '')
                . $field
                . ($suffix !== null ? '<span class="tw-input-group-addon tw-input-group-addon-sm">' . rpos_e($suffix) . '</span>' : '')
                . '</div>';
        }

        return self::row(self::label($label_key, $id, $required), self::col($col, $field . self::help($help, $id) . $after));
    }

    public static function textarea_row(string $label_key, string $name, string $value, string $col = 'tw-col-6', bool $required = false, array $attrs = [], ?string $help = null, string $after = ''): string
    {
        if ($required) {
            $attrs['class'] = ($attrs['class'] ?? 'tw-input tw-input-sm') . ' required';
        }

        return self::row(self::label($label_key, $name, $required), self::col($col, self::textarea($name, $value, self::described($attrs, $name, $help)) . self::help($help, $name) . $after));
    }

    public static function select_row(string $label_key, string $name, array $options, string $selected, string $col = 'tw-col-2', array $attrs = [], ?string $help = null, string $after = ''): string
    {
        $id = (string) ($attrs['id'] ?? $name);

        return self::row(self::label($label_key, $id), self::col($col, self::select($name, $options, $selected, self::described($attrs, $id, $help)) . self::help($help, $id) . $after));
    }

    /**
     * The receipt's Return policy (#414): a choice of four (own text, no refund or exchange for change of mind, exchange
     * only, none), the own-text box only on "own text", a live preview of what the receipt prints and a gentle warning
     * on an own text that says "no return, no exchange" (RA 7394; ts/rpos-config.ts). $v reads a setting.
     */
    public static function return_policy(callable $v, string $col = 'tw-col-6'): string
    {
        $mode = \Radiance\ReturnPolicy::mode(['return_policy_mode' => $v('return_policy_mode'), 'return_policy' => $v('return_policy')]);
        $custom = $v('return_policy_custom') !== '' ? $v('return_policy_custom') : $v('return_policy');
        $labels = ['custom' => 'rpos_setup_return_policy_mode_custom', 'no_change_of_mind' => 'rpos_setup_return_policy_mode_no_change_of_mind',
            'exchange_only' => 'rpos_setup_return_policy_mode_exchange_only', 'none' => 'rpos_setup_return_policy_mode_none'];
        $texts = ['no_change_of_mind' => 'rpos_setup_return_policy_text_no_change_of_mind', 'exchange_only' => 'rpos_setup_return_policy_text_exchange_only'];
        $options = '';
        foreach (\Radiance\ReturnPolicy::MODES as $m) {
            $options .= '<option value="' . $m . '"' . ($m === $mode ? ' selected' : '')
                . ' data-text="' . rpos_e(isset($texts[$m]) ? Lang::line($texts[$m]) : '') . '" data-en="' . rpos_e(\Radiance\ReturnPolicy::effective($m, '')) . '">'
                . rpos_e(Lang::line($labels[$m])) . '</option>';
        }
        $select = '<select name="return_policy_mode" id="return_policy_mode" class="tw-input tw-input-sm" aria-describedby="return_policy_mode_help" data-rpos-retpol="' . rpos_e(Lang::line('rpos_setup_return_policy_preview_none')) . '">' . $options . '</select>';
        $shown = \Radiance\ReturnPolicy::effective($mode, $custom, Lang::code());
        $english = $mode === 'custom' ? '' : \Radiance\ReturnPolicy::effective($mode, '', 'en-US');
        $preview = '<p class="rpos-help" id="return_policy_preview" aria-live="polite"><span class="glyphicon glyphicon-eye-open" aria-hidden="true"></span> '
            . rpos_e(Lang::line('rpos_setup_return_policy_preview')) . ' <b data-rpos-retpol-text>' . ($shown === '' ? rpos_e(Lang::line('rpos_setup_return_policy_preview_none')) : nl2br(rpos_e($shown))) . '</b>'
            . '<span data-rpos-retpol-english' . (Lang::code() === 'en-US' || $english === '' ? ' hidden' : '') . '><br>' . rpos_e(Lang::line('rpos_setup_return_policy_preview_english')) . ' <b data-rpos-retpol-english-text>' . rpos_e($english) . '</b></span></p>';
        $warn = '<p class="rpos-help rpos-warn" id="return_policy_warn" role="status" data-rpos-retpol-warn' . ($mode === 'custom' && \Radiance\ReturnPolicy::is_illegal_wording($custom) ? '' : ' hidden') . '>'
            . '<span class="glyphicon glyphicon-warning-sign" aria-hidden="true"></span> ' . rpos_e(Lang::line('rpos_setup_return_policy_illegal_warning')) . '</p>';
        $own = '<div data-rpos-retpol-own' . ($mode === 'custom' ? '' : ' hidden') . '>'
            . self::row(self::label('common_return_policy', 'return_policy_custom', true), self::col($col, self::textarea('return_policy_custom', $custom, ['rows' => '3', 'class' => 'tw-input tw-input-sm required', 'aria-describedby' => 'return_policy_custom_help']) . self::help('rpos_setup_help_return_policy', 'return_policy_custom') . $warn))
            . '</div>';

        return self::row(self::label('rpos_setup_return_policy_label', 'return_policy_mode'), self::col($col, $select . self::help('rpos_setup_return_policy_help', 'return_policy_mode') . $preview))
            . $own;
    }

    /** A checkbox row (a caption row in the floating-label layout), with an optional tooltip after the box */
    public static function checkbox_row(string $label_key, string $name, bool $checked, ?string $tip_key = null, string $col = 'tw-col-1', string $tip_icon = 'info-sign', ?string $tip_href = null, ?string $value = null, ?string $help = null, array $attrs = [], string $after = ''): string
    {
        $id = (string) ($attrs['id'] ?? $name);
        $html = self::checkbox($name, $checked, self::described($attrs, $id, $help), $value);
        if ($tip_key !== null) {
            $html .= "\n&nbsp;\n" . self::tip($tip_key, $tip_icon, $tip_href); // a space, &nbsp, a space, then the (i)
        }

        return self::row(self::label($label_key, $id), self::col($col, $html . self::help($help, $id) . $after));
    }

    /**
     * The plain-words line under a field (#89: "every field explains itself"): <p id="<field>_help">, which the field
     * names in aria-describedby. '' without a key.
     */
    public static function help(?string $key, string $for, string ...$args): string
    {
        if ($key === null) {
            return '';
        }

        return '<p class="rpos-help" id="' . rpos_e($for) . '_help">' . rpos_e(Lang::line($key, ...$args)) . '</p>';
    }

    /** $attrs with aria-describedby naming the field's help line (kept with any it already names) */
    private static function described(array $attrs, string $id, ?string $help): array
    {
        if ($help !== null) {
            $attrs['aria-describedby'] = trim(($attrs['aria-describedby'] ?? '') . ' ' . $id . '_help');
        }

        return $attrs;
    }

    /**
     * What each choice of a list does (owner, 2026-10-25: "lagyan ng info icon at para saan ano ginagawa ng bawat isang
     * option"): an (i) "What each choice does" that opens, by tap or click, every choice with its meaning.
     * $choices: label (already in the shop's language) => meaning key; $note: a line after them (what the POS does)
     */
    public static function choices(string $for, array $choices, ?string $note = null): string
    {
        $html = '<details class="rpos-choices" id="' . rpos_e($for) . '_choices"><summary><span class="glyphicon glyphicon-info-sign" aria-hidden="true"></span> '
            . rpos_t('rpos_setup_choices_summary') . '</summary><dl>';
        foreach ($choices as $label => $key) {
            $html .= '<dt>' . rpos_e((string) $label) . '</dt><dd>' . rpos_t($key) . '</dd>';
        }
        $html .= '</dl>';
        if ($note !== null) {
            $html .= '<p class="rpos-choices-note">' . rpos_t($note) . '</p>';
        }

        return $html . '</details>';
    }

    /**
     * A value shown, not edited (the trade name from Information, how VAT is set up): a caption, the value, its line
     * and where to change it
     */
    public static function shown_row(string $label_key, string $id, string $value_html, ?string $help = null, string $col = 'tw-col-6'): string
    {
        return '<div class="' . self::ROW . ' rpos-shown" id="' . rpos_e($id) . '_row">'
            . '<span class="tw-form-label tw-col-2 rpos-shown-label" id="' . rpos_e($id) . '_label">' . rpos_t($label_key) . '</span>'
            . self::col($col, '<div class="rpos-shown-value" id="' . rpos_e($id) . '" role="group" aria-labelledby="' . rpos_e($id) . '_label"' . ($help !== null ? ' aria-describedby="' . rpos_e($id) . '_help"' : '') . '>' . $value_html . '</div>' . self::help($help, $id))
            . '</div>';
    }

    /**
     * One section of a tab (#89: the tab in sections, each reusable on another tab and in the setup wizard): its title,
     * a line on what it is, then its rows. $open = false: a collapsed <details> (Advanced).
     */
    public static function section(string $id, string $title_key, ?string $intro_key, string $body, bool $open = true): string
    {
        $title = '<span class="rpos-section-title" id="section_' . rpos_e($id) . '_title">' . rpos_t($title_key) . '</span>';
        $intro = $intro_key !== null ? '<p class="rpos-section-intro">' . rpos_t($intro_key) . '</p>' : '';
        if (!$open) {
            return '<details class="rpos-section rpos-section-advanced" id="section_' . rpos_e($id) . '"><summary>' . $title . '</summary>' . $intro . $body . '</details>';
        }

        return '<section class="rpos-section" id="section_' . rpos_e($id) . '" aria-labelledby="section_' . rpos_e($id) . '_title"><h3 class="rpos-section-head">' . $title . '</h3>' . $intro . $body . '</section>';
    }

    /**
     * The checks of a tab (Checks): what is wrong with the stored settings and what to change, at the top of the tab
     * and redrawn by a save ($oob). A refusal (a save that posts its field is refused) reads in red, a warning in amber;
     * each links to the field it is about.
     * @param list<array{id: string, level: string, fields: list<string>, message: string}> $problems
     */
    public static function checks(string $tab, array $problems, bool $oob = false, ?array $here = null, bool $elsewhere = true, bool $badge = false): string
    {
        // a field on this page is linked by its id; one on another Settings tab by that tab's address
        $here ??= Sections::fields(Sections::TABS[$tab] ?? []);
        // $badge: the problems are the "BIR Compliant" badge's (Checks::bir_badge, #100): none left shows the badge earned
        $html = '<div id="' . rpos_e($tab) . '_checks" class="rpos-checks' . ($badge && $problems === [] ? ' rpos-checks-ok' : '') . '"' . ($oob ? ' hx-swap-oob="true"' : '')
            . ($problems !== [] || $badge ? ' role="status"' : '') . '>';
        if ($problems === []) {
            return $html . ($badge ? self::bir_badge(true, 0) . '<span class="rpos-checks-ok-text">' . rpos_t('rpos_setup_badge_ok_text') . '</span>' : '') . '</div>';
        }
        $html .= '<p class="rpos-checks-title">' . ($badge
            ? self::bir_badge(false, count($problems)) . ' <span class="rpos-checks-badge-text">' . rpos_t('rpos_setup_badge_fix_text') . '</span>'
            : rpos_t('rpos_setup_checks_title', (string) count($problems))) . '</p><ul>';
        foreach ($problems as $p) {
            $refuse = $p['level'] === 'refuse';
            $field = $p['fields'][0] ?? '';
            $other = $field !== '' && !in_array($field, $here, true) && $elsewhere ? Sections::tab_of($field) : null;
            $link = '';
            if (isset($p['href'])) {
                // a list in another module, already filtered (#101: Items' "Suggested VAT-exempt")
                $link = ' <a href="' . rpos_e(rpos_url((string) $p['href'])) . '" class="rpos-check-go">' . rpos_icon('arrow-right') . rpos_t('rpos_setup_check_open_tab', Lang::line('module_' . $field)) . '</a>';
            } elseif (in_array($field, ['taxes', 'customers'], true)) {
                // the module where it is changed (Taxes' rates, a customer's discount)
                $link = ' <a href="' . rpos_e(rpos_url($field)) . '" class="rpos-check-go">' . rpos_icon('arrow-right') . rpos_t('rpos_setup_check_open_tab', Lang::line('module_' . $field)) . '</a>';
            } elseif ($field !== '' && in_array($field, $here, true)) {
                $anchor = Sections::ANCHORS[$field] ?? $field;
                $link = ' <a href="#' . rpos_e($anchor) . '" class="rpos-check-go" data-rpos-go="' . rpos_e($anchor) . '">' . rpos_icon('arrow-right') . rpos_t('rpos_setup_check_go') . '</a>';
            } elseif ($other !== null) {
                $link = ' <a href="' . rpos_e(rpos_url('config/tab/' . $other)) . '" class="rpos-check-go">' . rpos_icon('arrow-right') . rpos_t('rpos_setup_check_open_tab', Lang::line(Sections::TAB_NAMES[$other] ?? 'module_config')) . '</a>';
            }
            $html .= '<li class="rpos-check rpos-check-' . ($refuse ? 'refuse' : 'warn') . '" data-rpos-check="' . rpos_e($p['id']) . '">'
                . '<span class="glyphicon glyphicon-' . ($refuse ? 'exclamation-sign' : 'warning-sign') . '" aria-hidden="true"></span> '
                . '<span>' . rpos_e($p['message']) . '</span>' . $link
                . '</li>';
        }

        return $html . '</ul></div>';
    }

    /** The required-fields note and the (server-filled) error list at the top of every tab */
    public static function head(string $tab): string
    {
        return '<div id="required_fields_message">' . rpos_t('common_fields_required_message') . '</div>' . self::errors($tab, []);
    }

    /**
     * The tab's error list; $oob: sent back by a save to replace it.
     * Each message names its field (data-field) so the page marks the row has-error.
     */
    public static function errors(string $tab, array $errors, bool $oob = false): string
    {
        $html = '<ul id="' . rpos_e($tab) . '_error_message_box" class="error_message_box"' . ($oob ? ' hx-swap-oob="true"' : '') . ($errors !== [] ? ' role="alert"' : '') . '>';
        foreach ($errors as $field => $message) {
            $html .= '<li><label class="has-error" data-field="' . rpos_e((string) $field) . '">' . rpos_e($message) . '</label></li>';
        }

        return $html . '</ul>';
    }

    /**
     * The "BIR Compliant" badge (#100): "✓ BIR Compliant" when earned (Checks::bir_badge ok), else "! BIR setup · N to fix";
     * $href: where the second one opens (the setup check, or Settings > Tax), null: not a link
     */
    public static function bir_badge(bool $ok, int $count, ?string $href = null): string
    {
        if ($ok) {
            return '<span class="rpos-bir-badge rpos-bir-badge-ok" title="' . rpos_t('rpos_setup_badge_ok_title') . '"><span class="rpos-bir-badge-mark" aria-hidden="true">✓</span> ' . rpos_t('rpos_setup_badge_ok') . '</span>';
        }
        $inner = '<span class="rpos-bir-badge-mark" aria-hidden="true">!</span> ' . rpos_t('rpos_setup_badge_fix', (string) $count);

        return $href !== null
            ? '<a class="rpos-bir-badge rpos-bir-badge-fix" href="' . rpos_e($href) . '" title="' . rpos_t('rpos_setup_badge_fix_title') . '">' . $inner . '</a>'
            : '<span class="rpos-bir-badge rpos-bir-badge-fix">' . $inner . '</span>';
    }

    public static function submit(string $name): string
    {
        return '<button type="submit" name="' . rpos_e($name) . '" id="' . rpos_e($name) . '" value="' . rpos_t('common_submit') . '" class="tw-btn tw-btn-primary tw-btn-sm tw-float-right">' . rpos_icon('save') . rpos_t('common_submit') . '</button>';
    }

    /**
     * The opening of a tab's form: posted with HTMX (the CSRF header comes from <body hx-headers>), the answer is a
     * toast and the rows it changed; also a plain POST target when scripts are off
     */
    public static function open(string $action, string $id, bool $multipart = false): string
    {
        return '<form' . self::attrs([
            'action' => rpos_url('config/' . $action),
            'method' => 'post',
            'id' => $id,
            'accept-charset' => 'utf-8',
            'enctype' => $multipart ? 'multipart/form-data' : null,
            'hx-post' => rpos_url('config/' . $action),
            'hx-swap' => 'none',
            'hx-encoding' => $multipart ? 'multipart/form-data' : null,
            'hx-disabled-elt' => 'find button[type=submit]',
            'novalidate' => true,
            'data-rpos-config-form' => true,
        ]) . '>' . rpos_csrf_field();
    }

    public static function line(string $key, string ...$args): string
    {
        return Lang::line($key, ...$args);
    }
}
