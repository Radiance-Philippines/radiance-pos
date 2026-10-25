<?php
require_once __DIR__ . '/Vat_exempt.php';
require_once __DIR__ . '/Item_rules.php';
require_once __DIR__ . '/Item_store.php';

use Radiance\Pos\Line;
use Radiance\Pos\Num;
use Radiance\Pos\Shop;
use Radiance\Pos\SqliteStore;
use Radiance\Pos\Tax;

/**
 * The VAT-exempt suggestions of a shop (#101) and the one write behind "Make it VAT-exempt": which items look exempt by
 * law (Vat_exempt::match) AND are charged 12% VAT now, as the register charges it (the item's own taxes, or the
 * default tax code's rates for its tax category); the two prices the shop may choose; the change itself; "Not this
 * one". Read on a shop's SQLite file (modules/db Db), unit-tested.
 *
 * Nothing changes without the button: a suggestion is only shown. The change (apply()), for each item in one
 * transaction: with destination tax, the item's tax category becomes the shop's VAT-exempt one ("VAT-exempt
 * (Sec. 109)", made once, no tax rate in any tax code; refused if someone has given it a rate); with the items' own
 * taxes, its taxes are removed (the receipts and the BIR books then read the line as VAT-exempt); its price stays or
 * comes down by the VAT inside it (the receipt's own VAT for one unit, rounded half up), and a lower price is announced
 * on the notice board as any SRP change (C-025). Each item's choice and what it matched is kept in
 * rpos_vat_exempt_items (migrations/0016), with "Not this one" (the suggestion stops for that item).
 */
final class Vat_exempt_store
{
    /** The tax category the button makes the item's, with no tax rate (destination tax) */
    public const CATEGORY = 'VAT-exempt (Sec. 109)';

    /** The shop's switch: the suggestions show only where it is '1' (demo first; no migration writes it) */
    public const SWITCH = 'rpos_vat_exempt_hints';

    public const KEEP = 'keep';
    public const LOWER = 'lower';

    public const DISMISSED = 'dismissed';
    public const EXEMPTED = 'exempted';

    /** BIR's VAT rate */
    private const VAT = '12';

    private ?Tax $tax = null;
    private ?SqliteStore $engine = null;

    /**
     * @param object $db modules/db Db
     * @param array<string, string> $config the shop's settings (app_config)
     */
    public function __construct(private object $db, private array $config, private int $person_id = 0)
    {
    }

    /**
     * Whether this shop gets suggestions: its switch is on and it is not a non-VAT shop (a VAT-registered shop, or
     * one whose registration is not set, as long as an item is charged VAT: each item is checked, charged())
     */
    public static function enabled(array $config): bool
    {
        return trim((string) ($config[self::SWITCH] ?? '')) === '1' && trim((string) ($config['bir_vat_status'] ?? '')) !== 'non_vat';
    }

    private function destination(): bool
    {
        return in_array((string) ($this->config['use_destination_based_tax'] ?? ''), ['1', 'use_destination_based_tax'], true);
    }

    /**
     * The suggestions among $rows (each with item_id, name, description, tax_category_id): item_id => the match
     * (Vat_exempt::match) for the items that match, are charged 12% VAT now and were not dismissed
     * @param list<array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public function suggestions(array $rows): array
    {
        if (!self::enabled($this->config)) {
            return [];
        }
        $matches = [];
        foreach ($rows as $row) {
            $match = Vat_exempt::match((string) ($row['name'] ?? ''), (string) ($row['description'] ?? ''));
            if ($match !== null) {
                $matches[(int) $row['item_id']] = ['row' => $row, 'match' => $match];
            }
        }
        if ($matches === []) {
            return [];
        }
        $states = $this->states(array_keys($matches));
        $out = [];
        foreach ($matches as $id => $m) {
            if (($states[$id]['state'] ?? '') === self::DISMISSED) {
                continue;
            }
            if ($this->charged($m['row'])) {
                $out[$id] = $m['match'];
            }
        }

        return $out;
    }

    /**
     * Every suggestion of the shop (the active items, not temporary ones): item_id => match, in item order
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        if (!self::enabled($this->config)) {
            return [];
        }

        return $this->suggestions($this->db->select('SELECT item_id, name, description, tax_category_id, unit_price FROM {items} WHERE deleted = 0 AND item_type IN (0, 1, 2) ORDER BY item_id'));
    }

    /** The one item's suggestion, null when it is none (not matched, not charged VAT, dismissed, the switch off) */
    public function suggestion(array $item): ?array
    {
        return $this->suggestions([$item])[(int) $item['item_id']] ?? null;
    }

