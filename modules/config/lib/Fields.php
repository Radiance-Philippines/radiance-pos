<?php
namespace RposConfig;

require_once __DIR__ . '/Sections.php';
require_once __DIR__ . '/Rules.php';
require_once __DIR__ . '/Checks.php';

use Radiance\Lang;

/**
 * The shop's Settings sections as data, for admin.radianceph.com (owner, 2026-10-25: "allow edit config here"; Edit
 * config = "Both": the shop's Settings as inside the POS, with the same checks, every change logged; #98).
 * Nothing is written twice: each section is drawn by its own view, exactly as Settings and the setup wizard draw it
 * (Sections::render), and read back from that HTML: every field with its label, its plain-words line, its choices and
 * what each does, and its value as the page shows it. A change asked for is posted as the page would post it, through
 * the same rules (Rules::sections) and the same BIR setup checks (Checks), so what Settings refuses is refused here,
 * in Settings' own words, and nothing is saved.
 * Plain PHP; tools/shop-config.php reads the shop and writes the files. Unit-tested (tests/ShopConfigTest.php).
 */
final class Fields
{
    /** The admin's tabs: Settings' tabs that hold the sections (Sections::TAB_NAMES), in Settings' order */
    public const TABS = [
        'info' => ['info_business'],
        'general' => ['cash_open'],
        'tax' => Sections::TABS['tax'],
        'locale' => Sections::TABS['locale'],
        'receipt' => ['receipt_basics'],
    ];

    /** What a field, a section, a tab or a check is read with: Settings' own words */
    public const LANG_FILES = ['common', 'module', 'config', 'rpos_config', 'items', 'sales', 'suppliers', 'enum', 'error', 'rpos_extra', 'rpos_bir', 'rpos_setup', 'rpos_admin'];

    /**
     * Every tab with its sections, drawn from $data as Settings passes it to a section (c: the settings; vat, lists,
     * example). A section on no tab (a new one) comes last, on "Other".
     * @return list<array{id: string, title: string, sections: list<array<string, mixed>>}>
     */
    public static function tabs(array $data): array
    {
        $tabs = self::TABS;
        $placed = array_merge(...array_values($tabs));
        $other = array_values(array_diff(array_keys(Sections::ALL), $placed));
        if ($other !== []) {
            $tabs['other'] = $other;
        }
        $out = [];
        foreach ($tabs as $tab => $ids) {
            $out[] = [
                'id' => $tab,
                'title' => Lang::line(Sections::TAB_NAMES[$tab] ?? 'rpos_admin_tab_other'),
                'sections' => array_map(static fn (string $id): array => self::section($id, $data), $ids),
            ];
        }

        return $out;
    }

    /** One section drawn and read back */
    public static function section(string $id, array $data): array
    {
        return self::read($id, Sections::render($id, $data));
    }

