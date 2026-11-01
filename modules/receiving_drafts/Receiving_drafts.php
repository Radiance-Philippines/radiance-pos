<?php
require_once __DIR__ . '/lib/Draft_store.php';
require_once __DIR__ . '/lib/Dr_links.php';
require_once dirname(__DIR__) . '/chat/lib/Chat_files.php';
require_once dirname(__DIR__) . '/supplier_papers/Supplier_papers.php';
require_once dirname(__DIR__) . '/guard/Guard.php';

use Radiance\Grants;
use Radiance\Lang;

/**
 * Upload DR and the receiving drafts' approval (#195, #196; owner, 2026-11-01, the JVM receiving investigation: "the
 * one who uploads a DR never approves it"). A delivery's DR is photographed when it comes, read in the browser, checked
 * against the goods and submitted as a draft; someone who did not upload it approves it, and only then does the stock
 * move (lib/Draft_store::approve, through core/Pos/Receiving). Nothing here touches the stock before that.
 *
 *   GET  receiving_drafts                    the drafts: waiting for approval, drafts, approved, rejected, historical
 *   GET  receiving_drafts/badge              the receiving screen's Upload DR button with how many wait (lazy, HTMX)
 *   GET  receiving_drafts/upload             Upload DR, step 1 for a new DR (its branch, supplier, photos)
 *   POST receiving_drafts/create             the new draft and its photos
 *   GET  receiving_drafts/edit/<id>?step=    the steps: photos, lines (read in the browser), check, submit
 *   POST receiving_drafts/photos/<id>        more pages; POST receiving_drafts/remove_page/<id>   a page out
 *   GET  receiving_drafts/page_file/<page>   a page's photo
 *   POST receiving_drafts/read/<id>          a page's text (the browser's OCR lines, or typed) -> its lines
 *   POST receiving_drafts/save_lines/<id>    the check step: the lines as corrected, the pages' printed totals; then a
 *                                            line typed in or taken out (go=add:<page>, remove:<line>), or a step
 *   GET  receiving_drafts/items?term=&line=  the item picker's choices (typed, 300 ms debounce)
 *   POST receiving_drafts/header/<id>        the branch, supplier, DR number, date, instruction
 *   POST receiving_drafts/submit/<id>        for approval; POST receiving_drafts/historical/<id>   a past DR, no stock
 *   GET  receiving_drafts/show/<id>          one draft, its lines and checks; Approve / Reject for an approver
 *   POST receiving_drafts/approve/<id>, reject/<id>   receivings_approve, never the uploader or last editor
 *   POST receiving_drafts/reopen/<id>        a submitted draft taken back, a rejected one opened again
 *   GET  receiving_drafts/attach/<recv>      Attach its DR (#205): the DR of a receiving made by hand, the same steps
 *                                            (photos, lines if wanted, its number and date) saved by header go=attach
 *                                            as status 'attached', linked to the receiving; no stock moves
 *
 * Who: the receivings grant (and a branch to receive at) uploads, changes and submits; "Approve receivings"
 * (receivings_approve) approves or rejects; a historical DR is the owner's or an admin's (Settings); a DR is attached
 * to a receiving by whoever may change it (receivings_edit, the owner / admin) or by the person who made it, in its
 * first 24 hours (Dr_links::may_attach). Every write is a POST (CSRF checked by modules/guard); none while the shop is
 * linked to Radiance Store (its receivings are there).
 */
class Receiving_drafts extends Trongate
{
    public const TABS = ['submitted', 'draft', 'approved', 'rejected', 'historical', 'attached'];
    public const STEPS = ['photos', 'lines', 'check', 'submit'];
    /** the photo types a page may be */
    public const PHOTO_TYPES = ['jpg', 'jpeg', 'png', 'webp'];
    private const FLASH = 'rpos_drafts_flash';

    private ?Db $db = null;
    private int $me = 0;
    private ?Draft_store $store = null;
    private ?Dr_links $links = null;

    // =================================================================================================================
    // Pages
    // =================================================================================================================

    public function index(): void
    {
        $this->open();
        $this->lazy_notices();
        $counts = $this->store->counts();
        $tab = is_string($_GET['tab'] ?? null) && in_array($_GET['tab'], self::TABS, true) ? $_GET['tab'] : ($counts['submitted'] > 0 || $counts['draft'] === 0 ? 'submitted' : 'draft');
        $this->page('index', Lang::line('rpos_drafts_title'), [
            'tab' => $tab, 'counts' => $counts, 'rows' => $this->store->list($tab), 'can_approve' => $this->can_approve(), 'me' => $this->me,
        ]);
    }

