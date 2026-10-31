<?php
use Radiance\Pos\Coverage;
use Radiance\Pos\SqliteStore;

/**
 * Which goods the special discounts cover, as the Items screens set it (#99; core/Pos/Coverage, migrations/0015): each
 * category's mark per code (Items > Categories, a whole category at once) and an item's own marks over its category's
 * (the item form, Bulk Edit). No mark: covered, as every item was before #99. Every save is stamped with who and when;
 * nothing here touches a table the shop's data came in. Also the setup check's list of categories a manager should look at (review()).
 */
final class Item_coverage
{
    /**
     * Words in a category's name that say it is not medicine (food, drinks, toiletries, household goods ...): no code's
     * discount covers such goods (RR 7-2010: "do not include food"; RR 5-2017: medicines only). English and Filipino
     * word stems; only for the setup check's review list, never to change a mark.
     */
    public const NOT_MEDICINE = '/\b(snacks?|chips?|cand(y|ies)|chocolates?|biscuits?|cookies?|crackers?|junk ?foods?|foods?|grocer\w*|beverages?|drinks?|juices?|sodas?|soft ?drinks?|coffee|noodles?|canned|breads?|ice ?creams?|frozen|rice|sugar|condiments?|cigarettes?|tobacco|vapes?|alcohol\w*|liquors?|beers?|wines?|toiletr\w*|cosmetic\w*|beauty|make-?up|personal care|hygiene|soaps?|shampoos?|conditioners?|lotions?|perfumes?|colognes?|deodor\w*|toothpastes?|toothbrush\w*|tissues?|napkins?|household|detergents?|cleaning|school|office|stationer\w*|toys?|gifts?|accessor\w*|batter(y|ies)|e-?load|gadgets?|pagkain|inumin|kendi|t?sitsirya|sabon|laruan|sigarilyo|alak|tinapay)\b/iu';

    /** Goods for a small child (milk, diapers): Solo Parent's (RR 1-2023), not a PWD's or a national athlete's */
    public const CHILD_GOODS = '/\b(milks?|formula|bab(y|ies)|infants?|diapers?|nappies|gatas)\b/iu';

    public function __construct(private object $db, private int $person_id)
    {
    }

    /** Whether the shop file has the coverage tables (migration 0015) */
    public function ready(): bool
    {
        return SqliteStore::coverage_ready($this->db);
    }

    /** code => true for every code: what a category or item without a mark gets */
    public static function all_covered(): array
    {
        return array_fill_keys(Coverage::CODES, true);
    }

