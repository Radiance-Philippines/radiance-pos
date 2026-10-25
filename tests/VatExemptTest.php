<?php
use PHPUnit\Framework\TestCase;
use Radiance\Pos\Num;
use RposConfig\Checks;

/*
 * #101 "VAT-exempt by law?" (owner, 2026-10-25: "add a notice to the item when opened or a chip when this item should
 * be vat exempted ... everything is suggestive, but include a CTA."; "make sure that clients will never have a penalty
 * on BIR."):
 * - the FDA's list as BIR published it (RMC No. 87-2026 Annex A): every section numbered without a gap, the circular's
 *   own counts, known rows where the annex prints them;
 * - matching (Vat_exempt::match): the generic as words whatever the salt and spacing, combinations only as listed
 *   combinations, the strength in the name, devices never, the false positives found in a shop's real names;
 * - on a shop file (Vat_exempt_store): a suggestion only for an item charged 12% VAT, in a shop that is not non-VAT and
 *   has the switch on; the two prices to the centavo through the register's own tax engine; the change only from the
 *   button (the tax category made once, no rate; or the item's taxes removed), the lower price announced, "Not this
 *   one" kept; nothing written by anything else;
 * - the setup check's line (Checks::shop) and the Items filter (Items_list).
 */
require_once __DIR__ . '/../modules/table/Table_query.php';
require_once __DIR__ . '/../modules/items/Item_rules.php';
require_once __DIR__ . '/../modules/items/Items_list.php';
require_once __DIR__ . '/../modules/items/Item_store.php';
require_once __DIR__ . '/../modules/items/Vat_exempt_store.php';
require_once __DIR__ . '/../modules/config/lib/Checks.php';

final class VatExemptTest extends TestCase
{
    /** A small list shaped like the FDA's (the real one is tested below) */
    private const LIST = [
        'source' => ['rmc' => 'RMC TEST', 'annex_url' => 'https://example.invalid/a.pdf'],
        'spellings' => ['Atorvastain' => 'Atorvastatin'],
        'groups' => ['B' => ['diabetes', 3], 'C' => ['cholesterol', 4], 'D' => ['hypertension', 6], 'E' => ['kidney', 2], 'F' => ['mental', 1]],
        'entries' => [
            ['B', 1, 'Metformin Hydrochloride', '500 mg', 'Tablet', 1],
            ['B', 2, 'Metformin Hydrochloride', '1 g', 'Film-Coated Tablet', 1],
            ['B', 3, 'Insulin Glargine (rDNA)', '100 IU/mL (3 mL)', 'Solution for Injection (SC)', 1],
            ['C', 1, 'Atorvastatin (as calcium)', '10 mg', 'Film-Coated Tablet', 2],
            ['C', 2, 'Atorvastain Calcium', '20 mg', 'Film-Coated Tablet', 2],
            ['C', 3, 'Ezetimibe + Simvastatin', '10 mg/20 mg', 'Tablet', 2],
            ['C', 4, 'Fenofibrate / Pravastatin Sodium', '160 mg/40 mg', 'Capsule', 2],
            ['D', 1, 'Losartan Potassium', '50 mg', 'Film-Coated Tablet', 3],
            ['D', 2, 'Losartan Potassium', '100 mg', 'Film-Coated Tablet', 3],
            ['D', 3, 'Amlodipine (as besilate)', '5 mg', 'Tablet', 3],
            ['D', 4, 'Amlodipine (as besilate)', '10 mg', 'Tablet', 3],
            ['D', 5, 'Amlodipine (as besilate) + Losartan potassium', '5 mg/50 mg', 'Tablet', 3],
            ['D', 6, 'Losartan Potassium + Hydrochlorothiazide', '50 mg/12.5 mg', 'Film-Coated Tablet', 3],
            ['E', 1, 'Sodium Bicarbonate', '650 mg', 'Tablet', 4],
            ['E', 2, 'Calcium Carbonate', '1,250 mg', 'Tablet', 4],
            ['F', 1, 'Lithium Carbonate', '450 mg', 'Extended-Release Tablet', 5],
        ],
    ];

    private static function m(string $name, string $description = ''): ?array
    {
        return Vat_exempt::match($name, $description, self::LIST);
    }

    /** The matched entries as "D.1" */
    private static function refs(?array $match): array
    {
        return $match === null ? [] : array_map(static fn (array $e): string => $e[0] . '.' . $e[1], $match['entries']);
    }