    /** the receiving screen's entry (an HTMX fragment it asks for when it opens): Upload DR, the drafts and how many wait */
    public function badge(): void
    {
        $this->open(false, true);
        $this->lazy_notices();
        header('Cache-Control: no-store');
        $waiting = $this->store->waiting();
        echo '<a href="' . rpos_e(rpos_url('receiving_drafts/upload')) . '" class="tw-btn tw-btn-primary tw-btn-sm" id="rpos-upload-dr">' . rpos_icon('camera') . rpos_t('rpos_drafts_upload') . '</a> '
            . '<a href="' . rpos_e(rpos_url('receiving_drafts')) . '" class="tw-btn tw-btn-default tw-btn-sm" id="rpos-drafts-list">' . rpos_icon('inbox') . rpos_t('rpos_drafts_title')
            . ($waiting > 0 ? ' <span class="rpos-drafts-count" style="display:inline-block;min-width:18px;margin-left:4px;padding:0 5px;font-size:11px;font-weight:700;line-height:18px;text-align:center;color:#fff;background:#d97706;border-radius:999px" title="' . rpos_t('rpos_drafts_waiting_n', (string) $waiting) . '">' . $waiting . '</span>' : '') . '</a>';
    }

    /** Upload DR, step 1, before the draft exists */
    public function upload(): void
    {
        $this->open();
        $locations = $this->store->locations($this->me);
        $this->wizard(null, 'photos', ['locations' => $locations]);
    }

    /**
     * Attach its DR (#205), step 1 for a receiving made by hand: the photos of its DR's pages and its supplier (the
     * receiving's). A DR already being attached to it is continued instead.
     */
    public function attach(): void
    {
        $this->open();
        $receiving = $this->receiving_or_404($this->url_id() ?? 0);
        $this->attacher_or_refuse($receiving);
        $going = $this->store->attaching((int) $receiving['receiving_id']);
        if ($going !== null) {
            $this->go($this->step_url($going, 'photos'));

            return;
        }
        $this->wizard(null, 'photos', ['locations' => [], 'attach' => $receiving]);
    }

    public function create(): void
    {
        $this->open(true);
        $locations = $this->store->locations($this->me);
        $location = (int) ($_POST['location_id'] ?? 0);
        $supplier = (int) ($_POST['supplier_id'] ?? 0);
        $attach = (int) ($_POST['attach_to'] ?? 0) > 0 ? $this->receiving_or_404((int) $_POST['attach_to']) : null;
        $head = [];
        if ($attach !== null) {
            // Attach its DR (#205): the receiving's branch; its reference and day to start from
            $this->attacher_or_refuse($attach);
            $location = (int) $attach['location_id'];
            $head = ['dr_no' => mb_strlen((string) $attach['reference'], 'UTF-8') <= Draft_rules::MAX_DR_NO ? (string) $attach['reference'] : '', 'dr_date' => substr((string) $attach['receiving_time'], 0, 10)];
        } elseif (!isset($locations[$location])) {
            $this->flash('danger', Lang::line('rpos_drafts_error_location'));
            $this->go(rpos_url('receiving_drafts/upload'));

            return;
        }
        if ($supplier !== 0 && !isset($this->store->suppliers()[$supplier])) {
            $supplier = 0;
        }
        [$files, $errors] = $this->kept_photos();
        $id = $this->store->create($location, $supplier, $this->me, $this->now(), (int) ($attach['receiving_id'] ?? 0), $head);
        foreach ($files as $file) {
            $this->store->add_page($id, $file, $this->me, $this->now());
        }
        if ($files === []) {
            // no photo (none chosen, the demo shop, or every one refused): one page to type
            $this->store->add_page($id, null, $this->me, $this->now());
        }
        if ($errors !== []) {
            $this->flash('warning', implode(' ', array_unique($errors)));
        }
        $this->go($this->step_url($id, 'lines'));
    }

    public function edit(): void
    {
        $this->open();
        $draft = $this->draft_or_404();
        $step = is_string($_GET['step'] ?? null) && in_array($_GET['step'], self::STEPS, true) ? $_GET['step'] : 'photos';
        if (!Draft_rules::editable($draft)) {
            $this->go(rpos_url('receiving_drafts/show/' . (int) $draft['draft_id']));

            return;
        }
        $this->wizard($draft, $step, ['locations' => $this->store->locations($this->me) + [(int) $draft['location_id'] => (string) $draft['location_name']],
            'attach' => (int) ($draft['attach_to'] ?? 0) > 0 ? $this->links->receiving((int) $draft['attach_to']) : null]);
    }

    public function show(): void
    {
        $this->open();
        $this->lazy_notices();
        $draft = $this->draft_or_404();
        $w = $this->store->worked_out($draft);
        $this->page('show', Lang::line('rpos_drafts_one', Draft_store::label($draft)), [
            'draft' => $draft, 'pages' => $this->store->pages((int) $draft['draft_id']), 'lines' => $w['lines'], 'checks' => $w['checks'],
            'can_approve' => $this->can_approve(), 'refusal' => Draft_rules::approval_refusal($draft, $this->me), 'can_edit' => $this->can_edit($draft), 'me' => $this->me,
            'receivings' => $this->links->receivings_of((int) $draft['draft_id']),
        ]);
    }