    /**
     * Every field of $tabs (tabs()) by its name
     * @return array<string, array<string, mixed>>
     */
    public static function by_key(array $tabs): array
    {
        $out = [];
        foreach ($tabs as $tab) {
            foreach ($tab['sections'] as $section) {
                foreach ($section['items'] as $item) {
                    if ($item['kind'] === 'field') {
                        $out[$item['key']] = $item + ['section' => $section['id'], 'tab' => $tab['id']];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * A section's HTML as data: its title, the line on what it is, whether it is folded (Advanced), and its rows in the
     * page's order: fields, values shown and not edited (the trade name, how VAT is charged now), and notes
     * @return array{id: string, title: string, intro: ?string, advanced: bool, items: list<array<string, mixed>>}
     */
    public static function read(string $id, string $html): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
        $x = new \DOMXPath($doc);
        $root = $x->query('//*[@id="section_' . $id . '"]')->item(0);
        if (!$root instanceof \DOMElement) {
            throw new \InvalidArgumentException('radiance-pos: no Settings section ' . $id . ' drawn');
        }
        $class = static fn (string $name): string => 'contains(concat(" ", normalize-space(@class), " "), " ' . $name . ' ")';
        $intro = $x->query('.//p[' . $class('rpos-section-intro') . ']', $root)->item(0);
        $settings = Sections::ALL[$id] ?? [];
        $items = [];
        $row = 0;
        foreach ($x->query('.//div[' . $class('tw-form-group') . '] | .//p[' . $class('rpos-note') . ']', $root) as $node) {
            if (!$node instanceof \DOMElement) {
                continue;
            }
            if ($node->nodeName === 'p') {
                // a note inside a row belongs to the row
                if ($x->query('ancestor::div[' . $class('tw-form-group') . ']', $node)->length > 0) {
                    continue;
                }
                $level = 'info';
                foreach (['ok', 'warn', 'danger'] as $l) {
                    if (str_contains(' ' . $node->getAttribute('class') . ' ', ' rpos-note-' . $l . ' ')) {
                        $level = $l;
                    }
                }
                $items[] = ['kind' => 'note', 'text' => self::text($node), 'level' => $level, 'shown_when' => self::shown_when($x, $node)];
                continue;
            }
            if (str_contains(' ' . $node->getAttribute('class') . ' ', ' rpos-shown ')) {
                $items[] = self::shown($x, $node);
                continue;
            }
            // the fields of one row (Tax 1's name and rate) share its label, as on the page
            $row++;
            foreach ($x->query('.//input[@name and not(@type="hidden")] | .//select[@name] | .//textarea[@name]', $node) as $control) {
                if ($control instanceof \DOMElement) {
                    $items[] = self::field($x, $node, $control, $settings) + ['row' => $row];
                }
            }
        }

        return [
            'id' => $id,
            'title' => self::text($x->query('.//*[' . $class('rpos-section-title') . ']', $root)->item(0)),
            'intro' => $intro !== null ? self::text($intro) : null,
            'advanced' => $root->nodeName === 'details',
            'items' => $items,
        ];
    }

    /**
     * A change asked for, as Settings' page would post it: [post, sections, errors]. $fields: by_key(); $changes:
     * name => the new value ('1' / '0' for a box); $seen: name => the value the asker was shown. Refused here, before
     * the rules: a name that is not a field the admin may change, a box that is not '1' or '0', and a value that
     * changed in the shop after the asker saw it (they would overwrite what the shop's own people just saved).
     * @param array<string, array<string, mixed>> $fields
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $seen
     * @return array{post: array<string, string>, sections: list<string>, errors: array<string, string>}
     */
    public static function post(array $fields, array $changes, array $seen): array
    {
        $post = [];
        $sections = [];
        $errors = [];
        foreach ($changes as $key => $value) {
            $key = (string) $key;
            $field = $fields[$key] ?? null;
            if ($field === null || !$field['editable']) {
                $errors[$key] = Lang::line('rpos_admin_not_editable', $field['label'] ?? $key);
                continue;
            }
            if (!is_string($value)) {
                $errors[$key] = Lang::line('rpos_admin_not_text', $field['label']);
                continue;
            }
            if (array_key_exists($key, $seen) && (string) $seen[$key] !== $field['value']) {
                $errors[$key] = Lang::line('rpos_admin_changed_since', $field['label'], self::shown_value($field));
                continue;
            }
            if ($field['type'] === 'checkbox') {
                if (!in_array($value, ['1', '0'], true)) {
                    $errors[$key] = Lang::line('rpos_admin_box_value', $field['label']);
                    continue;
                }
                // a ticked box posts its own value, an unticked one its hidden '' (Form::checkbox)
                $post[$key] = $value === '1' ? (string) $field['on_value'] : '';
            } else {
                $post[$key] = $value;
            }
            $sections[$field['section']] = true;
        }

        return ['post' => $post, 'sections' => array_keys($sections), 'errors' => $errors];
    }

    /** A field's value in words: the chosen option's label, Yes / No for a box, (empty) for nothing */
    public static function shown_value(array $field): string
    {
        $value = (string) $field['value'];
        if ($field['type'] === 'checkbox') {
            return Lang::line($value === '1' ? 'rpos_admin_yes' : 'rpos_admin_no');
        }
        foreach ($field['options'] ?? [] as $option) {
            if ($option['value'] === $value) {
                return $option['label'] !== '' ? $option['label'] : Lang::line('rpos_admin_empty');
            }
        }

        return $value !== '' ? $value : Lang::line('rpos_admin_empty');
    }

    /**
     * The problems of the settings (Checks) with the sections each is about (none: it is changed elsewhere, as in the
     * Taxes module), for the admin to show at the top and beside each section
     * @param list<array{id: string, level: string, fields: list<string>, message: string}> $problems
     * @return list<array<string, mixed>>
     */
    public static function problems(array $problems): array
    {
        return array_map(static function (array $p): array {
            $sections = [];
            foreach (Sections::ALL as $id => $keys) {
                if (array_intersect($p['fields'], $keys) !== []) {
                    $sections[] = $id;
                }
            }

            return $p + ['sections' => $sections];
        }, $problems);
    }

    // ---------------------------------------------------------------- reading the HTML

    /** One field: its label, line, type, value as drawn, choices, and whether the admin may change it */
    private static function field(\DOMXPath $x, \DOMElement $row, \DOMElement $el, array $settings): array
    {
        $name = $el->getAttribute('name');
        $id = $el->getAttribute('id') !== '' ? $el->getAttribute('id') : $name;
        $type = $el->nodeName === 'input' ? strtolower($el->getAttribute('type') ?: 'text') : $el->nodeName;
        $label = $el->getAttribute('aria-label');
        if ($label === '') {
            $for = $x->query('.//label[@for="' . $id . '"]', $row)->item(0) ?? $x->query('.//label', $row)->item(0);
            $label = self::text($for);
        }
        $help = [];
        foreach (preg_split('/\s+/', trim($el->getAttribute('aria-describedby'))) ?: [] as $help_id) {
            $line = $help_id !== '' ? $x->query('//*[@id="' . $help_id . '"]')->item(0) : null;
            if ($line !== null) {
                $help[] = self::text($line);
            }
        }
        $options = [];
        $value = '';
        $on = null;
        if ($type === 'select') {
            foreach ($x->query('.//option', $el) as $option) {
                $options[] = ['value' => $option->getAttribute('value'), 'label' => self::text($option)];
            }
            $chosen = $x->query('.//option[@selected]', $el)->item(0) ?? $x->query('.//option', $el)->item(0);
            $value = $chosen instanceof \DOMElement ? $chosen->getAttribute('value') : '';
        } elseif ($type === 'textarea') {
            $value = (string) preg_replace('/^\r?\n/', '', $el->textContent);
        } elseif ($type === 'checkbox') {
            $value = $el->hasAttribute('checked') ? '1' : '0';
            $on = $el->getAttribute('value') !== '' ? $el->getAttribute('value') : $name;
        } elseif ($type !== 'file') {
            $value = $el->getAttribute('value');
        }
        $choices = [];
        $note = null;
        $details = $x->query('.//details[@id="' . $name . '_choices"]', $row)->item(0);
        if ($details instanceof \DOMElement) {
            $terms = $x->query('.//dt', $details);
            $meanings = $x->query('.//dd', $details);
            foreach ($terms as $i => $term) {
                $choices[] = ['label' => self::text($term), 'meaning' => self::text($meanings->item($i))];
            }
            $note = self::text($x->query('.//p[contains(@class, "rpos-choices-note")]', $details)->item(0)) ?: null;
        }
        $suffix = null;
        foreach ($x->query('.//span[contains(@class, "tw-input-group-addon")]', $row) as $addon) {
            if (self::text($addon) !== '' && $addon->parentNode?->isSameNode($el->parentNode)) {
                $suffix = self::text($addon);
            }
        }
        $preview = $x->query('.//p[contains(@class, "rpos-preview")]', $row)->item(0);
        $label_el = $x->query('.//label[@for="' . $id . '"]', $row)->item(0);
        $required = ($label_el instanceof \DOMElement && str_contains(' ' . $label_el->getAttribute('class') . ' ', ' required '))
            || str_contains(' ' . $el->getAttribute('class') . ' ', ' required ');
        $attr = static fn (string $a): ?string => $el->getAttribute($a) !== '' ? $el->getAttribute($a) : null;

        return [
            'kind' => 'field',
            'key' => $name,
            'label' => $label,
            'help' => $help !== [] ? implode(' ', array_unique($help)) : null,
            'type' => $type,
            'value' => $value,
            'options' => $type === 'select' ? $options : null,
            'choices' => $choices !== [] ? $choices : null,
            'choices_note' => $note,
            'required' => $required,
            'editable' => in_array($name, $settings, true) && !$el->hasAttribute('disabled') && $type !== 'file',
            'disabled' => $el->hasAttribute('disabled'),
            'placeholder' => $attr('placeholder'),
            'maxlength' => $attr('maxlength') !== null ? (int) $attr('maxlength') : null,
            'inputmode' => $attr('inputmode'),
            'suffix' => $suffix,
            'preview' => $preview !== null ? self::text($preview) : null,
            'shown_when' => self::shown_when($x, $el),
            'on_value' => $on,
        ];
    }

    /** A value shown and not edited: its caption, the value (its lines when it is a list) and its line */
    private static function shown(\DOMXPath $x, \DOMElement $row): array
    {
        $value = $x->query('.//*[contains(@class, "rpos-shown-value")]', $row)->item(0);
        $lines = [];
        $text = '';
        if ($value instanceof \DOMElement) {
            foreach ($x->query('.//li', $value) as $li) {
                $lines[] = self::text($li);
            }
            // the link to where it is changed in the POS is the POS's own
            $clone = $value->cloneNode(true);
            if ($clone instanceof \DOMElement) {
                foreach (iterator_to_array($clone->getElementsByTagName('a')) as $a) {
                    $a->parentNode?->removeChild($a);
                }
                $text = self::text($clone);
            }
        }

        return [
            'kind' => 'shown',
            'label' => self::text($x->query('.//*[contains(@class, "rpos-shown-label")]', $row)->item(0)),
            'text' => $lines === [] ? $text : null,
            'lines' => $lines !== [] ? $lines : null,
            'help' => self::text($x->query('.//p[contains(@class, "rpos-help")]', $row)->item(0)) ?: null,
            'shown_when' => self::shown_when($x, $row),
        ];
    }

    /**
     * When a part shows only for one VAT registration (Settings > Tax's "VAT and SC/PWD" blocks, which the page's
     * script shows as the VAT registration changes): ['bir_vat_status' => 'vat' | 'non_vat' | ''], else null
     */
    private static function shown_when(\DOMXPath $x, \DOMNode $node): ?array
    {
        $block = $x->query('ancestor-or-self::*[@data-rpos-vat-shows]', $node)->item(0);

        return $block instanceof \DOMElement ? ['bir_vat_status' => $block->getAttribute('data-rpos-vat-shows')] : null;
    }

    private static function text(?\DOMNode $node): string
    {
        return $node === null ? '' : trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $node->textContent)));
    }
}
