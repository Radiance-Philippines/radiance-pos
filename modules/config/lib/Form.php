<?php
namespace RposConfig;

use Radiance\Lang;

/**
 * The Settings markup, the same structure and classes as RadOSPOS's views/configs/*.php (CodeIgniter form helpers),
 * so the built Radiance CSS and the floating labels (public/js/rpos-float.js) draw them as on OSPOS:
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

    /** form_input() with the OSPOS classes */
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
     * form_checkbox() plus a hidden '' of the same name before it, so an unticked box still posts (its "off" value);
     * the page's script disables both together when the box is disabled, and then neither is posted
     */
    public static function checkbox(string $name, bool $checked, array $attrs = [], ?string $value = null): string
    {
        $id = (string) ($attrs['id'] ?? $name);

        return '<input type="hidden" name="' . rpos_e($name) . '" value="" data-rpos-off-for="' . rpos_e($id) . '">'
            . '<input' . self::attrs(['type' => 'checkbox', 'name' => $name, 'id' => $id, 'value' => $value ?? $name, 'checked' => $checked] + $attrs) . '>';
    }

    public static function radio(string $name, string $value, bool $checked, string $label_key): string
    {
        return '<label class="tw-radio-inline"><input type="radio" name="' . rpos_e($name) . '" value="' . rpos_e($value) . '"' . ($checked ? ' checked' : '') . '> ' . rpos_t($label_key) . '</label>';
    }

    /** The (i) / (!) after a field, its text shown as a tooltip; $href: OSPOS's help link around it */
    public static function tip(string $key, string $icon = 'info-sign', ?string $href = null): string
    {
        $span = '<span class="glyphicon glyphicon-' . $icon . '" data-toggle="tooltip" data-placement="right" tabindex="0" role="img" aria-label="' . rpos_t($key) . '" title="' . rpos_t($key) . '"></span>';
        if ($href !== null) {
            $span = '<a href="' . rpos_e($href) . '" target="_blank" rel="noopener">' . $span . '</a>';
        }

        return '<label class="tw-form-label rpos-tip">' . $span . '</label>';
    }

    /** A text row: label + one column with the input (and an input-group addon icon when $icon is set) */
    public static function text_row(string $label_key, string $name, string $value, string $col = 'tw-col-2', bool $required = false, array $attrs = [], ?string $icon = null, ?string $suffix = null): string
    {
        if ($required) {
            $attrs['class'] = ($attrs['class'] ?? 'tw-input tw-input-sm') . ' required';
        }
        $field = self::input($name, $value, $attrs);
        if ($icon !== null || $suffix !== null) {
            $field = '<div class="input-group tw-input-group">'
                . ($icon !== null ? '<span class="tw-input-group-addon tw-input-group-addon-sm"><span class="glyphicon glyphicon-' . $icon . '"></span></span>' : '')
                . $field
                . ($suffix !== null ? '<span class="tw-input-group-addon tw-input-group-addon-sm">' . rpos_e($suffix) . '</span>' : '')
                . '</div>';
        }

        return self::row(self::label($label_key, (string) ($attrs['id'] ?? $name), $required), self::col($col, $field));
    }

    public static function textarea_row(string $label_key, string $name, string $value, string $col = 'tw-col-6', bool $required = false, array $attrs = []): string
    {
        if ($required) {
            $attrs['class'] = ($attrs['class'] ?? 'tw-input tw-input-sm') . ' required';
        }

        return self::row(self::label($label_key, $name, $required), self::col($col, self::textarea($name, $value, $attrs)));
    }

    public static function select_row(string $label_key, string $name, array $options, string $selected, string $col = 'tw-col-2', array $attrs = []): string
    {
        return self::row(self::label($label_key, $name), self::col($col, self::select($name, $options, $selected, $attrs)));
    }

    /** A checkbox row (a caption row in the floating-label layout), with an optional tooltip after the box */
    public static function checkbox_row(string $label_key, string $name, bool $checked, ?string $tip_key = null, string $col = 'tw-col-1', string $tip_icon = 'info-sign', ?string $tip_href = null, ?string $value = null): string
    {
        $html = self::checkbox($name, $checked, [], $value);
        if ($tip_key !== null) {
            $html .= "\n&nbsp;\n" . self::tip($tip_key, $tip_icon, $tip_href); // RadOSPOS: a space, &nbsp, a space, then the (i)
        }

        return self::row(self::label($label_key, $name), self::col($col, $html));
    }

    /** The required-fields note and the (server-filled) error list at the top of every tab */
    public static function head(string $tab): string
    {
        return '<div id="required_fields_message">' . rpos_t('common_fields_required_message') . '</div>' . self::errors($tab, []);
    }

    /**
     * The tab's error list (jQuery validate's errorLabelContainer in OSPOS); $oob: sent back by a save to replace it.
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

    public static function submit(string $name): string
    {
        return '<input type="submit" name="' . rpos_e($name) . '" id="' . rpos_e($name) . '" value="' . rpos_t('common_submit') . '" class="tw-btn tw-btn-primary tw-btn-sm tw-float-right">';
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
            'hx-disabled-elt' => 'find input[type=submit]',
            'novalidate' => true,
            'data-rpos-config-form' => true,
        ]) . '>' . rpos_csrf_field();
    }

    public static function line(string $key, string ...$args): string
    {
        return Lang::line($key, ...$args);
    }
}
