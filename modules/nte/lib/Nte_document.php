<?php
/**
 * A Notice to Explain (#132; owner, 2026-10-27: "add a NTE generator."; dialog: made by Radiance support and the shop's
 * owner/admin, print/PDF and Word, the language chosen per NTE, preventive suspension optional with its rules).
 *
 * The first of the two notices Philippine due process asks for before any disciplinary action: the specific acts and
 * the facts in detail (here each one a record of the shop: its date, number and amount), the company rule or Labor
 * Code ground the employer names, at least five (5) days from receipt to answer in writing, and the chance to be heard
 * (a hearing or conference, with a representative). It asks the person to explain; it never finds them guilty.
 * Preventive suspension, when added: at most 30 days, only when the person's presence is a serious and imminent threat
 * to the shop's property or people.
 *
 * The wording is the document's own, in Tagalog or English whatever the screen's language; facts() writes one sentence
 * per record from the Investigation checks (modules/investigation/lib/Investigation_checks.php): rows() says which of a
 * check's records are the person's (#198: the receivings no supplier's paper shows, for supplier_papers).
 */
final class Nte_document
{
    public const LANGS = ['tl', 'en'];
    public const MIN_DAYS = 5;
    public const MAX_SUSPENSION_DAYS = 30;
    /** the checks a fact can come from, in the order the NTE lists them */
    public const CHECKS = ['below_cost', 'late_receivings', 'dr_lines', 'supplier_papers', 'unpapered_receivings', 'voids', 'returns', 'split_receivings', 'stock_adjustments', 'cash_shifts', 'price_changes', 'temporary_items', 'suspended', 'scpwd_ids', 'off_hours', 'sensitive'];