    /**
     * The item's match even when dismissed (the dialog's "you said Not this one" line), null when it matches nothing
     * or is not charged VAT
     */
    public function dismissed_match(array $item): ?array
    {
        if (!self::enabled($this->config) || ($this->states([(int) $item['item_id']])[(int) $item['item_id']]['state'] ?? '') !== self::DISMISSED) {
            return null;
        }
        $match = Vat_exempt::match((string) ($item['name'] ?? ''), (string) ($item['description'] ?? ''));

        return $match !== null && $this->charged($item) ? $match : null;
    }

    /** Whether the register charges this item 12% VAT now (its own taxes, or the default code's rates for its category) */
    public function charged(array $item): bool
    {
        $engine = $this->engine();
        if (!$this->destination()) {
            foreach ($engine->item_taxes((int) $item['item_id']) as $tax) {
                if ($tax['percent']->eq(self::VAT)) {
                    return true;
                }
            }

            return false;
        }
        $category = $item['tax_category_id'] ?? null;
        $category = $category === null || $category === '' ? (int) ($this->config['default_tax_category'] ?? 0) : (int) $category;
        foreach ($engine->tax_rates((int) ($this->config['default_tax_code'] ?? 0), $category) as $rate) {
            if ($rate['tax_rate']->eq(self::VAT)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What one unit costs the customer now and after, worked out by the register's own tax engine (core/Pos/Tax):
     *   price: the shelf price (centavos); inside: the VAT inside it, rounded half up to the centavo as the receipt
     *   rounds it; on_top: VAT the register adds on top (a shop whose prices are before VAT); lower: the price less the
     *   VAT inside (= price when nothing is inside)
     * @return array{price: int, inside: int, on_top: int, lower: int}
     */
    public function prices(array $item): array
    {
        $price = (int) $item['unit_price'];
        $line = new Line();
        $line->line = 1;
        $line->item_id = (int) $item['item_id'];
        $line->quantity = Num::int(1);
        $line->price = Num::scaled($price, 2);
        $line->tax_category_id = ($item['tax_category_id'] ?? null) === null || $item['tax_category_id'] === '' ? null : (int) $item['tax_category_id'];
        $taxes = $this->tax()->cart_taxes([1 => $line], null, 'sale', false);
        $inside = Num::zero();
        $on_top = Num::zero();
        foreach ($taxes['item_taxes'] as $row) {
            if ((int) $row['tax_type'] === Tax::INCLUDED) {
                $inside = $inside->add($row['item_tax_amount']);
            } else {
                $on_top = $on_top->add($row['item_tax_amount']);
            }
        }
        $inside_c = $inside->round(2, Num::HALF_UP)->to_scaled(2);
        $on_top_c = $on_top->round(2, Num::HALF_UP)->to_scaled(2);

        return ['price' => $price, 'inside' => $inside_c, 'on_top' => $on_top_c, 'lower' => $price - $inside_c];
    }

    /**
     * "Make it VAT-exempt" on $item_ids with the price choice (KEEP or LOWER): only the ids that are suggestions now
     * are changed (each in its own transaction, so a long list never holds a cashier's sale); the rest are skipped
     * @param list<int> $item_ids
     * @return array{done: list<array{item_id: int, name: string, before: int, after: int}>, skipped: list<int>}
     */
    public function apply(array $item_ids, string $choice): array
    {
        if (!in_array($choice, [self::KEEP, self::LOWER], true)) {
            throw new InvalidArgumentException('radiance-pos: keep or lower');
        }
        $done = [];
        $skipped = [];
        $category = null;
        foreach (array_values(array_unique(array_map('intval', $item_ids))) as $item_id) {
            $item = $this->db->row('SELECT * FROM {items} WHERE item_id = :id AND deleted = 0', ['id' => $item_id]);
            $match = $item !== null ? $this->suggestion($item) : null;
            if ($match === null) {
                $skipped[] = $item_id;
                continue;
            }
            if ($this->destination()) {
                $category ??= $this->category();
            }
            $result = $this->db->transaction(function (object $db) use ($item, $match, $choice, $category): ?array {
                // read again inside the write lock: what was checked is what is changed
                $item = $db->row('SELECT * FROM {items} WHERE item_id = :id AND deleted = 0', ['id' => (int) $item['item_id']]);
                if ($item === null || !$this->charged($item)) {
                    return null;
                }
                $prices = $this->prices($item);
                $after = $choice === self::LOWER ? $prices['lower'] : $prices['price'];
                $now = date('Y-m-d H:i:s');
                $item_id = (int) $item['item_id'];
                if ($this->destination()) {
                    $before = ['tax_category_id' => $item['tax_category_id'] === null ? null : (int) $item['tax_category_id']];
                    $db->update('items', ['tax_category_id' => $category], 'item_id = :id', ['id' => $item_id]);
                } else {
                    $before = ['taxes' => array_map(static fn (array $t): array => [(string) $t['name'], (int) $t['percent']], $db->select('SELECT name, percent FROM {items_taxes} WHERE item_id = :id ORDER BY name, percent', ['id' => $item_id]))];
                    $db->exec('DELETE FROM {items_taxes} WHERE item_id = :id', ['id' => $item_id]);
                }
                if ($after !== $prices['price']) {
                    $db->update('items', ['unit_price' => $after], 'item_id = :id', ['id' => $item_id]);
                    (new Item_store($db, $this->person_id))->announce_price($item_id, (string) $item['name'], $prices['price'], $after, $now);
                }
                $this->record($item_id, self::EXEMPTED, $match, [
                    'price_choice' => $choice, 'price_before' => $prices['price'], 'price_after' => $after,
                    'tax_before' => (string) json_encode($before),
                ], $now);

                return ['item_id' => $item_id, 'name' => (string) $item['name'], 'before' => $prices['price'], 'after' => $after];
            });
            if ($result === null) {
                $skipped[] = $item_id;
            } else {
                $done[] = $result;
            }
        }

        return ['done' => $done, 'skipped' => $skipped];
    }

    /** "Not this one": the item's suggestion stops (kept, with who and when; restore() brings it back) */
    public function dismiss(int $item_id): bool
    {
        $item = $this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $item_id]);
        $match = $item !== null ? Vat_exempt::match((string) $item['name'], (string) ($item['description'] ?? '')) : null;
        if ($match === null) {
            return false;
        }
        $this->db->transaction(function () use ($item_id, $match): void {
            $this->record($item_id, self::DISMISSED, $match, [], date('Y-m-d H:i:s'));
        });

        return true;
    }

    /** Undo "Not this one" */
    public function restore(int $item_id): void
    {
        $this->db->exec('DELETE FROM {rpos_vat_exempt_items} WHERE item_id = :id AND state = :s', ['id' => $item_id, 's' => self::DISMISSED]);
    }

    /**
     * The kept rows (rpos_vat_exempt_items) of $item_ids: item_id => row (state, entry, person_id, changed_at …)
     * @param list<int> $item_ids
     * @return array<int, array<string, mixed>>
     */
    public function states(array $item_ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $item_ids), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->db->select('SELECT * FROM {rpos_vat_exempt_items} WHERE item_id IN (' . implode(',', $chunk) . ')') as $row) {
                $out[(int) $row['item_id']] = $row;
            }
        }

        return $out;
    }

    /**
     * The shop's VAT-exempt tax category: the one named CATEGORY, else made now (once). Refused when someone has given
     * it a tax rate (the button would then charge that rate, not exempt the item).
     */
    public function category(): int
    {
        return (int) $this->db->transaction(function (object $db): int {
            $id = $db->value('SELECT tax_category_id FROM {tax_categories} WHERE tax_category = :n AND deleted = 0 ORDER BY tax_category_id LIMIT 1', ['n' => self::CATEGORY]);
            if ($id !== null) {
                if ((int) $db->value('SELECT COUNT(*) FROM {tax_rates} WHERE rate_tax_category_id = :id AND tax_rate <> 0', ['id' => (int) $id]) > 0) {
                    throw new Vat_exempt_refusal('rpos_vat_exempt_category_has_rate');
                }

                return (int) $id;
            }
            $sequence = (int) ($db->value('SELECT MAX(tax_group_sequence) FROM {tax_categories} WHERE deleted = 0') ?? 0);

            return $db->insert('tax_categories', ['tax_category' => self::CATEGORY, 'tax_group_sequence' => $sequence + 1, 'deleted' => 0]);
        });
    }

    /** The list entry as one line, for the kept row and the notice: "D.123 Losartan Potassium 50 mg Film-Coated Tablet" */
    public static function entry_text(array $entry): string
    {
        return trim($entry[0] . '.' . $entry[1] . ' ' . $entry[2] . ' ' . $entry[3] . ' ' . $entry[4]);
    }

    private function record(int $item_id, string $state, array $match, array $extra, string $now): void
    {
        $list = Vat_exempt::list();
        $row = [
            'item_id' => $item_id,
            'state' => $state,
            'entry' => self::entry_text($match['entries'][0]),
            'source' => (string) ($list['source']['rmc'] ?? ''),
            'price_choice' => '',
            'price_before' => 0,
            'price_after' => 0,
            'tax_before' => '',
            'person_id' => $this->person_id,
            'changed_at' => $now,
        ];
        $this->db->exec('DELETE FROM {rpos_vat_exempt_items} WHERE item_id = :id', ['id' => $item_id]);
        $this->db->insert('rpos_vat_exempt_items', $extra + $row);
    }

    private function engine(): SqliteStore
    {
        return $this->engine ??= new SqliteStore($this->db);
    }

    private function tax(): Tax
    {
        return $this->tax ??= new Tax(new Shop($this->config), $this->engine());
    }
}

/** A refusal the person can act on (its language key): the VAT-exempt category has a rate */
final class Vat_exempt_refusal extends RuntimeException
{
    public function __construct(public readonly string $key)
    {
        parent::__construct('radiance-pos: ' . $key);
    }
}