    // ------------------------------------------------------------------ matching

    public function test_a_generic_matches_whatever_the_salt_case_and_spacing(): void
    {
        $this->assertSame(['D.1'], self::refs(self::m('LOSARTAN POTASSIUM 50MG TAB')));
        $this->assertSame(['D.1'], self::refs(self::m('LOSARTAN 50MG TAB')), 'the salt is left out of the name');
        $this->assertSame(['D.1'], self::refs(self::m('RM LOSARTAN 50MG TAB')), 'a maker prefix');
        $this->assertSame(['D.2'], self::refs(self::m('Losartan 100 mg')));
        $this->assertSame(['D.4'], self::refs(self::m('AMLODIPINE 10MG TAB')), '"(as besilate)" is left out');
        $this->assertSame(['B.2'], self::refs(self::m('METFORMIN- 1000 MG')), '1 g is 1000 mg');
        $this->assertSame(['B.1'], self::refs(self::m('metformin hcl 500mg')));
        $this->assertSame('strength', self::m('LOSARTAN 50MG TAB')['level']);
        $this->assertSame(['D'], self::m('LOSARTAN 50MG TAB')['groups']);
        $this->assertSame(['losartan'], self::m('LOSARTAN 50MG TAB')['keys']);
    }

    public function test_a_name_without_a_strength_matches_every_strength_listed(): void
    {
        $match = self::m('LOSARTAN TAB');
        $this->assertSame(['D.1', 'D.2'], self::refs($match));
        $this->assertSame('generic', $match['level']);
    }

    public function test_a_strength_that_is_not_listed_is_no_match(): void
    {
        $this->assertNull(self::m('LOSARTAN 25MG TAB'), 'the list has 50 and 100 mg only');
        $this->assertNull(self::m('ATORVASTATIN 80MGTAB'), 'glued to the form, still read: 80 mg is not listed');
        $this->assertSame(['C.2'], self::refs(self::m('ATORVASTATIN 20MGTAB')));
    }

    public function test_combinations_match_only_the_listed_combination(): void
    {
        $this->assertSame(['D.5'], self::refs(self::m('Losartan+Amlodipine 50mg/5mg tab')), 'never the plain Losartan or Amlodipine rows');
        $this->assertSame(['D.5'], self::refs(self::m('AMLODIPINE + LOSARTAN TAB')));
        $this->assertNull(self::m('Losartan+Amlodipine 100mg/5mg tab'), 'the combination, not in that strength');
        $this->assertSame(['D.6'], self::refs(self::m('LOSARTAN + HYDROCHLOROTHIAZIDE 50/12.5MG')));
        $this->assertNull(self::m('AMLODIPINE+ATORVASTATIN 5/10MG'), 'two listed medicines, but not listed together');
        $this->assertNull(self::m('LOSARTAN + HCTZ 100MG/25MG TAB'), 'a listed medicine with something not read as one (this list has no abbreviations): nothing');
        $this->assertNull(self::m('LOSARTAN/HCTZ 50MG/12.5MG TAB'));
        $this->assertNull(self::m('LOSARTAN & HCTZ 50MG'));
        $this->assertNull(self::m('EZETIMIBE 10MG'), 'listed only together with Simvastatin');
        $this->assertSame(['C.3'], self::refs(self::m('EZETIMIBE+SIMVASTATIN 10/20MG')));
        $this->assertSame(['C.4'], self::refs(self::m('FENOFIBRATE + PRAVASTATIN 160/40MG')), 'a "/" between names on the list is a combination');
        $this->assertSame(['C.2'], self::refs(self::m('ATORVASTATIN CALCIUM 20 MG')), 'a misspelling on the list ("Atorvastain") is read as the usual spelling');
    }

    public function test_devices_and_other_items_never_match(): void
    {
        $this->assertNull(self::m('INSULIN SYRINGE    1/2 CC'));
        $this->assertNull(self::m('INSULIN GLARGINE PEN NEEDLE 4MM'));
        $this->assertSame(['B.3'], self::refs(self::m('INSULIN GLARGINE 100IU/ML 3ML PEN')));
        $this->assertNull(self::m('BIOGESIC 500MG'));
        $this->assertNull(self::m(''));
        $this->assertNull(self::m('CALCIUM 500MG'), 'Calcium Carbonate is the medicine: "calcium" alone is not it');
        $this->assertSame(['E.2'], self::refs(self::m('CALCIUM CARBONATE 1250MG')), '1,250 mg on the list');
        $this->assertSame(['E.1'], self::refs(self::m('SODIUM BICARBONATE 650MG TAB')));
        $this->assertSame(['F.1'], self::refs(self::m('LITHIUM 450MG ER TAB')), 'the carbonate after it is the salt');
        $this->assertNull(self::m('LOSARTANPOTASSIUM 50MG'), 'whole words only');
    }

