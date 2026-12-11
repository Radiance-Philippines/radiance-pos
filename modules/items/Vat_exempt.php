<?php
/**
 * Which items look VAT-exempt by law (#101; owner, 2026-10-25: "add a notice to the item when opened or a chip when
 * this item should be vat exempted. to inform the users to turn off VAT here. everything is suggestive, but include a
 * CTA."). Medicines for diabetes, high cholesterol, hypertension, cancer, mental illness, tuberculosis and kidney
 * disease on the FDA's list are exempt from VAT (NIRC Sec. 109(1)(AA) as amended; RR 4-2021 Sec. 4.109-1(B)(aa)); BIR
 * republishes the list (data/vat_exempt_drugs.php: RMC No. 87-2026). Plain PHP (no connection), unit-tested.
 *
 * An item matches (match()) when its name, else its description, names a listed generic as whole words, case and
 * spacing aside ("LOSARTAN POTASSIUM 50MG TAB", "Losartan 50mg"):
 * - the generic's key leaves out what item names leave out: a part in brackets ("Afatinib (As Dimaleate)"), "as ..."
 *   and the salt, ester or water named after it ("Losartan Potassium" -> losartan; key()); a salt named first is the
 *   medicine itself and stays ("Sodium Bicarbonate", "Calcium Carbonate");
 * - a combination is matched only as a listed combination with exactly those medicines: "LOSARTAN+AMLODIPINE" matches
 *   "Amlodipine (as besilate) + Losartan potassium", never the plain Losartan or Amlodipine entries; a name that joins
 *   a listed medicine with something else ("+", "&", "and", "with", "w/", or a letter / letter) matches nothing;
 * - when the name says a strength (50MG, 5/10MG, 500MCG, 100 IU/ML, 1G), only entries with that strength count, and
 *   none means no match (the list names the strengths that are exempt); a name without one matches the generic, and
 *   the notice shows the strengths on the list;
 * - devices named after a medicine (INSULIN SYRINGE, ... PEN NEEDLE, ... TEST STRIPS) never match.
 * Brands are not on the FDA's list (RMC 87-2026 Annex A gives generic names only), so a brand-only name matches through
 * its description or not at all. Nothing is ever changed from here: the result is a suggestion; the shop decides.
 *
 * Which list (list()): a newer BIR list reaches every shop through the admin (owner, 2026-11-08: "single database",
 * "1 + auto sync from BIR"): admin.radianceph.com writes it at every publish to the account's
 * run/vat-exempt/current.json (format 1: radianceph docs/vat-exempt-api.md; the apps get the same JSON from
 * /api/vat-exempt/current). It is used when its version is above the built-in list's (data/vat_exempt_drugs.php,
 * version 1) and it passes the same checks the apps' core makes (checked()); a missing, unreadable or failing file
 * leaves the built-in list. Newer wins by the version alone.
 *
 * Made once, kept for OPcache (#330: the index cost 13 ms and the admin's file 6.5 ms on every Items list, search and
 * form): a kept list or index is a PHP file of var_export() only (never anything from the data as code), read with
 * include, so OPcache serves it from memory.
 * - The built-in list's index (BUILT_INDEX) is written at release (tools/vat-exempt-index.php, deploy.yml).
 * - The admin's list, checked, with its index (cached()): under the radiance-pos home's run/cache/vat-exempt, named by
 *   the SHA-256 of current.json and this code (a release or an edit makes its own), written whole (a temp file, then
 *   renamed).
 * Without them (a checkout, a folder that can't be written) it is made in the request, as before.
 */
final class Vat_exempt
{
    /** The built-in list (Vat_exempt::list()), its version in the admin's numbering */
    public const DATA = __DIR__ . '/data/vat_exempt_drugs.php';
    public const DATA_VERSION = 1;

    /** The admin's list, under the radiance-pos home (the account's ~/radiance-pos; dev/ locally) */
    public const ADMIN_FILE = '/run/vat-exempt/current.json';

    /** The built-in list's index, written at release (tools/vat-exempt-index.php; not in git) */
    public const BUILT_INDEX = __DIR__ . '/data/vat_exempt_index.php';

    /** Where the admin's list is kept checked and indexed (cached()), under the radiance-pos home */
    public const CACHE_DIR = '/run/cache/vat-exempt';