    /** a page's photo (as Supplier_papers::file serves a paper's); ?thumb=1 its small copy when it has one (#205) */
    public function page_file(): void
    {
        $this->open();
        $page = $this->store->page($this->url_id() ?? 0);
        $path = $page !== null && (string) $page['file'] !== '' ? $this->files()->absolute((string) $page['file']) : null;
        if ($path !== null && ($_GET['thumb'] ?? '') === '1') {
            // Chat_files keeps a picture's THUMB_EDGE px copy beside it ("<name>_t.<ext>")
            $small = $this->files()->absolute((string) preg_replace('/(\.[A-Za-z0-9]+)$/', '_t$1', (string) $page['file']));
            $path = $small ?? $path;
        }
        if ($path === null || $this->store->draft((int) $page['draft_id']) === null) {
            http_response_code(404);
            exit;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . (string) $page['file_type']);
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        readfile($path);
        exit;
    }

    /** the item picker's choices for one line: <option>s, the one chosen first */
    public function items(): void
    {
        $this->open(false, true);
        header('Cache-Control: no-store');
        $term = is_string($_GET['term'] ?? null) ? mb_substr(trim($_GET['term']), 0, 60) : '';
        $rows = $this->store->search_items($term);
        echo '<option value="0">' . rpos_t($rows === [] && $term !== '' ? 'rpos_drafts_item_none_found' : 'rpos_drafts_item_pick') . '</option>';
        foreach ($rows as $i => $r) {
            echo '<option value="' . (int) $r['item_id'] . '"' . ($i === 0 ? ' selected' : '') . '>' . rpos_e((string) $r['name']) . ((string) ($r['item_number'] ?? '') !== '' ? ' · ' . rpos_e((string) $r['item_number']) : '') . '</option>';
        }
    }

    // =================================================================================================================
    // Writes (POST)
    // =================================================================================================================

    public function photos(): void
    {
        $draft = $this->editable_or_refuse();
        [$files, $errors] = $this->kept_photos();
        foreach ($files as $file) {
            $this->store->add_page((int) $draft['draft_id'], $file, $this->me, $this->now());
        }
        if (($_POST['blank'] ?? '') === '1') {
            $this->store->add_page((int) $draft['draft_id'], null, $this->me, $this->now());
        }
        if ($errors !== []) {
            $this->flash('warning', implode(' ', array_unique($errors)));
        } elseif ($files !== []) {
            $this->flash('success', Lang::line('rpos_drafts_photos_added', (string) count($files)));
        }
        $this->go($this->step_url((int) $draft['draft_id'], 'photos'));
    }

    public function remove_page(): void
    {
        $draft = $this->editable_or_refuse();
        $this->store->remove_page((int) $draft['draft_id'], (int) ($_POST['page_id'] ?? 0), $this->me, $this->now());
        $this->flash('success', Lang::line('rpos_drafts_page_removed'));
        $this->go($this->step_url((int) $draft['draft_id'], 'photos'));
    }

    /**
     * A page's text -> its lines: the browser's OCR sends lines[] (answered with JSON for the page's script), a person's
     * typed or corrected text comes as text (answered by going to the check step)
     */
    public function read(): void
    {
        $draft = $this->editable_or_refuse();
        $page = (int) ($_POST['page'] ?? 0);
        $json = is_array($_POST['lines'] ?? null);
        $lines = $json ? array_values(array_filter($_POST['lines'], 'is_string')) : preg_split('/\R/u', is_string($_POST['text'] ?? null) ? $_POST['text'] : '');
        $lines = array_map(static fn (string $l): string => mb_substr($l, 0, 300), array_slice($lines ?: [], 0, 400));
        // where each word sits on the photo, when the reader gives it: the DR's rows put back together from that
        // (core/Pos/Dr_parser::lines_from_boxes), so a row read as two or three lines is one line again
        $boxes = $json ? self::boxes(is_string($_POST['boxes'] ?? null) ? $_POST['boxes'] : '') : null;
        $rebuilt = $boxes !== null ? \Radiance\Pos\Dr_parser::lines_from_boxes($boxes) : null;
        if ($rebuilt !== null) {
            $lines = array_slice($rebuilt, 0, 400);
        }
        $guess = (int) \Radiance\Papers::read_dr($lines, array_map(static fn (int $id, string $name): array => ['person_id' => $id, 'name' => $name], array_keys($this->store->suppliers()), $this->store->suppliers()), date('Y-m-d'))['supplier_id'];
        $read = $this->store->read_page((int) $draft['draft_id'], $page, $lines, $this->me, $this->now(), $guess);
        if ($json) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['lines' => $read['lines'], 'unread' => $read['unread'], 'text' => implode("\n", $lines), 'next' => $this->step_url((int) $draft['draft_id'], 'check')], JSON_UNESCAPED_UNICODE);