    public function test_the_description_is_read_when_the_name_is_a_brand(): void
    {
        $match = self::m('COZAAR 50MG', 'losartan potassium');
        $this->assertSame(['D.1'], self::refs($match), 'the strength comes from the name');
        $this->assertSame('description', $match['via']);
        $this->assertNull(self::m('COZAAR 25MG', 'losartan potassium'));
        $this->assertNull(self::m('LOSARTAN + HCTZ', 'losartan potassium'), 'a name that rules itself out is not overruled by its description');
    }

    public function test_keys_and_strengths(): void
    {
        $this->assertSame(['afatinib'], Vat_exempt::keys('Afatinib (As Dimaleate)'));
        $this->assertSame(['amlodipine', 'losartan'], Vat_exempt::keys('Amlodipine (as besilate) + Losartan potassium'));
        $this->assertSame(['antithymocyte immunoglobulin'], Vat_exempt::keys('Antithymocyte Immunoglobulin (ATG) (Equine)'));
        $this->assertSame(['potassium citrate'], Vat_exempt::keys('Potassium Citrate'));
        $this->assertSame(['mycophenolate'], Vat_exempt::keys('Mycophenolate Mofetil'));
        $this->assertSame(['mg:5', 'mg:10'], Vat_exempt::strengths('5/10MG'));
        $this->assertSame(['mg:100', 'mg:25'], Vat_exempt::strengths('100MG/25MG TAB'));
        $this->assertSame(['mg:500'], Vat_exempt::strengths('500MG/5ML SUSP'));
        $this->assertSame(['iu:100'], Vat_exempt::strengths('100 IU/mL (3 mL)'));
        $this->assertSame(['mg:1000'], Vat_exempt::strengths('1G'));
        $this->assertSame(['mg:0.5'], Vat_exempt::strengths('500mcg'));
        $this->assertSame(['mg:1000'], Vat_exempt::strengths('1,000 mg'));
        $this->assertSame(['mg:250', 'mg:50'], Vat_exempt::strengths('250 mg + 50 mg (250 mg daily dose)'));
        $this->assertSame([], Vat_exempt::strengths('2 ULTRA 30S'));
        $this->assertTrue(Vat_exempt::joins('losartan/hctz'));
        $this->assertFalse(Vat_exempt::joins('losartan 50mg/5ml'));
    }

    // ------------------------------------------------------------------ the list itself

    public function test_the_list_is_rmc_87_2026_complete_and_numbered(): void
    {
        $list = Vat_exempt::list();
        $this->assertSame('RMC No. 87-2026', $list['source']['rmc']);
        $this->assertCount(2277, $list['entries']);
        $counts = [];
        foreach ($list['entries'] as $i => $entry) {
            $this->assertCount(6, $entry, 'row ' . $i);
            $counts[$entry[0]] = ($counts[$entry[0]] ?? 0) + 1;
            $this->assertSame($counts[$entry[0]], $entry[1], $entry[0] . ' is numbered 1.. without a gap');
            $this->assertNotSame('', trim($entry[2]), $entry[0] . '.' . $entry[1]);
        }
        $this->assertSame(['A' => 708, 'B' => 331, 'C' => 172, 'D' => 537, 'E' => 152, 'F' => 300, 'G' => 77], $counts, 'the circular\'s own counts');
        foreach ($list['groups'] as $letter => $group) {
            $this->assertSame($counts[$letter], $group[1]);
        }
        $find = static fn (string $ref): array => array_values(array_filter($list['entries'], static fn (array $e): bool => $e[0] . '.' . $e[1] === $ref))[0];
        $this->assertSame(['A', 1, 'Abemaciclib', '50 mg', 'Film-Coated Tablet', 1], $find('A.1'));
        $this->assertSame(['G', 77, 'Rifampicin + Isoniazid + Pyrazinamide', '75 mg/ 50 mg/150 mg', 'Dispersible Tablet', 85], $find('G.77'));
        $this->assertSame(['G', 72, 'Pretomanid', '200 mg', 'Tablet', 85], $find('G.72'));
    }