    /** What a kept list or index holds: a change to checked() or index() makes it 2, so one kept before is never read */
    public const INDEX_FORMAT = 1;

    /** Salts, esters and water named after the medicine, which item names leave out (key()) */
    public const SALTS = [
        'hydrochloride', 'hcl', 'dihydrochloride', 'hydrobromide', 'hydrate', 'monohydrate', 'dihydrate', 'trihydrate',
        'hemihydrate', 'sesquihydrate', 'pentahydrate', 'anhydrous', 'potassium', 'sodium', 'calcium', 'magnesium',
        'disodium', 'dipotassium', 'besilate', 'besylate', 'maleate', 'dimaleate', 'mesylate', 'mesilate', 'dimesylate',
        'acetate', 'citrate', 'fumarate', 'hemifumarate', 'succinate', 'tartrate', 'bitartrate', 'phosphate',
        'diphosphate', 'sulfate', 'sulphate', 'bisulfate', 'tosylate', 'tosilate', 'malate', 'lactate', 'gluconate',
        'carbonate', 'nitrate', 'oxalate', 'pamoate', 'embonate', 'decanoate', 'dipropionate', 'propionate', 'valerate',
        'hyclate', 'camsylate', 'edisylate', 'xinafoate', 'medoxomil', 'cilexetil', 'axetil', 'mofetil', 'erbumine',
        'arginine', 'lysine', 'trometamol', 'tromethamine', 'meglumine', 'bromide', 'chloride', 'iodide', 'stearate',
        'palmitate', 'enanthate', 'hexanoate', 'ethylsuccinate', 'monosodium', 'hemitartrate', 'mandelate', 'saccharate',
        'methylsulfate', 'methylsulphate', 'base',
    ];

    /** A salt word that is the medicine itself when it comes first ("Sodium Bicarbonate", "Calcium Carbonate") */
    public const LEADING = ['sodium', 'potassium', 'calcium', 'magnesium', 'ferrous', 'ferric', 'iron', 'zinc', 'aluminium', 'aluminum', 'ammonium'];

    /** Words of a device, never a medicine (INSULIN SYRINGE, ... PEN NEEDLE, ... TEST STRIPS) */
    public const NOT_MEDICINE = ['syringe', 'syringes', 'needle', 'needles', 'lancet', 'lancets', 'strip', 'strips', 'glucometer', 'meter', 'monitor', 'cotton', 'pad', 'pads'];

    /** @var array<string, mixed>|null the list as loaded (list()) */
    private static ?array $list = null;

    /** @var array<string, array<string, mixed>> index() per list, by the list's source */
    private static array $indexes = [];

    /** @var array<string, mixed>|null the FDA list's index, made once per request */
    private static ?array $default = null;

    /**
     * The list: the admin's when it is newer and sound, else the built-in one (the class comment): version, source
     * (where it came from), spellings and abbreviations (printed => usual), groups (section letter => [disease key,
     * count on the RMC, header, page]), entries ([section, no, generic, strength, form, page])
     * @return array{version: int, source: array<string, string>, groups: array<string, array{0: string, 1: int}>, entries: list<array{0: string, 1: int, 2: string, 3: string, 4: string}>}
     */
    public static function list(): array
    {
        if (self::$list === null) {
            $home = defined('RPOS_TENANT_DIR') ? \Radiance\ShopMode::home(RPOS_TENANT_DIR) : null;
            [self::$list, self::$default] = self::loaded($home === null ? null : $home . self::ADMIN_FILE, $home === null ? null : $home . self::CACHE_DIR);
        }

        return self::$list;
    }

    /** The list from the admin's file $admin_file when it is newer than the built-in one and passes checked(), else the built-in one */
    public static function load(?string $admin_file): array
    {
        return self::loaded($admin_file, null)[0];
    }

    /**
     * load()'s list and its index (null: match() makes it when it needs it): the admin's list kept checked and indexed in
     * $cache_dir (cached(); null keeps nothing), the built-in one's index from the release (BUILT_INDEX)
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}
     */
    public static function loaded(?string $admin_file, ?string $cache_dir): array
    {
        $built_in = require self::DATA;
        $built_in['version'] ??= self::DATA_VERSION;
        $admin = $admin_file !== null ? self::admin($admin_file, $cache_dir) : null;
        if ($admin !== null && $admin[0]['version'] > (int) $built_in['version']) {
            return $admin;
        }

        return [$built_in, self::built_index()];
    }