            return;
        }
        $this->flash($read['lines'] > 0 ? 'success' : 'warning', Lang::line($read['lines'] > 0 ? 'rpos_drafts_read_done' : 'rpos_drafts_read_none', (string) $page, (string) $read['lines'])
            . ($read['unread'] !== [] ? ' ' . Lang::line('rpos_drafts_read_unread', (string) count($read['unread'])) : ''));
        $this->go($this->step_url((int) $draft['draft_id'], $read['lines'] > 0 ? 'check' : 'lines'));
    }

    /** the check step saved: every line as posted (line[<id>][field]) and each page's printed totals (page[<n>][...]) */
    public function save_lines(): void
    {
        $draft = $this->editable_or_refuse();
        $errors = [];
        $lines = [];
        foreach (is_array($_POST['line'] ?? null) ? $_POST['line'] : [] as $id => $in) {
            if (!is_array($in) || !ctype_digit((string) $id)) {
                continue;
            }
            $s = static fn (string $k, int $max): string => mb_substr(trim(is_string($in[$k] ?? null) ? $in[$k] : ''), 0, $max);
            $price = Draft_rules::centavos($s('price', 20));
            $amount = Draft_rules::centavos($s('amount', 20));
            $here = $s('qty_here', 20) === '' ? null : Draft_rules::thousandths($s('qty_here', 20));
            $other = $s('qty_other', 20) === '' ? null : Draft_rules::thousandths($s('qty_other', 20));
            $factor = $s('factor', 20) === '' ? 1000 : Draft_rules::thousandths($s('factor', 20));
            $expiry = $s('expiry', 20);
            $expiry_ymd = $expiry === '' ? '' : (Draft_rules::date($expiry) ?? Draft_rules::expiry($expiry));
            foreach (['price' => $price, 'amount' => $amount, 'qty_here' => $s('qty_here', 20) === '' ? 0 : $here, 'qty_other' => $s('qty_other', 20) === '' ? 0 : $other, 'factor' => $factor] as $field => $v) {
                if ($v === null) {
                    $errors[] = Lang::line('rpos_drafts_error_number', Lang::line('rpos_drafts_col_' . $field), (string) (int) ($in['n'] ?? 0));
                }
            }
            if ($expiry !== '' && $expiry_ymd === '') {
                $errors[] = Lang::line('rpos_drafts_error_expiry', (string) (int) ($in['n'] ?? 0));
            }
            $lines[(int) $id] = ['dr_qty_text' => $s('dr_qty_text', 40), 'dr_text' => $s('dr_text', Draft_rules::MAX_TEXT), 'lot' => $s('lot', 40), 'expiry' => (string) $expiry_ymd,
                'price' => (int) $price, 'amount' => (int) $amount, 'item_id' => (int) ($in['item_id'] ?? 0), 'factor' => max(1, (int) $factor), 'qty_here' => $here, 'qty_other' => $other];
        }
        $pages = [];
        foreach (is_array($_POST['page'] ?? null) ? $_POST['page'] : [] as $n => $in) {
            if (!is_array($in) || !ctype_digit((string) $n)) {
                continue;
            }
            $t = Draft_rules::centavos(is_string($in['page_total'] ?? null) ? $in['page_total'] : '');
            $r = Draft_rules::centavos(is_string($in['running_total'] ?? null) ? $in['running_total'] : '');
            if ($t === null || $r === null) {
                $errors[] = Lang::line('rpos_drafts_error_total', (string) (int) $n);
            }
            $pages[(int) $n] = ['page_total' => (int) $t, 'running_total' => (int) $r];
        }
        if ($errors !== []) {
            // nothing saved: the person fixes the boxes named
            $this->flash('danger', implode(' ', array_unique($errors)));
            $this->go($this->step_url((int) $draft['draft_id'], 'check'));

            return;
        }
        $id = (int) $draft['draft_id'];
        $this->store->save_lines($id, $lines, $pages, $this->me, $this->now());
        // then what the button asked for: a line typed in, a line out, the next or the last step, or this one again
        $go = is_string($_POST['go'] ?? null) ? $_POST['go'] : '';
        if (preg_match('/^add:(\d+)$/', $go, $m) === 1) {
            $line = $this->store->add_line($id, max(1, (int) $m[1]), $this->me, $this->now());
            $this->go($this->step_url($id, 'check') . '#rpos-line-' . $line);

            return;
        }
        if (preg_match('/^remove:(\d+)$/', $go, $m) === 1) {
            $this->store->remove_line($id, (int) $m[1], $this->me, $this->now());
            $this->flash('success', Lang::line('rpos_drafts_line_removed'));
            $this->go($this->step_url($id, 'check'));

            return;
        }
        $this->flash('success', Lang::line('rpos_drafts_lines_saved'));
        $this->go($this->step_url($id, ['next' => 'submit', 'back' => 'lines'][$go] ?? 'check'));
    }

    /** the header (step 1: branch and supplier; step 4: DR number, date, instruction), then where the form goes */
    public function header(): void
    {
        $draft = $this->editable_or_refuse();
        $in = ['supplier_id' => (int) $draft['supplier_id'], 'location_id' => (int) $draft['location_id'], 'dr_no' => (string) $draft['dr_no'], 'dr_date' => (string) $draft['dr_date'], 'instruction' => (string) $draft['instruction']];
        $errors = [];
        if (array_key_exists('supplier_id', $_POST)) {
            $in['supplier_id'] = (int) $_POST['supplier_id'];
            if ($in['supplier_id'] !== 0 && !isset($this->store->suppliers()[$in['supplier_id']])) {
                $errors[] = Lang::line('rpos_drafts_error_supplier');
            }
        }
        if (array_key_exists('location_id', $_POST)) {
            $in['location_id'] = (int) $_POST['location_id'];
            if (!isset($this->store->locations($this->me)[$in['location_id']]) && $in['location_id'] !== (int) $draft['location_id']) {
                $errors[] = Lang::line('rpos_drafts_error_location');
            }
        }
        if (array_key_exists('dr_no', $_POST)) {
            $in['dr_no'] = trim(is_string($_POST['dr_no']) ? $_POST['dr_no'] : '');
            if (mb_strlen($in['dr_no'], 'UTF-8') > Draft_rules::MAX_DR_NO) {
                $errors[] = Lang::line('rpos_drafts_problem_dr_no_long', (string) Draft_rules::MAX_DR_NO);
            }
        }
        if (array_key_exists('dr_date', $_POST)) {
            $typed = trim(is_string($_POST['dr_date']) ? $_POST['dr_date'] : '');
            $in['dr_date'] = $typed === '' ? '' : (string) Draft_rules::date($typed);
            if ($typed !== '' && $in['dr_date'] === '') {
                $errors[] = Lang::line('rpos_drafts_problem_date');
            }
        }
        if (array_key_exists('instruction', $_POST)) {
            $in['instruction'] = mb_substr(trim(is_string($_POST['instruction']) ? $_POST['instruction'] : ''), 0, Draft_rules::MAX_TEXT);
        }
        $go = (string) ($_POST['go'] ?? '');
        $step = in_array((string) ($_POST['step'] ?? ''), self::STEPS, true) ? (string) $_POST['step'] : 'photos';
        if ($errors !== []) {
            $this->flash('danger', implode(' ', $errors));
            $this->go($this->step_url((int) $draft['draft_id'], $step));

            return;
        }
        $this->store->save_header((int) $draft['draft_id'], $in, $this->me, $this->now());
        if ($go === 'submit' || $go === 'historical' || $go === 'attach') {
            $this->finish($go);

            return;
        }
        $next = ['next' => self::STEPS[min(count(self::STEPS) - 1, (int) array_search($step, self::STEPS, true) + 1)], 'back' => self::STEPS[max(0, (int) array_search($step, self::STEPS, true) - 1)]][$go] ?? $step;
        $this->flash('success', Lang::line('rpos_drafts_saved'));
        $this->go($this->step_url((int) $draft['draft_id'], $next));
    }

    public function submit(): void
    {
        $this->editable_or_refuse();
        $this->finish('submit');
    }

    public function historical(): void
    {
        $this->editable_or_refuse();
        $this->finish('historical');
    }

    public function reopen(): void
    {
        $this->open(true);
        $draft = $this->draft_or_404();
        if (!$this->can_edit($draft + ['status' => 'draft'])) {
            $this->refuse(403, Lang::line('rpos_drafts_refused_branch'));
        }
        $ok = $this->store->reopen((int) $draft['draft_id'], $this->me, $this->now());
        $this->flash($ok ? 'success' : 'warning', Lang::line($ok ? 'rpos_drafts_reopened' : 'rpos_drafts_refused_not_submitted'));
        $this->go($ok ? $this->step_url((int) $draft['draft_id'], 'check') : rpos_url('receiving_drafts/show/' . (int) $draft['draft_id']));
    }

    public function approve(): void
    {
        $this->open(true);
        $this->approver_or_refuse();
        $draft = $this->draft_or_404();
        try {
            $done = $this->store->approve((int) $draft['draft_id'], $this->me, $this->now(), static fn (int $id): string => rpos_url('receivings/receipt/' . $id));
        } catch (\Throwable $e) {
            error_log('radiance-pos receiving_drafts/approve: ' . $e->getMessage());
            $busy = $e instanceof \PDOException && (stripos($e->getMessage(), 'locked') !== false || stripos($e->getMessage(), 'busy') !== false);
            $this->flash('danger', Lang::line($busy ? 'rpos_drafts_busy' : 'rpos_drafts_approve_failed'));
            $this->go(rpos_url('receiving_drafts/show/' . (int) $draft['draft_id']));

            return;
        }
        if (isset($done['refused'])) {
            http_response_code(409);
            $this->flash('danger', Lang::line($done['refused']));
            $this->go(rpos_url('receiving_drafts/show/' . (int) $draft['draft_id']));

            return;
        }
        $this->flash('success', $done['receiving_id'] > 0 ? Lang::line('rpos_drafts_approved', 'RECV ' . $done['receiving_id']) : Lang::line('rpos_drafts_approved_none'));
        $this->go(rpos_url('receiving_drafts/show/' . (int) $draft['draft_id']));
    }

    public function reject(): void
    {
        $this->open(true);
        $this->approver_or_refuse();
        $draft = $this->draft_or_404();
        $reason = mb_substr(trim(is_string($_POST['reason'] ?? null) ? $_POST['reason'] : ''), 0, 500);
        if ($reason === '') {
            $this->flash('danger', Lang::line('rpos_drafts_error_reason'));
            $this->go(rpos_url('receiving_drafts/show/' . (int) $draft['draft_id']) . '#rpos-drafts-reject');

            return;
        }
        $refused = $this->store->reject((int) $draft['draft_id'], $this->me, $reason, $this->now());
        if ($refused !== null) {
            http_response_code(409);
        }
        $this->flash($refused === null ? 'success' : 'danger', Lang::line($refused ?? 'rpos_drafts_rejected'));
        $this->go(rpos_url('receiving_drafts/show/' . (int) $draft['draft_id']));
    }

    // =================================================================================================================
    // What the views read
    // =================================================================================================================

    /** the address of a step of a draft */
    public static function step_link(int $draft_id, string $step): string
    {
        return rpos_url('receiving_drafts/edit/' . $draft_id) . '?step=' . rawurlencode($step);
    }

    // =================================================================================================================
    // Plumbing
    // =================================================================================================================

    /**
     * The reader's boxes as the page's script sends them (JSON: per line, [text, x, y, width, height] per word), kept
     * to what a DR page can have; null when they do not read
     * @return list<list<array{0: string, 1: float, 2: float, 3: float, 4: float}>>|null
     */
    public static function boxes(string $json): ?array
    {
        if ($json === '' || strlen($json) > 400000) {
            return null;
        }
        $in = json_decode($json, true);
        if (!is_array($in) || $in === []) {
            return null;
        }
        $out = [];
        foreach (array_slice($in, 0, 400) as $line) {
            if (!is_array($line)) {
                return null;
            }
            $words = [];
            foreach (array_slice($line, 0, 60) as $b) {
                if (!is_array($b) || count($b) < 5 || !is_string($b[0]) || !is_numeric($b[1]) || !is_numeric($b[2]) || !is_numeric($b[3]) || !is_numeric($b[4])) {
                    return null;
                }
                $words[] = [mb_substr($b[0], 0, 200), (float) $b[1], (float) $b[2], (float) $b[3], (float) $b[4]];
            }
            $out[] = $words;
        }

        return $out;
    }

    /** submit, keep as historical, or attach to its receiving; the problems listed on the submit step when there are any */
    private function finish(string $how): void
    {
        $draft = $this->draft_or_404();
        if ($how === 'historical' && !Grants::has_module($this->db, $this->me, 'config')) {
            $this->refuse(403, \Radiance\Refusal::no_permission(Lang::line('rpos_drafts_historical'), $this->db, $this->me));
        }
        if ($how === 'attach') {
            $problems = $this->store->attach((int) $draft['draft_id'], $this->me, $this->now());
            if ($problems !== null) {
                $this->flash('danger', Lang::line('rpos_drafts_not_yet', (string) count($problems)));
                $this->go($this->step_url((int) $draft['draft_id'], 'submit'));

                return;
            }
            // success, and the next step: the receiving itself, its DR on it
            $_SESSION[Dr_links::FLASH] = ['success', Lang::line('rpos_drafts_attached', Draft_store::label($this->store->draft((int) $draft['draft_id']) ?? $draft), 'RECV ' . (int) $draft['attach_to'])];
            $this->go(rpos_url('receivings/receipt/' . (int) $draft['attach_to']) . '#rpos-dr-panel');

            return;
        }
        $problems = $how === 'historical' ? $this->store->historical((int) $draft['draft_id'], $this->me, $this->now()) : $this->store->submit((int) $draft['draft_id'], $this->me, $this->now());
        if ($problems !== null) {
            $this->flash('danger', Lang::line('rpos_drafts_not_yet', (string) count($problems)));
            $this->go($this->step_url((int) $draft['draft_id'], 'submit'));

            return;
        }
        $this->flash('success', Lang::line($how === 'historical' ? 'rpos_drafts_kept_historical' : 'rpos_drafts_submitted'));
        $this->go(rpos_url('receiving_drafts/show/' . (int) $draft['draft_id']));
    }

    /** the wizard's page: the step rail, the step's own part, Back / Next */
    private function wizard(?array $draft, string $step, array $data): void
    {
        $id = $draft !== null ? (int) $draft['draft_id'] : 0;
        $w = $draft !== null ? $this->store->worked_out($draft) : ['lines' => [], 'checks' => ['pages' => [], 'total' => 0, 'problems' => []]];
        $suggestions = [];
        if ($draft !== null && $step === 'check') {
            foreach ($w['lines'] as $l) {
                if ((int) $l['item_id'] === 0 && trim((string) $l['dr_text']) !== '') {
                    $suggestions[(int) $l['line_id']] = $this->store->suggestions($l);
                }
            }
        }
        $this->page('wizard', Lang::line('rpos_drafts_upload'), $data + [
            'draft' => $draft, 'step' => $step, 'pages' => $id > 0 ? $this->store->pages($id) : [], 'lines' => $w['lines'], 'checks' => $w['checks'],
            'suppliers' => $this->store->suppliers(), 'suggestions' => $suggestions, 'can_historical' => Grants::has_module($this->db, $this->me, 'config'),
            'demo' => \Radiance\Demo::on(), 'ocr_base' => Supplier_papers::OCR_BASE, 'attach' => null,
        ]);
    }

    /** the photos posted (photos[]), each kept by Chat_files' checks: [kept files, why some were not] */
    private function kept_photos(): array
    {
        $upload = $_FILES['photos'] ?? null;
        if (!is_array($upload) || !is_array($upload['name'] ?? null)) {
            return [[], []];
        }
        if (\Radiance\Demo::on()) {
            Lang::load('rpos_demo');

            return [[], array_filter($upload['name'], static fn ($n): bool => (string) $n !== '') !== [] ? [Lang::line('rpos_demo_no_upload')] : []];
        }
        $files = [];
        $errors = [];
        $have = count($this->db->select('SELECT 1 FROM {rpos_receiving_draft_pages} WHERE draft_id = :d AND deleted = 0', ['d' => $this->url_id() ?? 0]));
        foreach ($upload['name'] as $i => $name) {
            $error = (int) ($upload['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE || (string) $name === '') {
                continue;
            }
            if ($have + count($files) >= Draft_rules::MAX_PAGES) {
                $errors[] = Lang::line('rpos_drafts_error_pages', (string) Draft_rules::MAX_PAGES);
                break;
            }
            if (!in_array(strtolower(pathinfo((string) $name, PATHINFO_EXTENSION)), self::PHOTO_TYPES, true)) {
                $errors[] = Lang::line('rpos_drafts_error_photo_type', (string) $name);
                continue;
            }
            $kept = $this->files()->keep((string) $upload['tmp_name'][$i], (string) $name, (int) ($upload['size'][$i] ?? 0), $error, date('Y-m-d H:i:s'));
            if (is_string($kept)) {
                $errors[] = Lang::line($kept === 'rpos_chat_file_too_big' ? 'rpos_drafts_error_photo_big' : 'rpos_drafts_error_photo_type', (string) $name);
                continue;
            }
            $files[] = ['path' => $kept['path'], 'name' => $kept['name'], 'mime' => $kept['mime'], 'size' => (int) $kept['size']];
        }

        return [$files, $errors];
    }

    /** the drafts' own folder of photos: the supplier papers' (a draft's first photo is its paper) */
    private function files(): Chat_files
    {
        return new Chat_files((defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : sys_get_temp_dir() . '/rpos-papers') . '/supplier_papers');
    }

    /** the owner / admin hear of a draft waiting too long (lib/Draft_store::notify_overdue); never in the way of the page */
    private function lazy_notices(): void
    {
        try {
            $this->store->notify_overdue($this->now(), static fn (int $id): string => rpos_url('receiving_drafts/show/' . $id));
        } catch (\Throwable $e) {
            error_log('radiance-pos receiving_drafts: the overdue notices were not sent: ' . $e->getMessage());
        }
    }

    private function draft_or_404(): array
    {
        $draft = $this->store->draft($this->url_id() ?? 0);
        if ($draft === null) {
            http_response_code(404);
            $this->page('refused', Lang::line('rpos_drafts_title'), ['message' => Lang::line('rpos_drafts_not_found')]);
            exit;
        }

        return $draft;
    }

    /** a write to a draft that can still be changed, by someone who receives at its branch */
    private function editable_or_refuse(): array
    {
        $this->open(true);
        $draft = $this->draft_or_404();
        if (!Draft_rules::editable($draft)) {
            $this->flash('warning', Lang::line('rpos_drafts_refused_not_draft'));
            $this->go(rpos_url('receiving_drafts/show/' . (int) $draft['draft_id']));
            exit;
        }
        if (!$this->can_edit($draft)) {
            $this->refuse(403, Lang::line('rpos_drafts_refused_branch'));
        }

        return $draft;
    }

    /**
     * Whoever may receive at the draft's branch, or the owner / admin, changes a draft; a DR being attached to a
     * receiving (#205), whoever may attach one to it (Dr_links::may_attach)
     */
    private function can_edit(array $draft): bool
    {
        if (!Draft_rules::editable($draft)) {
            return false;
        }
        if ((int) ($draft['attach_to'] ?? 0) > 0) {
            $receiving = $this->links->receiving((int) $draft['attach_to']);

            return $receiving !== null && $this->links->may_attach($this->me, $receiving, new DateTimeImmutable('now'));
        }

        return isset($this->store->locations($this->me)[(int) $draft['location_id']]) || Grants::has_module($this->db, $this->me, 'config');
    }

    /** the receiving a DR is attached to (#205), else the not-found page */
    private function receiving_or_404(int $receiving_id): array
    {
        $receiving = $this->links->receiving($receiving_id);
        if ($receiving === null) {
            http_response_code(404);
            $this->page('refused', Lang::line('rpos_drafts_title'), ['message' => Lang::line('rpos_drafts_attach_no_receiving')]);
            exit;
        }

        return $receiving;
    }

    /** only whoever may attach a DR to this receiving (#205): else refused, saying who can */
    private function attacher_or_refuse(array $receiving): void
    {
        if (!$this->links->may_attach($this->me, $receiving, new DateTimeImmutable('now'))) {
            $this->refuse(403, Lang::line('rpos_drafts_attach_refused', 'RECV ' . (int) $receiving['receiving_id'], (string) Draft_rules::ATTACH_OWN_HOURS));
        }
    }

    private function can_approve(): bool
    {
        return Grants::has($this->db, $this->me, 'receivings_approve');
    }

    private function approver_or_refuse(): void
    {
        if (!$this->can_approve()) {
            $this->refuse(403, \Radiance\Refusal::no_permission(Lang::line('rpos_drafts_approve_permission'), $this->db, $this->me));
        }
    }

    /**
     * Every request: signed in with the receivings grant, on the shop's SQLite file; a write is a POST, never while
     * the shop is linked to Radiance Store. $fragment: answered as a bare piece of a page (the badge, the picker).
     */
    private function open(bool $write = false, bool $fragment = false): void
    {
        $this->db = new Db();
        $this->me = (int) ($_SESSION['rpos_person_id'] ?? 0);
        foreach (['common', 'receivings', 'rpos_receivings', 'rpos_drafts', 'rpos_papers', 'suppliers', 'error'] as $file) {
            Lang::load($file);
        }
        if ($this->me <= 0 || !Grants::has_module($this->db, $this->me, 'receivings')) {
            if ($fragment) {
                http_response_code(403);
                exit;
            }
            $this->refuse(403, \Radiance\Refusal::no_permission(Lang::line('module_receivings'), $this->db, $this->me));
        }
        if ($this->db->driver() !== 'sqlite') {
            $this->refuse(503, Lang::line('rpos_receivings_needs_sqlite'));
        }
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if ($write && Guard::linked()) {
            Lang::load('rpos_radiance');
            $this->refuse(403, Lang::line('rpos_radiance_linked_receivings'));
        }
        $this->store = new Draft_store($this->db);
        $this->links = new Dr_links($this->db);
    }

    private function page(string $view, string $title, array $data): void
    {
        $flash = $_SESSION[self::FLASH] ?? null;
        unset($_SESSION[self::FLASH]);
        $this->templates->radiance($data + [
            'title' => $title,
            'view_module' => 'receiving_drafts',
            'view_file' => $view,
            'menu_module' => 'receivings',
            'flash' => is_array($flash) ? $flash : null,
        ]);
    }

    private function refuse(int $code, string $message): never
    {
        http_response_code($code);
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            header('HX-Reswap: none');
            header('HX-Trigger: ' . json_encode(['rpos-toast' => ['type' => 'danger', 'message' => $message]], JSON_HEX_TAG | JSON_HEX_AMP));
            exit;
        }
        $this->page('refused', Lang::line('rpos_drafts_title'), ['message' => $message]);
        exit;
    }

    private function flash(string $type, string $message): void
    {
        $_SESSION[self::FLASH] = [$type, $message];
    }

    private function go(string $url): void
    {
        if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
            header('HX-Redirect: ' . $url);
            http_response_code(204);

            return;
        }
        redirect($url);
    }

    private function step_url(int $draft_id, string $step): string
    {
        return self::step_link($draft_id, $step);
    }

    /** the id in receiving_drafts/<method>/{id} (Trongate keeps the query string on the last segment) */
    private function url_id(): ?int
    {
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];

        return ctype_digit($segment) && (int) $segment > 0 ? (int) $segment : null;
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }
}