    public const TEXT = [
        'tl' => [
            'title' => 'NOTICE TO EXPLAIN (ABISO NA MAGPALIWANAG)',
            'date' => 'Petsa', 'to' => 'Para kay', 'from' => 'Mula kay', 're' => 'Tungkol sa',
            'intro' => 'Sa pagsusuri ng mga record ng %1 sa Radiance POS, napag-alaman ang mga sumusunod na may kinalaman sa iyo:',
            'ground' => 'Kung mapapatunayan, ang mga ito ay maaaring paglabag sa: %1',
            'directive' => 'Dahil dito, inaatasan kang magsumite ng nakasulat na paliwanag kung bakit hindi ka dapat patawan ng kaukulang disciplinary action, sa loob ng %1 (%2) araw mula sa pagkatanggap mo ng abisong ito.',
            'hearing' => 'May karapatan kang marinig. Maaari kang humiling ng pagdinig o pulong upang ipaliwanag ang iyong panig at iharap ang iyong ebidensya, at maaari kang magsama ng kinatawan o tagapayo.',
            'hearing_set' => 'Itinakda ang pagdinig o pulong sa %1 sa %2.',
            'suspension' => 'Habang isinasagawa ang imbestigasyon, ikaw ay inilalagay sa preventive suspension mula %1 hanggang %2 (%3 araw), dahil ang iyong pananatili sa trabaho sa panahong ito ay nagdudulot ng seryoso at agarang panganib sa ari-arian ng %4 o sa iyong mga kasamahan.',
            'no_reply' => 'Kung hindi ka magsumite ng paliwanag sa takdang panahon, ituturing na tinanggihan mo ang pagkakataong marinig, at magpapasya ang pamunuan batay sa mga ebidensyang hawak nito.',
            'not_verdict' => 'Ang abisong ito ay hindi pa pasya o paghatol. Layunin nitong ipaalam sa iyo ang mga natuklasan at bigyan ka ng pagkakataong magpaliwanag.',
            'received' => 'Tinanggap ni:', 'signature' => 'Lagda', 'name' => 'Pangalan', 'received_at' => 'Petsa at oras ng pagkatanggap',
            'numbers' => [5 => 'lima', 6 => 'anim', 7 => 'pito', 8 => 'walo', 9 => 'siyam', 10 => 'sampu', 14 => 'labing-apat', 15 => 'labinlima'],
            // the facts, one sentence per record
            'below_cost' => 'Noong %1, sa benta %2, naibenta mo ang %3 (%4) sa %5 bawat isa, mas mababa sa cost nitong %6; lugi na %7.',
            'late_receivings' => 'Noong %1, sa %2, ni-receive mo ang %3 (%4) %5 araw matapos itong maubos sa stock; %6 na ang nabenta bago ito na-receive (%7 sa cost).',
            'voids' => 'Noong %1, na-void ang benta %2 na ni-ring mo, na nagkakahalaga ng %3%4.',
            'voids_late' => ', %1 minuto pagkatapos ng benta',
            'voids_self' => ', at ikaw rin ang nag-void',
            'voids_rerung' => '; ni-ring mo ulit nang mas mura sa benta %1',
            'voids_no_record' => ' (walang tala kung sino ang nagkansela o kailan)',
            'returns' => 'Noong %1, sa benta %2, nag-return ka ng %3 na nagkakahalaga ng %4, ibinalik sa %5%6.',
            'returns_unsold' => ', gayong walang benta ng item na ito sa shop sa 30 araw bago nito',
            'split_receivings' => 'Noong %1, gumawa ka ng %2 magkakahiwalay na receiving na tig-iisang item (%3: %4) mula sa iisang supplier, na may kabuuang cost na %5%6.',
            'split_one' => ', sa isang upuan (mula una hanggang huli: %1 min)',
            'split_hours' => ', kalat sa %1 oras ng araw na iyon',
            'split_days' => '; ganito ka nag-receive mula sa supplier na iyon nang %1 magkakasunod na araw',
            'dr_lines' => 'Nakalista sa DR %1 ng %2, na may petsang %3, ang %4 (%5) para sa branch; %6 nito ang na-stock-in mo sa %7, %8%9.',
            'dr_days' => '%1 araw matapos ang petsa ng DR', 'dr_one_day' => '1 araw matapos ang petsa ng DR', 'dr_same_day' => 'pagsapit ng petsa ng DR',
            'dr_no_number' => '(walang numero)', 'dr_supplier' => 'supplier',
            'dr_rest_added' => ', at ang natitira (%1) ay idinagdag ng may-ari nang mano-mano kalaunan, na binabanggit ang delivery na iyon',
            'dr_missing' => '; ang %1 nito (%2 sa presyo ng DR) ay hindi kailanman na-stock-in',
            'supplier_papers' => 'Noong %1, nag-save ka ng %2 na nagkakahalaga ng %3 sa cost, %4%5; walang papel ng supplier na na-file ng may-ari (DR o statement) ang nagpapakita ng delivery na ito.',
            'papers_from' => 'mula sa %1', 'papers_no_supplier' => 'nang walang nakapangalang supplier',
            'papers_reference' => ', DR / invoice no. %1', 'papers_no_reference' => ', nang walang numero ng DR / invoice',
            'unpapered_receivings' => 'Noong %1, sa %2 mong receiving, %3.',
            'unpapered_supplier' => '%1 ang walang nakapangalang supplier', 'unpapered_reference' => '%1 ang walang numero ng DR / invoice', 'unpapered_and' => ' at ',
            'months' => ['Enero', 'Pebrero', 'Marso', 'Abril', 'Mayo', 'Hunyo', 'Hulyo', 'Agosto', 'Setyembre', 'Oktubre', 'Nobyembre', 'Disyembre'],
            'stock_adjustments' => 'Noong %1, binawasan mo nang mano-mano ang stock ng %2 nang %3, na nagkakahalaga ng %4 sa cost%5.',
            'stock_reason' => ', na may dahilang "%1"',
            'stock_no_reason' => ', nang walang isinulat na dahilan',
            'cash_shifts' => 'Sa cash count ng shift na nagsara noong %1, ang nabilang mo ay %2 gayong ang inaasahan ay %3; %4 na %5.',
            'short' => 'kulang', 'over' => 'sobra',
            'price_changes' => 'Noong %1, ibinaba mo ang presyo ng %2 mula %3 tungo sa %4, at naibalik noong %5; %6 na linya ang nabenta sa mababang presyo sa pagitan.',
            'temporary_items' => 'Noong %1, sa benta %2, naglagay ka ng pansamantalang item na "%3" (%4) sa presyong %5, na hindi itinakda sa Mga item.',
            'suspended' => 'Noong %1, nag-hold ka ng benta %2 na nagkakahalaga ng %3, na hindi natapos hanggang ngayon.',
            'scpwd_ids' => 'Sa mga benta mo, ang SC/PWD ID na %1 ay ginamit nang %2 beses mula %3 hanggang %4, sa ilalim ng mga pangalang %5.',
            'off_hours' => 'Noong %1, nag-ring ka ng benta %2 na nagkakahalaga ng %3, sa oras na halos hindi nagbebenta ang shop.',
            'sensitive' => 'Noong %1, ginawa mo sa POS: %2 (%3).',
        ],
        'en' => [
            'title' => 'NOTICE TO EXPLAIN',
            'date' => 'Date', 'to' => 'To', 'from' => 'From', 're' => 'Subject',
            'intro' => "A review of %1's records in Radiance POS found the following that concern you:",
            'ground' => 'If proven, these may constitute a violation of: %1',
            'directive' => 'You are therefore directed to submit a written explanation of why no disciplinary action should be taken against you, within %1 (%2) days from your receipt of this notice.',
            'hearing' => 'You have the right to be heard. You may ask for a hearing or conference to explain your side and present your evidence, and you may bring a representative or counsel.',
            'hearing_set' => 'A hearing or conference is set on %1 at %2.',
            'suspension' => 'While the investigation is ongoing, you are placed under preventive suspension from %1 to %2 (%3 days), because your continued presence at work during this period poses a serious and imminent threat to the property of %4 or to your co-workers.',
            'no_reply' => 'If you do not submit an explanation within that period, you will be deemed to have waived your right to be heard, and management will decide on the evidence it has.',
            'not_verdict' => 'This notice is not a decision or a finding of guilt. Its purpose is to inform you of these findings and give you the opportunity to explain.',
            'received' => 'Received by:', 'signature' => 'Signature', 'name' => 'Name', 'received_at' => 'Date and time received',
            'numbers' => [5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten', 14 => 'fourteen', 15 => 'fifteen'],
            'below_cost' => 'On %1, in sale %2, you sold %3 (%4) at %5 each, below its cost of %6; a loss of %7.',
            'late_receivings' => 'On %1, in %2, you received %3 (%4) %5 days after it had run out; %6 had been sold before it was received (%7 at cost).',
            'voids' => 'On %1, sale %2, which you rang up, was voided, in the amount of %3%4.',
            'voids_late' => ', %1 minutes after the sale',
            'voids_self' => ', and you voided it yourself',
            'voids_rerung' => '; you rang it again cheaper as sale %1',
            'voids_no_record' => ' (no record of who cancelled it or when)',
            'returns' => 'On %1, in sale %2, you returned %3 in the amount of %4, paid back in %5%6.',
            'returns_unsold' => ', although the shop had not sold this item in the 30 days before',
            'split_receivings' => 'On %1, you made %2 separate receivings of one item each (%3: %4) from one supplier, with a total cost of %5%6.',
            'split_one' => ', in one sitting (from the first to the last: %1 min)',
            'split_hours' => ', spread over %1 hours of that day',
            'split_days' => '; you received from that supplier this way on %1 days in a row',
            'dr_lines' => 'DR %1 of %2, dated %3, lists %4 (%5) for the branch; you stocked in %6 of it in %7, %8%9.',
            'dr_days' => '%1 days after the DR date', 'dr_one_day' => '1 day after the DR date', 'dr_same_day' => 'by the DR date',
            'dr_no_number' => '(no number)', 'dr_supplier' => 'the supplier',
            'dr_rest_added' => ', and the owner later added the rest (%1) back by hand, naming that delivery',
            'dr_missing' => '; %1 of it (%2 at the DR price) was never stocked in',
            'supplier_papers' => 'On %1, you saved %2, worth %3 at cost, %4%5; no supplier paper the owner filed (DR or statement) shows this delivery.',
            'papers_from' => 'from %1', 'papers_no_supplier' => 'with no supplier named',
            'papers_reference' => ', DR / invoice no. %1', 'papers_no_reference' => ', with no DR / invoice number',
            'unpapered_receivings' => 'In %1, of your %2 receivings, %3.',
            'unpapered_supplier' => '%1 named no supplier', 'unpapered_reference' => '%1 had no DR / invoice number', 'unpapered_and' => ' and ',
            'months' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
            'stock_adjustments' => 'On %1, you took %3 of %2 off the stock by hand, worth %4 at cost%5.',
            'stock_reason' => ', with the reason "%1"',
            'stock_no_reason' => ', without writing a reason',
            'cash_shifts' => 'In the cash count of the shift that closed on %1, you counted %2 against an expected %3; %4 by %5.',
            'short' => 'short', 'over' => 'over',
            'price_changes' => 'On %1, you lowered the price of %2 from %3 to %4, and it was put back on %5; %6 lines were sold at the lower price in between.',
            'temporary_items' => 'On %1, in sale %2, you entered a temporary item "%3" (%4) at %5, a price not set in Items.',
            'suspended' => 'On %1, you suspended sale %2 in the amount of %3, which has not been finished to date.',
            'scpwd_ids' => 'In your sales, SC/PWD ID %1 was used %2 times from %3 to %4, under the names %5.',
            'off_hours' => 'On %1, you rang up sale %2 in the amount of %3, at an hour when the shop hardly ever sells.',
            'sensitive' => 'On %1, you did in the POS: %2 (%3).',
        ],
    ];

    /** A text of the document, its %1.. filled in */
    public static function text(string $lang, string $key, string ...$args): string
    {
        $text = (string) (self::TEXT[$lang][$key] ?? self::TEXT['en'][$key] ?? $key);
        $map = [];
        foreach ($args as $i => $arg) {
            $map['%' . ($i + 1)] = $arg;
        }

        // one pass: a "%2" inside an item's name or a reason is never filled in again
        return strtr($text, $map);
    }

    /** "5" as the notice writes it: in words when it can, else the number */
    public static function number_words(string $lang, int $n): string
    {
        return (string) (self::TEXT[$lang]['numbers'][$n] ?? $n);
    }

    /** a record's key in the form: <check>:<what makes the record one> */
    public static function key(string $check, array $row): string
    {
        $id = match ($check) {
            'below_cost' => $row['sale_id'] . '-' . $row['line'],
            'voids', 'returns', 'suspended', 'off_hours' => (string) $row['sale_id'],
            'temporary_items' => $row['sale_id'] . '-' . md5((string) $row['item']),
            'split_receivings' => (string) $row['day'],
            'stock_adjustments', 'late_receivings' => (string) $row['trans_id'],
            'dr_lines' => (string) $row['line_id'],
            'supplier_papers' => (string) $row['receiving_id'],
            'unpapered_receivings' => (string) $row['m'],
            'cash_shifts' => (string) $row['cashup_id'],
            'price_changes' => $row['item_id'] . '-' . strtotime((string) $row['lowered_at']),
            'scpwd_ids' => (string) $row['id'],
            'sensitive' => (string) $row['activity_id'],
            default => '',
        };

        return $check . ':' . $id;
    }

    /**
     * The sentence of one record, in the document's language
     * @param callable(string): string $when a moment as the shop shows it
     * @param callable(string): string $day a day as the shop shows it
     * @param callable(int): string $money centavos as the shop shows them
     * @param callable(int): string $qty thousandths as the shop shows them
     * @param callable(string): string $action an activity action's name
     */
    public static function fact(string $lang, string $check, array $row, callable $when, callable $day, callable $money, callable $qty, callable $action): string
    {
        $t = static fn (string $key, string ...$args): string => self::text($lang, $key, ...$args);
        $sale = static fn (mixed $id): string => 'POS ' . (int) $id;

        return match ($check) {
            'below_cost' => $t('below_cost', $when((string) $row['sale_time']), $sale($row['sale_id']), (string) $row['item'], $qty((int) $row['qty']), $money((int) $row['net']), $money((int) $row['cost']), $money((int) $row['loss'])),
            'late_receivings' => $t('late_receivings', $when((string) $row['trans_date']), 'RECV ' . (int) $row['receiving_id'], (string) $row['item'], $qty((int) $row['qty']), (string) $row['days'], $qty((int) $row['units']), $money((int) $row['value'])),
            'voids' => $t('voids', $when((string) $row['at']), $sale($row['sale_id']), $money((int) $row['amount']),
                (!empty($row['late']) ? $t('voids_late', (string) $row['minutes']) : '') . (!empty($row['self']) ? $t('voids_self') : '') . (($row['rerung'] ?? null) !== null ? $t('voids_rerung', $sale($row['rerung'])) : '') . (!empty($row['no_record']) ? $t('voids_no_record') : '')),
            'returns' => $t('returns', $when((string) $row['sale_time']), $sale($row['sale_id']), (string) $row['items'], $money((int) $row['amount']), (string) $row['payments'], !empty($row['unsold']) ? $t('returns_unsold') : ''),
            'split_receivings' => $t('split_receivings', $day((string) $row['day']), (string) $row['receivings'], implode(', ', array_map(static fn (string $id): string => 'RECV ' . (int) $id, explode(',', (string) $row['ids']))), (string) $row['items'], $money((int) $row['cost']),
                match ((string) ($row['sitting'] ?? '')) {
                    'one' => $t('split_one', (string) (int) $row['span_minutes']),
                    'hours' => $t('split_hours', (string) max(1, (int) round((int) $row['span_minutes'] / 60))),
                    'days' => $t('split_days', (string) (int) $row['run_days']),
                    default => '',
                }),
            'dr_lines' => self::dr_line($lang, $row, $day, $money, $qty),
            'supplier_papers' => $t('supplier_papers', $when((string) $row['receiving_time']), 'RECV ' . (int) $row['receiving_id'], $money((int) $row['total']),
                (string) $row['supplier'] !== '' ? $t('papers_from', (string) $row['supplier']) : $t('papers_no_supplier'),
                (string) $row['reference'] !== '' ? $t('papers_reference', (string) $row['reference']) : $t('papers_no_reference')),
            'unpapered_receivings' => $t('unpapered_receivings', self::month_words($lang, (string) $row['m']), (string) (int) $row['n'], implode($t('unpapered_and'), array_filter([
                (int) $row['no_supplier'] > 0 ? $t('unpapered_supplier', (string) (int) $row['no_supplier']) : '', (int) $row['no_reference'] > 0 ? $t('unpapered_reference', (string) (int) $row['no_reference']) : '']))),
            'stock_adjustments' => $t('stock_adjustments', $when((string) $row['trans_date']), (string) $row['item'], $qty((int) $row['qty']), $money((int) $row['value']),
                trim((string) $row['trans_comment']) !== '' ? $t('stock_reason', trim((string) $row['trans_comment'])) : $t('stock_no_reason')),
            'cash_shifts' => $t('cash_shifts', $when((string) $row['close_date']), $money((int) $row['counted']), $money((int) $row['expected']), $t((int) $row['diff'] < 0 ? 'short' : 'over'), $money(abs((int) $row['diff']))),
            'price_changes' => $t('price_changes', $when((string) $row['lowered_at']), (string) $row['item'], $money((int) $row['was']), $money((int) $row['low']), $when((string) $row['raised_at']), (string) $row['lines']),
            'temporary_items' => $t('temporary_items', $when((string) $row['sale_time']), $sale($row['sale_id']), (string) $row['item'], $qty((int) $row['qty']), $money((int) $row['price'])),
            'suspended' => $t('suspended', $when((string) $row['sale_time']), $sale($row['sale_id']), $money((int) $row['amount'])),
            'scpwd_ids' => $t('scpwd_ids', (string) $row['id'], (string) $row['uses'], $day((string) $row['first_at']), $day((string) $row['last_at']), (string) $row['shown_names']),
            'off_hours' => $t('off_hours', $when((string) $row['sale_time']), $sale($row['sale_id']), $money((int) $row['amount'])),
            'sensitive' => $t('sensitive', $when((string) $row['at']), $action((string) $row['action']), (string) $row['summary']),
            default => '',
        };
    }

    /**
     * A check's records that can be facts of one person's notice: its rows; the suppliers' papers (#198): the person's
     * receivings that no paper shows (its rows are the papers with no receiving, the owner's, no one's act)
     * @return list<array>
     */
    public static function rows(string $check, array $result): array
    {
        return $check === 'supplier_papers' ? ($result['receivings'] ?? []) : ($result['rows'] ?? []);
    }

    /** a DR line (#198): what the DR lists, what this person stocked in of it and when, and what became of the rest */
    private static function dr_line(string $lang, array $row, callable $day, callable $money, callable $qty): string
    {
        $mine = $row['mine'] ?? (is_array($row['by'] ?? null) && $row['by'] !== [] ? reset($row['by']) : ['qty' => 0, 'ids' => [], 'days' => 0]);
        $rest = match ((string) $row['class']) {
            'late_added_back' => self::text($lang, 'dr_rest_added', $qty((int) $row['added_back'])),
            'partial' => self::text($lang, 'dr_missing', $qty((int) $row['missing']), $money((int) $row['value_missing'])),
            default => '',
        };

        return self::text($lang, 'dr_lines', trim((string) $row['dr_no']) !== '' ? trim((string) $row['dr_no']) : self::text($lang, 'dr_no_number'),
            trim((string) $row['supplier']) !== '' ? trim((string) $row['supplier']) : self::text($lang, 'dr_supplier'), $day((string) $row['dr_date']), (string) $row['item'],
            $qty((int) $row['due']), $qty((int) $mine['qty']), implode(', ', array_map(static fn (mixed $id): string => 'RECV ' . (int) $id, (array) $mine['ids'])),
            self::text($lang, (int) $mine['days'] > 1 ? 'dr_days' : ((int) $mine['days'] === 1 ? 'dr_one_day' : 'dr_same_day'), (string) (int) $mine['days']), $rest);
    }

    /** "Oktubre 2026" / "October 2026": a 'Y-m' month in the document's language */
    public static function month_words(string $lang, string $month): string
    {
        $n = (int) substr($month, 5, 2);

        return $n >= 1 && $n <= 12 ? self::TEXT[$lang]['months'][$n - 1] . ' ' . substr($month, 0, 4) : $month;
    }

    // ================================================================================================ the Word file

    /**
     * The NTE as a .docx (WordprocessingML, Letter, 1-inch margins, Times New Roman 12): $doc as Nte::document() makes
     * it. ZipArchive builds it in a temporary file, read back and removed.
     */
    public static function docx(array $doc): string
    {
        $x = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $run = static fn (string $text, bool $bold = false): string => '<w:r><w:rPr>' . ($bold ? '<w:b/>' : '') . '</w:rPr><w:t xml:space="preserve">' . $x($text) . '</w:t></w:r>';
        $p = static fn (string $runs, string $props = ''): string => '<w:p><w:pPr><w:spacing w:after="160" w:line="276" w:lineRule="auto"/>' . $props . '</w:pPr>' . $runs . '</w:p>';
        $justify = '<w:jc w:val="both"/>';
        $body = $p($run($doc['company'], true), '<w:jc w:val="center"/>');
        if ($doc['address'] !== '') {
            foreach (preg_split('/\R/', $doc['address']) ?: [] as $line) {
                $body .= $p($run(trim($line)), '<w:jc w:val="center"/><w:spacing w:after="0"/>');
            }
        }
        $body .= $p('', '') . $p($run($doc['title'], true), '<w:jc w:val="center"/>');
        foreach ($doc['heads'] as [$label, $value]) {
            $body .= $p($run($label . ':', true) . $run("\t" . $value), '<w:tabs><w:tab w:val="left" w:pos="1800"/></w:tabs><w:spacing w:after="40"/>');
        }
        $body .= $p('', '') . $p($run($doc['intro']), $justify);
        foreach ($doc['facts'] as $i => $fact) {
            $body .= $p($run(($i + 1) . ".\t" . $fact), '<w:tabs><w:tab w:val="left" w:pos="720"/></w:tabs><w:ind w:left="720" w:hanging="360"/>' . $justify);
        }
        foreach ($doc['paragraphs'] as $paragraph) {
            $body .= $p($run($paragraph), $justify);
        }
        $body .= $p('', '') . $p('', '') . $p($run('______________________________')) . $p($run($doc['signer'], true), '<w:spacing w:after="0"/>') . $p($run($doc['signer_position']));
        $body .= $p('', '') . $p($run($doc['received_label'], true));
        foreach ($doc['received_lines'] as $label) {
            $body .= $p($run($label . ': ______________________________'));
        }
        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body
            . '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440" w:header="720" w:footer="720" w:gutter="0"/></w:sectPr>'
            . '</w:body></w:document>';
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman" w:cs="Times New Roman"/><w:sz w:val="24"/><w:szCs w:val="24"/><w:lang w:val="' . ($doc['lang'] === 'tl' ? 'fil-PH' : 'en-PH') . '"/></w:rPr></w:rPrDefault></w:docDefaults></w:styles>';
        $file = tempnam(sys_get_temp_dir(), 'rpos-nte-');
        $zip = new ZipArchive();
        if ($file === false || $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('radiance-pos: the NTE file could not be made');
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', $document);
        $zip->addFromString('word/styles.xml', $styles);
        $zip->close();
        $bytes = (string) file_get_contents($file);
        @unlink($file);

        return $bytes;
    }
}