    /**
     * The admin's list and its index when the file is there and passes checked(), else null (a failing one is logged,
     * every time, as before #330): from $cache_dir when it was kept for this very file (its SHA-256) and this code,
     * else checked, indexed and kept there (a temp file renamed into place; one that can't be written leaves it made in
     * this request, as before)
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}|null
     */
    private static function admin(string $file, ?string $cache_dir): ?array
    {
        if (!is_file($file) || (int) @filesize($file) > 8388608) {
            return null;
        }
        $raw = (string) @file_get_contents($file);
        $sha = hash('sha256', $raw);
        $kept = $cache_dir !== null ? self::cached($cache_dir, $sha) : null;
        if ($kept !== null) {
            return $kept;
        }
        $json = json_decode($raw, true);
        $list = is_array($json) ? self::checked($json) : null;
        if ($list === null) {
            error_log('radiance-pos: the admin\'s VAT-exempt list ' . $file . ' failed its checks; the built-in list stays');

            return null;
        }
        if ($cache_dir === null) {
            return [$list, null];
        }
        $index = self::index($list);
        if (self::export($cache_dir . '/' . self::cache_name($sha), ['format' => self::INDEX_FORMAT, 'sha256' => $sha, 'list' => $list, 'index' => $index])) {
            // a kept list nobody wrote for a week (an older list, a release gone): its own code would write it again
            foreach (glob($cache_dir . '/admin-*.php') ?: [] as $old) {
                if ($old !== $cache_dir . '/' . self::cache_name($sha) && (int) @filemtime($old) < time() - 7 * 86400) {
                    @unlink($old);
                }
            }
        }

        return [$list, $index];
    }

    /**
     * The admin's list kept in $dir for the file whose SHA-256 is $sha, by this code, with its index; null when there is
     * none (or it is not whole)
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
     */
    public static function cached(string $dir, string $sha): ?array
    {
        $kept = self::read($dir . '/' . self::cache_name($sha));
        if (!is_array($kept) || ($kept['format'] ?? null) !== self::INDEX_FORMAT || ($kept['sha256'] ?? null) !== $sha
            || !is_array($kept['list'] ?? null) || !is_array($kept['index'] ?? null)) {
            return null;
        }

        return [$kept['list'], $kept['index']];
    }

    /**
     * The kept file's name for the admin's file $sha: its SHA-256, then this code (INDEX_FORMAT, and this file's time and
     * size: each release, and each local edit, keeps its own, so code that reads the list differently never reads one
     * kept by another)
     */
    public static function cache_name(string $sha): string
    {
        return 'admin-' . preg_replace('/[^0-9a-f]/', '', strtolower($sha)) . '-' . self::INDEX_FORMAT . '-' . dechex((int) @filemtime(__FILE__)) . '-' . dechex((int) @filesize(__FILE__)) . '.php';
    }

    /**
     * The built-in list's index as tools/vat-exempt-index.php wrote it at release (BUILT_INDEX), null when there is none
     * or it was made from another data file or code (by their sizes: a checkout where it was written before an edit)
     * @return array<string, mixed>|null
     */
    private static function built_index(): ?array
    {
        $built = self::read(self::BUILT_INDEX);
        if (!is_array($built) || ($built['format'] ?? null) !== self::INDEX_FORMAT || ($built['data_bytes'] ?? null) !== (int) @filesize(self::DATA)
            || ($built['code_bytes'] ?? null) !== (int) @filesize(__FILE__) || !is_array($built['index'] ?? null)) {
            return null;
        }

        return $built['index'];
    }

    /** A kept file's value (OPcache serves it), null when there is none or it is not whole (cut short, not PHP) */
    private static function read(string $file): mixed
    {
        if (!is_file($file)) {
            return null;
        }
        try {
            return @include $file;
        } catch (\Throwable $e) {
            return null; // a ParseError: written again (export() renames a whole one over it)
        }
    }

    /**
     * What BUILT_INDEX holds (tools/vat-exempt-index.php): the built-in list's index, with what it was made from
     * @return array<string, mixed>
     */
    public static function built(): array
    {
        $built_in = require self::DATA;

        return ['format' => self::INDEX_FORMAT, 'data_bytes' => (int) filesize(self::DATA), 'code_bytes' => (int) filesize(__FILE__),
            'data_sha256' => (string) hash_file('sha256', self::DATA), 'index' => self::index($built_in)];
    }