    public function test_real_shop_names_against_the_real_list(): void
    {
        $group = static fn (?array $m): array => $m['groups'] ?? [];
        // the names in the shops' own items, 2026-10-25 (a pharmacy's copy)
        $this->assertSame(['D'], $group(Vat_exempt::match('LOSARTAN 50MG TAB')));
        $this->assertSame(['D'], $group(Vat_exempt::match('AMLODIPINE 10MG TAB')));
        $this->assertSame(['B'], $group(Vat_exempt::match('METFORMIN 500MG TAB')));
        $this->assertSame(['C'], $group(Vat_exempt::match('ATORVASTATIN 20MG TAB')));
        $this->assertSame(['C'], $group(Vat_exempt::match('ROSUVASTATIN 10MG TAB')));
        $this->assertSame(['B'], $group(Vat_exempt::match('GLICLAZIDE 30MG')));
        $this->assertNull(Vat_exempt::match('INSULIN SYRINGE    1/2 CC'));
        $this->assertNull(Vat_exempt::match('BIOGESIC 500MG TAB'));
        $this->assertNull(Vat_exempt::match('PARACETAMOL 500MG TAB'));
        $this->assertNull(Vat_exempt::match('AMOXICILLIN 500MG CAP'));
        $this->assertSame(['D', 'E'], $group(Vat_exempt::match('LOSARTAN + HCTZ 100MG/25MG TAB')), 'HCTZ, the shops\' abbreviation, is Hydrochlorothiazide (listed for hypertension and kidney disease)');
        $this->assertSame('Losartan + Hydrochlorothiazide', Vat_exempt::match('LOSARTAN+HCTZ 50MG/12.5MG TAB')['entries'][0][2]);
        $this->assertSame('Tablet', Vat_exempt::match('FUROSEMIDE 20MG')['entries'][0][4], 'a plain weight is the tablet, not the 20 mg/2 mL injection');
        $this->assertSame(['D.23'], array_slice(self::refs(Vat_exempt::match('Losartan+Amlodipine 50mg/5mg tab')), 0, 1));
        // the combination asked about: Amlodipine + Atorvastatin IS on the list (High Cholesterol C.3-, Hypertension D.19-)
        $combo = Vat_exempt::match('AMLODIPINE+ATORVASTATIN 5MG/10MG TAB');
        $this->assertSame(['C', 'D'], $group($combo));
        foreach ($combo['entries'] as $entry) {
            $this->assertStringContainsString('+', $entry[2], 'never the plain Amlodipine or Atorvastatin rows');
        }
        $this->assertNull(Vat_exempt::match('AMLODIPINE+ATORVASTATIN 5MG/80MG TAB'), 'not in that strength');
        $this->assertNull(Vat_exempt::match('ASPIRIN 80MG TAB'), 'aspirin is listed only together with rosuvastatin');
        $this->assertNull(Vat_exempt::match('CLOPIDOGREL 75MG TAB'));
        $this->assertNull(Vat_exempt::match('SODIUM BICARBONATE 650MG'), 'listed only with sodium chloride');
        $this->assertSame(['F'], $group(Vat_exempt::match('MIRAZEP 30MG TAB')), 'a brand the FDA put in the generic column');
    }

    public function test_the_form_the_name_says(): void
    {
        $this->assertSame('solid', Vat_exempt::form('ATORVASTATIN 80MGTAB'));
        $this->assertSame('solid', Vat_exempt::form('Film-Coated Tablet'));
        $this->assertSame('parenteral', Vat_exempt::form('Powder for Solution for Injection (IV)'));
        $this->assertSame('parenteral', Vat_exempt::form('INSULIN GLARGINE 100IU/ML 3ML PEN'));
        $this->assertSame('liquid', Vat_exempt::form('LITHIUM 300MG/5ML SYRUP'));
        $this->assertNull(Vat_exempt::form('FUROSEMIDE 20MG'));
        $this->assertNull(self::m('METFORMIN 500MG INJ'), 'listed as a tablet only');
        $this->assertSame(['B.1'], self::refs(self::m('METFORMIN 500MG TAB')));
    }

    // ------------------------------------------------------------------ on a shop file

    private Db $db;
    private string $file;