    /**
     * Every category of the shop's items (deleted items left out), in name order: its items, how many of them have
     * their own mark, its mark per code, whether a manager saved any mark on it, and whether it should be reviewed (its
     * name does not look like medicine, it is still covered by some code, and no one saved a mark on it yet)
     * @return list<array{category: string, items: int, own: int, marks: array<string, bool>, saved: bool, review: list<string>}>
     */
    public function categories(): array
    {
        $rows = $this->db->select(
            "SELECT MIN(RTRIM(category, ' ')) AS category, COUNT(*) AS items FROM {items} WHERE deleted = 0
             GROUP BY RTRIM(category, ' ') COLLATE NOCASE ORDER BY RTRIM(category, ' ') COLLATE NOCASE"
        );
        $marks = [];
        $own = [];
        if ($this->ready()) {
            foreach ($this->db->select('SELECT category, code, covered FROM {rpos_category_coverage}') as $row) {
                $marks[mb_strtolower((string) $row['category'])][(string) $row['code']] = (int) $row['covered'] === 1;
            }
            foreach ($this->db->select(
                "SELECT RTRIM(i.category, ' ') AS category, COUNT(DISTINCT i.item_id) AS n FROM {rpos_item_coverage} c JOIN {items} i ON i.item_id = c.item_id
                 WHERE i.deleted = 0 GROUP BY RTRIM(i.category, ' ') COLLATE NOCASE"
            ) as $row) {
                $own[mb_strtolower((string) $row['category'])] = (int) $row['n'];
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $category = (string) $row['category'];
            $key = mb_strtolower($category);
            $saved = $marks[$key] ?? [];
            $out[] = [
                'category' => $category,
                'items' => (int) $row['items'],
                'own' => $own[$key] ?? 0,
                'marks' => $saved + self::all_covered(),
                'saved' => $saved !== [],
                'review' => $saved === [] ? self::doubtful($category) : [],
            ];
        }

        return $out;
    }

    /** One category's row (categories()), or null when no item has it */
    public function category(string $category): ?array
    {
        $category = Coverage::category($category);
        foreach ($this->categories() as $row) {
            if (mb_strtolower($row['category']) === mb_strtolower($category)) {
                return $row;
            }
        }

        return null;
    }

    /** A category's mark per code (covered where none was saved) */
    public function category_marks(string $category): array
    {
        $marks = self::all_covered();
        if ($this->ready()) {
            foreach ($this->db->select('SELECT code, covered FROM {rpos_category_coverage} WHERE category = :c', ['c' => Coverage::category($category)]) as $row) {
                $marks[(string) $row['code']] = (int) $row['covered'] === 1;
            }
        }

        return $marks;
    }

    /** Saves $marks (code => covered) for a whole category, stamped; codes not given keep theirs */
    public function save_category(string $category, array $marks, string $now): void
    {
        $category = Coverage::category($category);
        $this->db->transaction(function (object $db) use ($category, $marks, $now): void {
            foreach ($marks as $code => $covered) {
                if (!Coverage::code((string) $code)) {
                    continue;
                }
                $db->exec(
                    'INSERT INTO {rpos_category_coverage} (category, code, covered, updated_at, updated_by) VALUES (:c, :code, :covered, :now, :by)
                     ON CONFLICT (category, code) DO UPDATE SET covered = excluded.covered, updated_at = excluded.updated_at, updated_by = excluded.updated_by',
                    ['c' => $category, 'code' => (string) $code, 'covered' => $covered ? 1 : 0, 'now' => $now, 'by' => $this->person_id]
                );
            }
        });
    }

    /** An item's own marks (code => covered), or null: it follows its category */
    public function item_marks(int $item_id): ?array
    {
        if (!$this->ready()) {
            return null;
        }
        $rows = $this->db->select('SELECT code, covered FROM {rpos_item_coverage} WHERE item_id = :id', ['id' => $item_id]);
        if ($rows === []) {
            return null;
        }
        $marks = [];
        foreach ($rows as $row) {
            $marks[(string) $row['code']] = (int) $row['covered'] === 1;
        }

        // in the screens' order; a code without a row (none is saved so) is covered
        return array_merge(self::all_covered(), $marks);
    }

    /**
     * Gives items their own marks ($marks: code => covered for every code), or takes them away (null: the category's).
     * One item (the item form) joins the save's own transaction; many (Bulk Edit) go in batches, as every bulk write.
     */
    public function save_items(array $item_ids, ?array $marks, string $now): void
    {
        $write = function (object $db, int $item_id) use ($marks, $now): void {
            $db->exec('DELETE FROM {rpos_item_coverage} WHERE item_id = :id', ['id' => $item_id]);
            foreach ($marks ?? [] as $code => $covered) {
                $db->insert('rpos_item_coverage', ['item_id' => $item_id, 'code' => (string) $code, 'covered' => $covered ? 1 : 0, 'updated_at' => $now, 'updated_by' => $this->person_id]);
            }
        };
        if (count($item_ids) === 1) {
            $this->db->transaction(fn (object $db) => $write($db, (int) $item_ids[array_key_first($item_ids)]));

            return;
        }
        $this->db->in_batches(array_map('intval', $item_ids), $write);
    }

    /**
     * What the item form or Bulk Edit posted: ['mode' => 'category' | 'own', 'marks' => code => covered (own)], or null
     * when it posted nothing about it (an old form, Bulk Edit's "do nothing"): nothing changes then
     * @return array{mode: string, marks: array<string, bool>|null}|null
     */
    public static function parse(array $post): ?array
    {
        $mode = $post['rpos_cover_mode'] ?? null;
        if ($mode === 'category') {
            return ['mode' => 'category', 'marks' => null];
        }
        if ($mode !== 'own') {
            return null;
        }
        $ticked = is_array($post['rpos_cover'] ?? null) ? $post['rpos_cover'] : [];
        $marks = [];
        foreach (Coverage::CODES as $code) {
            $marks[$code] = isset($ticked[$code]) && $ticked[$code] === '1';
        }

        return ['mode' => 'own', 'marks' => $marks];
    }

    /**
     * The codes a category's name says it should not be covered by (its marks being the default): every code for goods
     * that are not medicine, PWD's and NAAC's for a small child's goods (SC covers adult diapers, Solo Parent the child's)
     * @return list<string>
     */
    public static function doubtful(string $category): array
    {
        if (preg_match(self::NOT_MEDICINE, $category) === 1) {
            return Coverage::CODES;
        }
        if (preg_match(self::CHILD_GOODS, $category) === 1) {
            return ['PWD', 'NAAC'];
        }

        return [];
    }

    /**
     * The setup check's list (#95): categories whose name does not look like medicine (or that are a small child's
     * goods) still covered by the codes that should not cover them and never reviewed, and whether Solo Parent still
     * covers everything (no Solo Parent mark saved anywhere while the shop has items)
     * @return array{categories: list<array{category: string, items: int, codes: list<string>}>, sp_everything: bool}
     */
    public static function review(object $db): array
    {
        $coverage = new self($db, 0);
        if (!$coverage->ready()) {
            return ['categories' => [], 'sp_everything' => false];
        }
        $list = [];
        $items = 0;
        foreach ($coverage->categories() as $row) {
            $items += $row['items'];
            $codes = array_values(array_filter($row['review'], static fn (string $code): bool => $row['marks'][$code]));
            if ($codes !== []) {
                $list[] = ['category' => $row['category'] !== '' ? $row['category'] : '—', 'items' => $row['items'], 'codes' => $codes];
            }
        }
        $sp_marked = $db->value("SELECT 1 FROM {rpos_category_coverage} WHERE code = 'SP' UNION ALL SELECT 1 FROM {rpos_item_coverage} WHERE code = 'SP' LIMIT 1") !== null;

        return ['categories' => $list, 'sp_everything' => $items > 0 && !$sp_marked];
    }
}