    /**
     * $data written to $file as PHP OPcache keeps: "<?php return <var_export($data)>;" (values only: nothing in the data
     * is ever code), whole or not at all (a temp file beside it, renamed into place). false when it can't be written.
     */
    public static function export(string $file, array $data): bool
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }
        $php = "<?php\n// radiance-pos modules/items/Vat_exempt.php (#330): made by the code from the VAT-exempt list; never edited\nreturn "
            . var_export($data, true) . ";\n";
        $tmp = $dir . '/.' . basename($file) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $php) !== strlen($php) || !@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /**
     * The admin's JSON (format 1, radianceph docs/vat-exempt-api.md) as list() gives it, or null when it fails a check,
     * the apps' core's own: format 1; count = the entries; rows_sha256 = the SHA-256 of one line per row, "section TAB
     * no TAB generic TAB strength TAB form TAB page LF" (a missing page empty); each group's rows numbered 1..N in order
     * with N its count; every row's section a group's
     */
    public static function checked(array $json): ?array
    {
        if (($json['format'] ?? null) !== 1 || !is_int($json['version'] ?? null) || $json['version'] < 1 || !is_array($json['groups'] ?? null) || !is_array($json['entries'] ?? null)) {
            return null;
        }
        $groups = [];
        foreach ($json['groups'] as $g) {
            if (!is_array($g) || !is_string($g['section'] ?? null) || $g['section'] === '' || !is_string($g['disease'] ?? null) || !is_int($g['count'] ?? null) || isset($groups[$g['section']])) {
                return null;
            }
            $groups[$g['section']] = [$g['disease'], $g['count'], is_string($g['header'] ?? null) ? $g['header'] : '', is_int($g['page'] ?? null) ? $g['page'] : 0];
        }
        $lines = '';
        $numbered = [];
        $entries = [];
        foreach ($json['entries'] as $e) {
            if (!is_array($e) || !array_is_list($e) || count($e) !== 6 || !is_string($e[0]) || !isset($groups[$e[0]]) || !is_int($e[1]) || !is_string($e[2]) || !is_string($e[3]) || !is_string($e[4])
                || !(is_int($e[5]) || $e[5] === null)) {
                return null;
            }
            $numbered[$e[0]] = ($numbered[$e[0]] ?? 0) + 1;
            if ($e[1] !== $numbered[$e[0]]) {
                return null; // a gap, a repeat or a row out of order
            }
            $lines .= $e[0] . "\t" . $e[1] . "\t" . $e[2] . "\t" . $e[3] . "\t" . $e[4] . "\t" . ($e[5] ?? '') . "\n";
            $entries[] = [$e[0], $e[1], $e[2], $e[3], $e[4], (int) ($e[5] ?? 0)];
        }
        foreach ($groups as $section => $g) {
            if (($numbered[$section] ?? 0) !== $g[1]) {
                return null; // a group's rows don't reach its own count
            }
        }
        if (($json['count'] ?? null) !== count($entries) || !is_string($json['rows_sha256'] ?? null) || !hash_equals(strtolower($json['rows_sha256']), hash('sha256', $lines))) {
            return null;
        }
        $pairs = static function (mixed $list): ?array {
            $out = [];
            foreach (is_array($list) ? $list : [] as $p) {
                if (!is_array($p) || count($p) !== 2 || !is_string($p[0] ?? null) || !is_string($p[1] ?? null)) {
                    return null;
                }
                $out[$p[0]] = $p[1];
            }

            return $out;
        };
        $spellings = $pairs($json['spellings'] ?? []);
        $abbreviations = $pairs($json['abbreviations'] ?? []);
        if ($spellings === null || $abbreviations === null) {
            return null;
        }
        $source = [];
        foreach (is_array($json['source'] ?? null) ? $json['source'] : [] as $key => $value) {
            if (is_string($key) && is_scalar($value)) {
                $source[$key] = (string) $value;
            }
        }

        return ['version' => $json['version'], 'source' => $source, 'spellings' => $spellings, 'abbreviations' => $abbreviations, 'groups' => $groups, 'entries' => $entries];
    }

    /**
     * The best match for an item, null for none:
     *   level 'strength' (the strength in the name is listed) or 'generic' (the name says no strength), the key(s)
     *   found, the matching entries ([section, no, generic, strength, form], the list's order), the disease groups,
     *   via 'name' or 'description'
     * @param array<string, mixed>|null $list another list (tests); null = the FDA's (list())
     * @return array{level: string, keys: list<string>, entries: list<array{0: string, 1: int, 2: string, 3: string, 4: string}>, groups: list<string>, via: string}|null
     */
    public static function match(string $name, string $description = '', ?array $list = null): ?array
    {
        if ($list === null) {
            $list = self::list(); // its index too, when one was kept (loaded())
            $index = self::$default ??= self::index($list);
        } else {
            $index = self::index($list);
        }
        foreach (['name' => $name, 'description' => $description] as $via => $text) {
            $text = self::plain($text);
            if ($text === '') {
                continue;
            }
            if ($index['abbreviations'] !== []) {
                $text = (string) preg_replace(array_keys($index['abbreviations']), array_values($index['abbreviations']), $text);
            }
            $found = self::found($text, $index);
            if ($found === null) {
                continue;
            }
            if ($found === []) {
                return null; // a device, or a combination with something not on the list: nothing, not even the description
            }
            $entries = $index['by_set'][implode('+', $found)] ?? [];
            if ($entries === []) {
                return null; // e.g. Ezetimibe alone, which is listed only together with Simvastatin
            }
            $strengths = self::strengths($text);
            if ($via === 'description' && $strengths === []) {
                $strengths = self::strengths(self::plain($name));
            }
            // the form: one the name says (TAB, CAP, INJ, AMP, SYRUP ...); a name that says none but a plain weight
            // ("FUROSEMIDE 20MG") is a tablet or capsule when the list has the medicine as one (else its 20 mg/2 mL
            // injection would match)
            $form = self::form($via === 'description' ? self::plain($name) . ' ' . $text : $text);
            if ($form === null && $strengths !== [] && preg_grep('/^iu:/', $strengths) === [] && !preg_match('/\d\s*(mg|mcg|g)?\s*\/\s*\d*\s*ml/', $text)) {
                $solid = array_values(array_filter($entries, static fn (array $e): bool => self::form($e[4]) === 'solid'));
                $entries = $solid !== [] ? $solid : $entries;
            } elseif ($form !== null) {
                $entries = array_values(array_filter($entries, static fn (array $e): bool => in_array(self::form($e[4]), [$form, null], true)));
                if ($entries === []) {
                    return null; // listed, but not in this form
                }
            }
            $level = 'generic';
            if ($strengths !== []) {
                $entries = array_values(array_filter($entries, static fn (array $e): bool => array_diff($strengths, self::strengths(self::plain($e[3]))) === []));
                if ($entries === []) {
                    return null; // the list has this medicine, not in this strength
                }
                $level = 'strength';
            }
            $groups = [];
            foreach ($entries as $entry) {
                $groups[$entry[0]] = true;
            }

            return ['level' => $level, 'keys' => $found, 'entries' => $entries, 'groups' => array_keys($groups), 'via' => $via];
        }

        return null;
    }

    /**
     * The words a generic is matched by: lower case, the part in brackets and "as ..." left out, then the salts named
     * after it ("Losartan Potassium" -> "losartan"), unless what is left is a salt named first ("Calcium Carbonate")
     * @return list<string> one key per medicine of a combination ("Rifampicin + Isoniazid" -> rifampicin, isoniazid)
     */
    public static function keys(string $generic): array
    {
        $keys = [];
        // "+" joins the medicines of a combination; so do "/" between names ("Fenofibrate / Pravastatin Sodium") and
        // "and" ("Insulin Degludec and Insulin Aspart")
        foreach (preg_split('/\s*\+\s*|(?<=[A-Za-z)])\s*\/\s*(?=[A-Za-z(])|\s+and\s+/i', $generic) ?: [] as $part) {
            $key = self::key($part);
            // a key needs a name: "18" of "(Types 16 + 18)" would match any 18 in a name
            if (preg_match_all('/[a-z]/', $key) >= 4) {
                $keys[] = $key;
            }
        }
        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    /** One medicine's key (keys()) */
    public static function key(string $part): string
    {
        $part = (string) preg_replace('/\([^)]*\)?|\[[^]]*\]?/', ' ', $part); // "(As Dimaleate)", "(rDNA)", an unclosed "("
        $part = (string) preg_replace('/\s(as|equivalent to|eq\.?)\s.*$/i', ' ', ' ' . $part . ' ');
        $words = preg_split('/\s+/', trim(self::plain($part))) ?: [];
        $words = array_values(array_filter($words, static fn (string $w): bool => $w !== ''));
        while (count($words) > 1 && in_array($words[count($words) - 1], self::SALTS, true)) {
            $rest = array_slice($words, 0, -1);
            if (count($rest) === 1 && in_array($rest[0], self::LEADING, true)) {
                break; // "Calcium Carbonate", "Potassium Citrate": the salt is the medicine
            }
            $words = $rest;
        }

        return implode(' ', $words);
    }

    /**
     * The strengths a text names, as "unit:value" (mg, iu, %; mcg and g in mg; volumes left out), e.g. "5/10MG" ->
     * mg:5, mg:10; "500MG/5ML" -> mg:500; "100 IU/ML" -> iu:100; "1G" -> mg:1000
     * @return list<string>
     */
    public static function strengths(string $text): array
    {
        $text = strtolower(str_replace(['µ', 'μ'], 'u', $text));
        $out = [];
        // a unit ends where a word does, or runs into a dosage form ("80MGTAB")
        $unit = '(?:mcg|ug|mg|gm|g|iu|i\.u\.|units?|u|ml|%)(?=$|[^a-z]|tab|cap|sach|vial|amp|bot|syr|inj|pen|cart|drop|sol|susp)';
        $number = '\d+(?:[.,]\d+)*';
        // numbers joined by "/" share the unit after the last one ("5/10mg"); each number may also have its own
        if (!preg_match_all('/(?<![a-z0-9.,])((?:' . $number . '\s*(?:' . $unit . ')?\s*\/\s*)*' . $number . ')\s*(' . $unit . ')/', $text, $groups, PREG_SET_ORDER)) {
            return [];
        }
        foreach ($groups as $group) {
            $last_unit = $group[2];
            preg_match_all('/(' . $number . ')\s*(' . $unit . ')?/', $group[1], $parts, PREG_SET_ORDER);
            foreach ($parts as $part) {
                $value = self::normal($part[1], ($part[2] ?? '') !== '' ? $part[2] : $last_unit);
                if ($value !== null) {
                    $out[$value] = true;
                }
            }
        }

        return array_keys($out);
    }

    /**
     * The list made searchable: every key (as a whole-word pattern, the longest first), and the entries by the set of
     * keys they name
     * @return array{pattern: string, by_set: array<string, list<array>>, keys: array<string, true>, abbreviations: array<string, string>}
     */
    public static function index(array $list): array
    {
        $id = (string) ($list['source']['rmc'] ?? '') . '|' . count($list['entries'] ?? []) . '|' . hash('xxh128', serialize([$list['entries'] ?? [], $list['spellings'] ?? [], $list['abbreviations'] ?? []]));
        if (isset(self::$indexes[$id])) {
            return self::$indexes[$id];
        }
        $by_set = [];
        $keys = [];
        $spellings = [];
        foreach ($list['spellings'] ?? [] as $printed => $usual) {
            $spellings['/\b' . preg_quote((string) $printed, '/') . '\b/i'] = (string) $usual;
        }
        foreach ($list['entries'] as $entry) {
            $generic = $spellings === [] ? (string) $entry[2] : (string) preg_replace(array_keys($spellings), array_values($spellings), (string) $entry[2]);
            $set = self::keys($generic);
            if ($set === []) {
                continue;
            }
            $by_set[implode('+', $set)][] = $entry;
            foreach ($set as $key) {
                $keys[$key] = true;
            }
        }
        // abbreviations the shops write for a listed medicine (the list's own 'abbreviations': "HCTZ")
        $abbreviations = [];
        foreach ($list['abbreviations'] ?? [] as $short => $long) {
            $abbreviations['/(?<![a-z0-9])' . preg_quote(strtolower((string) $short), '/') . '(?![a-z0-9])/'] = self::plain((string) $long);
        }
        $sorted = array_keys($keys);
        usort($sorted, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));
        $alternatives = array_map(static fn (string $k): string => implode('[\s\-]+', array_map(static fn (string $w): string => preg_quote($w, '/'), explode(' ', $k))), $sorted);
        $pattern = $alternatives === [] ? '/(?!)/' : '/(?<![a-z0-9])(' . implode('|', $alternatives) . ')(?![a-z0-9])/';

        return self::$indexes[$id] = ['pattern' => $pattern, 'by_set' => $by_set, 'keys' => $keys, 'abbreviations' => $abbreviations];
    }

    /**
     * The keys a (plain) text names, sorted; [] when it must match nothing (a device, or a combination with something
     * not on the list); null when it names no listed medicine
     * @return list<string>|null
     */
    private static function found(string $text, array $index): ?array
    {
        if (!preg_match_all($index['pattern'], $text, $m)) {
            return null;
        }
        $found = [];
        foreach ($m[1] as $hit) {
            $found[(string) preg_replace('/[\s\-]+/', ' ', $hit)] = true;
        }
        $found = array_keys($found);
        sort($found);
        foreach (self::NOT_MEDICINE as $word) {
            if (preg_match('/(?<![a-z0-9])' . $word . '(?![a-z0-9])/', $text)) {
                return [];
            }
        }
        if (count($found) === 1 && self::joins($text)) {
            return [];
        }

        return $found;
    }

    /**
     * The kind of a dosage form, from an entry's form or an item's name: 'parenteral' (injection, infusion, vial,
     * ampoule, pen), 'liquid' (syrup, suspension, drops, oral solution), 'solid' (tablet, capsule, caplet, sachet),
     * null when it says none
     */
    public static function form(string $text): ?string
    {
        $text = strtolower($text);
        $glued = '(?:(?<![a-z])|(?<=\dmg)|(?<=\dmcg)|(?<=\dg))';
        if (preg_match('/' . $glued . '(inj|injection|injectable|amp|ampul|ampule|ampoule|vial|infusion|i\.?v\.?|i\.?m\.?|s\.?c\.?|pre-?filled|pen|penfill|cartridge|intravenous|intramuscular|subcutaneous|intravesical|intradermal)(?![a-z])/', $text)) {
            return 'parenteral';
        }
        if (preg_match('/' . $glued . '(syr|syrup|susp|suspension|elixir|drops?|oral solution|solution|sol|liquid)(?![a-z])/', $text)) {
            return 'liquid';
        }
        if (preg_match('/' . $glued . '(tab|tabs|tablets?|caplets?|cap|caps|capsules?|softgels?|sachets?|granules|lozenges?)(?![a-z])/', $text)) {
            return 'solid';
        }

        return null;
    }

    /** Whether a name joins medicines: "+", "&", "and", "with", "w/", or a letter / letter ("LOSARTAN/HCTZ") */
    public static function joins(string $text): bool
    {
        // a strength's own "/" is not a join: "100IU/ML", "50MG/TAB"
        $text = (string) preg_replace('/\d[\d.,]*\s*[a-z%]*\s*\/\s*[a-z]+/', ' ', $text);

        return preg_match('/\+|&|(?<![a-z0-9])(and|with|w\/)(?![a-z0-9])|[a-z]\s*\/\s*[a-z]/', $text) === 1;
    }

    /** Lower case, one space between words; letters, digits and + & / . % kept */
    public static function plain(string $text): string
    {
        $text = strtolower(str_replace(['µ', 'μ'], 'u', $text));
        $text = (string) preg_replace('/(?<=\d),(?=\d{3}(?!\d))/', '', $text); // "1,250 mg" is 1250 mg
        $text = (string) preg_replace('/[^a-z0-9+&\/.%]+/', ' ', $text);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /** "unit:value" of one strength, the mass in mg; null for a volume */
    private static function normal(string $number, string $unit): ?string
    {
        // "1,000" is a thousand; "2,5" (rare) two and a half
        $number = preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $number) ? str_replace(',', '', $number) : str_replace(',', '.', $number);
        $value = (float) $number;
        $unit = rtrim($unit, 's');
        [$unit, $value] = match ($unit) {
            'mcg', 'ug' => ['mg', $value / 1000],
            'g', 'gm' => ['mg', $value * 1000],
            'iu', 'i.u.', 'unit', 'u' => ['iu', $value],
            'ml' => [null, $value],
            default => [$unit, $value],
        };
        if ($unit === null) {
            return null;
        }

        return $unit . ':' . rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }
}