    /** @var array<string, string> */
    private array $config = [];

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Manila');
        \Radiance\AppConfig::set_all(['currency_symbol' => '₱', 'currency_decimals' => '2', 'thousands_separator' => '1']);
    }

    protected function tearDown(): void
    {
        if (isset($this->file)) {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($this->file . $suffix);
            }
        }
    }

    /**
     * A shop file: destination tax (code DEFAULT, category VAT 12% inside the price, as most shops) or the items' own
     * taxes; a manager (1) with a stock location
     */
    private function shop(bool $destination, array $config = []): void
    {
        $this->file = sys_get_temp_dir() . '/rpos-vatx-' . bin2hex(random_bytes(4)) . '.sqlite';
        $this->db = Db::connect('vatx_' . bin2hex(random_bytes(3)), ['driver' => 'sqlite', 'path' => $this->file, 'create' => true]);
        $tables = array_keys(require __DIR__ . '/../core/schema_map.php');
        $sql = preg_replace_callback('/"([a-z_]+)"/', static fn (array $m): string => in_array($m[1], $tables, true) ? '"ospos_' . $m[1] . '"' : $m[0], (string) file_get_contents(__DIR__ . '/../migrations/0001_ospos_schema.sql'));
        $this->db->pdo()->exec($sql);
        rpos_test_live_tables($this->db);
        $this->db->insert('people', ['first_name' => 'Ana', 'last_name' => 'Manager', 'phone_number' => '', 'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => '']);
        $this->db->insert('employees', ['username' => 'manager', 'password' => 'x', 'person_id' => 1]);
        $this->db->insert('stock_locations', ['location_name' => 'stock', 'deleted' => 0]);
        $this->db->insert('modules', ['name_lang_key' => 'module_items', 'desc_lang_key' => 'module_items_desc', 'sort' => 1, 'module_id' => 'items']);
        $this->db->insert('permissions', ['permission_id' => 'items_stock', 'module_id' => 'items', 'location_id' => 1]);
        $this->db->insert('grants', ['permission_id' => 'items_stock', 'person_id' => 1, 'menu_group' => 'home']);
        $this->db->insert('tax_categories', ['tax_category' => 'VAT', 'tax_group_sequence' => 10, 'deleted' => 0]);
        $this->db->insert('tax_codes', ['tax_code' => 'DEFAULT', 'tax_code_name' => 'default', 'city' => '', 'state' => '', 'deleted' => 0]);
        $this->db->insert('tax_jurisdictions', ['jurisdiction_name' => 'Philippines', 'tax_group' => 'VAT', 'tax_type' => 0, 'reporting_authority' => 'BIR', 'tax_group_sequence' => 10, 'cascade_sequence' => 1, 'deleted' => 0]);
        $this->db->insert('tax_rates', ['rate_tax_code_id' => 1, 'rate_tax_category_id' => 1, 'rate_jurisdiction_id' => 1, 'tax_rate' => 120000, 'tax_rounding_code' => 1]);
        $this->config = $config + ['use_destination_based_tax' => $destination ? '1' : '0', 'default_tax_code' => '1', 'default_tax_category' => '1',
            'tax_included' => '1', 'currency_decimals' => '2', 'tax_decimals' => '2', 'bir_vat_status' => 'vat', Vat_exempt_store::SWITCH => '1'];
    }

    private function item(string $name, int $price, ?int $category = null, array $taxes = []): int
    {
        $id = $this->db->insert('items', ['name' => $name, 'category' => 'MEDICINE', 'description' => '', 'cost_price' => 100, 'unit_price' => $price,
            'allow_alt_description' => 0, 'is_serialized' => 0, 'tax_category_id' => $category]);
        foreach ($taxes as [$tax, $percent]) {
            $this->db->insert('items_taxes', ['item_id' => $id, 'name' => $tax, 'percent' => $percent]);
        }

        return $id;
    }

    private function store(): Vat_exempt_store
    {
        return new Vat_exempt_store($this->db, $this->config, 1);
    }

    /** What could change: the items, their taxes, the categories, the notices, the kept answers */
    private function snapshot(): array
    {
        $out = [];
        foreach (['items', 'items_taxes', 'tax_categories', 'tax_rates', 'notices', 'rpos_vat_exempt_items'] as $table) {
            $out[$table] = $this->db->select('SELECT * FROM {' . $table . '}');
        }

        return $out;
    }

    public function test_only_items_charged_vat_in_a_shop_that_may_charge_it_are_suggested(): void
    {
        $this->shop(true);
        $losartan = $this->item('LOSARTAN 50MG TAB', 400);
        $exempt_already = $this->item('LOSARTAN 100MG TAB', 500, 7);
        $this->item('BIOGESIC 500MG', 650);
        $this->assertSame([$losartan], array_keys($this->store()->all()), 'a category without any rate charges nothing: not suggested');
        $this->assertSame([$losartan], array_keys((new Vat_exempt_store($this->db, ['bir_vat_status' => ''] + $this->config, 1))->all()), 'status not set but charging VAT');
        $this->assertSame([], (new Vat_exempt_store($this->db, ['bir_vat_status' => 'non_vat'] + $this->config, 1))->all(), 'a non-VAT shop: never');
        $this->assertSame([], (new Vat_exempt_store($this->db, [Vat_exempt_store::SWITCH => ''] + $this->config, 1))->all(), 'the switch is off: nothing shows');
        $this->assertFalse(Vat_exempt_store::enabled([]));
        $this->assertNotNull($exempt_already);
    }

    public function test_the_two_prices_to_the_centavo_destination_tax(): void
    {
        $this->shop(true);
        $store = $this->store();
        $check = function (int $price, int $inside, int $lower) use ($store): void {
            $id = $this->item('LOSARTAN 50MG TAB', $price);
            $this->assertSame(['price' => $price, 'inside' => $inside, 'on_top' => 0, 'lower' => $lower], $store->prices($this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $id])), (string) $price);
        };
        $check(11200, 1200, 10000); // P112.00 = P100.00 + P12.00 VAT
        $check(400, 43, 357);       // P4.00: 0.4286 inside -> 0.43, as the receipt rounds it
        $check(1050, 113, 937);     // P10.50: 1.125 -> 1.13 (half up)
        $check(1, 0, 1);            // P0.01: nothing to take off
        $check(0, 0, 0);
    }

    public function test_the_two_prices_with_the_items_own_taxes_inside_or_on_top(): void
    {
        $this->shop(false);
        $id = $this->item('LOSARTAN 50MG TAB', 400, null, [['VAT', 12000]]);
        $row = $this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $id]);
        $this->assertSame(['price' => 400, 'inside' => 43, 'on_top' => 0, 'lower' => 357], $this->store()->prices($row));
        $this->config['tax_included'] = '0';
        $this->assertSame(['price' => 400, 'inside' => 0, 'on_top' => 48, 'lower' => 400], $this->store()->prices($row), 'VAT on top: the price has none inside to take off');
        $this->assertTrue($this->store()->charged($row));
        $this->assertFalse($this->store()->charged($this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $this->item('LOSARTAN 100MG TAB', 500, null, [['VAT', 0]])])), 'a 0% tax charges nothing');
    }

    public function test_nothing_changes_without_the_button(): void
    {
        $this->shop(true);
        $id = $this->item('LOSARTAN 50MG TAB', 400);
        $before = $this->snapshot();
        $store = $this->store();
        $store->all();
        $store->suggestions($this->db->select('SELECT * FROM {items}'));
        $store->prices($this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $id]));
        $store->charged($this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $id]));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_keep_the_price_moves_the_item_to_the_exempt_category_made_once(): void
    {
        $this->shop(true);
        $a = $this->item('LOSARTAN 50MG TAB', 400);
        $b = $this->item('AMLODIPINE 10MG TAB', 400, 1);
        $result = $this->store()->apply([$a], Vat_exempt_store::KEEP);
        $this->assertSame([['item_id' => $a, 'name' => 'LOSARTAN 50MG TAB', 'before' => 400, 'after' => 400]], $result['done']);
        $category = (int) $this->db->value('SELECT tax_category_id FROM {tax_categories} WHERE tax_category = :n', ['n' => Vat_exempt_store::CATEGORY]);
        $this->assertGreaterThan(1, $category);
        $this->assertSame([$category, 400], array_map('intval', array_values($this->db->row('SELECT tax_category_id, unit_price FROM {items} WHERE item_id = :id', ['id' => $a]))));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {tax_rates} WHERE rate_tax_category_id = :c', ['c' => $category]), 'no tax rate');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {notices}'), 'the same price: nothing to announce');
        $this->assertFalse($this->store()->charged($this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $a])), 'no VAT now');
        // the register's own tax engine charges it nothing now (a sale's line has no tax row: the BIR receipt's VAT-Exempt Sales)
        $this->assertSame(['price' => 400, 'inside' => 0, 'on_top' => 0, 'lower' => 400], $this->store()->prices($this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $a])));
        $this->assertSame([], $this->store()->apply([$a], Vat_exempt_store::KEEP)['done'], 'not a suggestion any more');
        $this->store()->apply([$b], Vat_exempt_store::KEEP);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {tax_categories} WHERE tax_category = :n', ['n' => Vat_exempt_store::CATEGORY]), 'the category is made once');
        $kept = $this->db->row('SELECT * FROM {rpos_vat_exempt_items} WHERE item_id = :id', ['id' => $a]);
        $this->assertSame(['exempted', 'D.', 'RMC No. 87-2026', 'keep', 400, 400, '{"tax_category_id":null}', 1], [$kept['state'], substr($kept['entry'], 0, 2), $kept['source'], $kept['price_choice'], $kept['price_before'], $kept['price_after'], $kept['tax_before'], $kept['person_id']]);
        $this->assertSame('{"tax_category_id":1}', $this->db->value('SELECT tax_before FROM {rpos_vat_exempt_items} WHERE item_id = :id', ['id' => $b]));
    }

    public function test_lower_the_price_by_the_vat_inside_and_announce_it(): void
    {
        $this->shop(true);
        $id = $this->item('LOSARTAN 50MG TAB', 1050);
        $this->store()->apply([$id], Vat_exempt_store::LOWER);
        $this->assertSame(937, (int) $this->db->value('SELECT unit_price FROM {items} WHERE item_id = :id', ['id' => $id]));
        $this->assertSame($id . ' | <b>LOSARTAN 50MG TAB</b> | Updated SRP from ₱10.50 to ₱9.37', $this->db->value('SELECT message FROM {notices} WHERE title = :t', ['t' => 'ITEM LOSARTAN 50MG TAB SRP UPDATE']));
        $this->assertSame(['lower', 1050, 937], array_values($this->db->row('SELECT price_choice, price_before, price_after FROM {rpos_vat_exempt_items} WHERE item_id = :id', ['id' => $id])));
    }

    public function test_the_items_own_taxes_are_removed(): void
    {
        $this->shop(false);
        $id = $this->item('METFORMIN 500MG TAB', 300, null, [['VAT', 12000]]);
        $other = $this->item('BIOGESIC 500MG', 650, null, [['VAT', 12000]]);
        $result = $this->store()->apply([$id, $other], Vat_exempt_store::KEEP);
        $this->assertSame([$id], array_column($result['done'], 'item_id'));
        $this->assertSame([$other], $result['skipped'], 'not a suggestion: left as it is');
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {items_taxes} WHERE item_id = :id', ['id' => $id]));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM {items_taxes} WHERE item_id = :id', ['id' => $other]));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM {tax_categories} WHERE tax_category = :n', ['n' => Vat_exempt_store::CATEGORY]), 'no category in this tax system');
        $this->assertSame('{"taxes":[["VAT",12000]]}', $this->db->value('SELECT tax_before FROM {rpos_vat_exempt_items} WHERE item_id = :id', ['id' => $id]));
    }

    public function test_an_exempt_category_with_a_rate_is_refused_and_nothing_changes(): void
    {
        $this->shop(true);
        $id = $this->item('LOSARTAN 50MG TAB', 400);
        $this->db->insert('tax_categories', ['tax_category' => Vat_exempt_store::CATEGORY, 'tax_group_sequence' => 11, 'deleted' => 0]);
        $this->db->insert('tax_rates', ['rate_tax_code_id' => 1, 'rate_tax_category_id' => 2, 'rate_jurisdiction_id' => 1, 'tax_rate' => 120000, 'tax_rounding_code' => 1]);
        $before = $this->snapshot();
        try {
            $this->store()->apply([$id], Vat_exempt_store::LOWER);
            $this->fail('refused');
        } catch (Vat_exempt_refusal $e) {
            $this->assertSame('rpos_vat_exempt_category_has_rate', $e->key);
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_not_this_one_is_kept_and_can_be_undone(): void
    {
        $this->shop(true);
        $id = $this->item('LOSARTAN 50MG TAB', 400);
        $row = $this->db->row('SELECT * FROM {items} WHERE item_id = :id', ['id' => $id]);
        $this->assertTrue($this->store()->dismiss($id));
        $this->assertSame([], $this->store()->all());
        $this->assertNull($this->store()->suggestion($row));
        $this->assertNotNull($this->store()->dismissed_match($row));
        $this->assertSame([], $this->store()->apply([$id], Vat_exempt_store::KEEP)['done'], 'dismissed: the button does nothing');
        $this->assertSame(['dismissed', 1], array_values($this->db->row('SELECT state, person_id FROM {rpos_vat_exempt_items} WHERE item_id = :id', ['id' => $id])));
        $this->assertSame(400, (int) $this->db->value('SELECT unit_price FROM {items} WHERE item_id = :id', ['id' => $id]));
        $this->store()->restore($id);
        $this->assertSame([$id], array_keys($this->store()->all()));
        $this->assertFalse($this->store()->dismiss($this->item('BIOGESIC 500MG', 650)), 'only a listed medicine can be dismissed');
    }

    public function test_linked_shops_refuse_the_change_as_any_item_write(): void
    {
        if (!class_exists('Trongate')) {
            require_once __DIR__ . '/../engine/Trongate.php';
        }
        require_once __DIR__ . '/../modules/guard/Guard.php';
        foreach (['vat_exempt_save', 'vat_exempt_bulk_save'] as $method) {
            $this->assertSame('rpos_radiance_linked_products', Guard::linked_refusal(['RADIANCE_LINKED' => 'true'], 'items', $method), $method);
        }
        $this->assertNull(Guard::linked_refusal(['RADIANCE_LINKED' => 'true'], 'items', 'vat_exempt'), 'the question only reads');
    }

    public function test_the_choice_must_be_keep_or_lower(): void
    {
        $this->shop(true);
        $this->expectException(InvalidArgumentException::class);
        $this->store()->apply([$this->item('LOSARTAN 50MG TAB', 400)], 'half');
    }

    // ------------------------------------------------------------------ the setup check and the Items filter

    public function test_the_setup_check_warns_with_a_link_to_the_filter(): void
    {
        \Radiance\Lang::use('en-US');
        \Radiance\Lang::load('rpos_setup');
        \Radiance\Lang::load('rpos_vat_exempt');
        $problems = Checks::shop(['rpos_cash_open_required' => '1'], [], [], 37);
        $this->assertSame([['id' => 'vat_exempt_items', 'level' => 'warn', 'fields' => ['items'], 'message' => '37 items look VAT-exempt by law (medicines on the FDA\'s list, NIRC Sec. 109) but are charged 12% VAT: check each in Items and make it VAT-exempt if it is on the list.', 'href' => 'items?filters%5B%5D=vat_exempt']], $problems);
        $this->assertSame([], Checks::shop(['rpos_cash_open_required' => '1'], [], [], 0));
        // drawn with its link to Items' filter (the setup check's step pages and Settings use Form::checks)
        require_once __DIR__ . '/../modules/config/lib/Sections.php';
        require_once __DIR__ . '/../modules/config/lib/Form.php';
        if (!defined('BASE_URL')) {
            define('BASE_URL', 'http://127.0.0.1/test/');
        }
        \Radiance\Lang::load('module');
        $html = \RposConfig\Form::checks('setup', $problems, false, [], false);
        $this->assertStringContainsString('href="' . BASE_URL . 'items?filters%5B%5D=vat_exempt" class="rpos-check-go"', $html);
        $this->assertStringContainsString('data-rpos-check="vat_exempt_items"', $html);
    }

    public function test_the_items_filter_lists_only_the_ids_given(): void
    {
        $f = Items_list::filters(['filters' => ['vat_exempt', 'low_inventory']], [1], 1, '2026-10-25');
        $this->assertTrue($f['vat_exempt']);
        $this->assertTrue($f['flags']['low_inventory']);
        $this->assertArrayNotHasKey('vat_exempt', $f['flags'], 'OSPOS\'s own filters stay as they are');
        $this->assertContains('items.item_id IN (3, 9)', Items_list::spec($f, [], '%m/%d/%Y', [3, 9])['where']);
        $this->assertContains('0 = 1', Items_list::spec($f, [], '%m/%d/%Y', [])['where'], 'no suggestion: no row');
        $this->assertNotContains('0 = 1', Items_list::spec(Items_list::filters([], [1], 1, '2026-10-25'), [], '%m/%d/%Y', [])['where']);
    }
}
