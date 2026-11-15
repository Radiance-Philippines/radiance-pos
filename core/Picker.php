<?php
namespace Radiance;

/**
 * The register pickers (Register Mode, Stock Location, Payment Type, Receiving Mode, Stock Source /
 * Destination): a select with class "selectpicker show-menu-arrow" and data-style "btn-default btn-sm", which
 * bootstrap-select 1.13.18 turns into a button and a menu. This draws the markup the plugin generates, so the CSS
 * for it (public/css/lib/bootstrap-select.min.css, the Radiance rules in tailwind.css and widgets.css)
 * draws it the same; ts/rpos-picker.ts opens it. The select stays inside, hidden as the plugin keeps it, and
 * holds the value: a pick sets it and sends its change event, so a form still posts it as before.
 */
final class Picker
{
    /**
     * @param array<string|int, string> $options value => label
     * @param array{id?: string, width?: string, disabled?: bool, tabindex?: int} $opts width: 'fit' (data-width="fit":
     *        the button as wide as its text), 'auto' (data-width="auto": the menu as wide as its longest option) or a CSS
     *        width such as '100%' (the plugin's setWidth: the picker that wide); tabindex: the button's place in a page
     *        that numbers its Tab order (the plugin moves the select's tabindex to its button)
     */
    public static function select(string $name, string $selected, array $options, array $opts = []): string
    {
        $id = (string) ($opts['id'] ?? '');
        $width = (string) ($opts['width'] ?? 'fit');
        $disabled = !empty($opts['disabled']);
        $tabindex = isset($opts['tabindex']) ? (int) $opts['tabindex'] : null;
        $menu_id = 'bs-select-' . ($id !== '' ? $id : $name);
        $values = array_map('strval', array_keys($options));
        if (!in_array($selected, $values, true)) {
            $selected = $values[0] ?? ''; // a select with nothing selected shows its first option
        }
        $label = $selected === '' && $values === [] ? '' : (string) $options[$selected];

        $wrapper = 'dropdown bootstrap-select show-menu-arrow bs3' . ($width === 'fit' ? ' fit-width' : '') . ($disabled ? ' disabled' : '');
        $style = $width !== 'fit' && $width !== 'auto' && $width !== '' ? ' style="width: ' . self::e($width) . ';"' : '';
        $html = '<div class="' . $wrapper . '"' . $style . ' data-rpos-picker>'
            . '<select name="' . self::e($name) . '"' . ($id !== '' ? ' id="' . self::e($id) . '"' : '')
            . ' class="selectpicker show-menu-arrow" data-style="btn-default btn-sm" data-width="' . self::e($width) . '" tabindex="-1" aria-hidden="true"' . ($disabled ? ' disabled' : '') . '>';
        foreach ($options as $value => $text) {
            $html .= '<option value="' . self::e((string) $value) . '"' . ((string) $value === $selected ? ' selected' : '') . '>' . self::e((string) $text) . '</option>';
        }
        $html .= '</select>'
            . '<button type="button" class="btn dropdown-toggle btn-default btn-sm' . ($disabled ? ' disabled' : '') . '" data-toggle="dropdown" role="combobox"'
            . ' aria-owns="' . self::e($menu_id) . '" aria-haspopup="listbox" aria-expanded="false"' . ($id !== '' ? ' data-id="' . self::e($id) . '"' : '')
            . ($disabled ? ' tabindex="-1" aria-disabled="true"' : ($tabindex !== null ? ' tabindex="' . $tabindex . '"' : '')) . ' title="' . self::e($label) . '">'
            . '<div class="filter-option"><div class="filter-option-inner"><div class="filter-option-inner-inner">' . self::e($label) . '</div></div> </div>'
            . '<span class="bs-caret"><span class="caret"></span></span></button>'
            . '<div class="dropdown-menu open"' . ($width === 'auto' ? ' style="min-width: 0px;"' : '') . '>'
            . '<div class="inner open" role="listbox" id="' . self::e($menu_id) . '" tabindex="-1"><ul class="dropdown-menu inner " role="presentation">';
        $count = count($values);
        $i = 0;
        foreach ($options as $value => $text) {
            $on = (string) $value === $selected;
            $html .= '<li' . ($on ? ' class="selected active"' : '') . '><a role="option" class="dropdown-item' . ($on ? ' active selected' : '') . '"'
                . ' id="' . self::e($menu_id . '-' . $i) . '" tabindex="0" aria-setsize="' . $count . '" aria-posinset="' . ($i + 1) . '" aria-selected="' . ($on ? 'true' : 'false') . '"'
                . ' data-value="' . self::e((string) $value) . '"><span class="text">' . self::e((string) $text) . '</span></a></li>';
            $i++;
        }

        return $html . '</ul></div></div></div>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
