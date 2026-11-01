<?php
require_once __DIR__ . '/lib/Paper_store.php';
require_once dirname(__DIR__) . '/chat/lib/Chat_files.php';
require_once dirname(__DIR__) . '/table/Table_list.php';

use Radiance\Lang;
use Radiance\Papers;

/**
 * The suppliers' papers (#140; owner, 2026-10-28: "dapat ba pag uploadin ko si owner ng mga receiving papers from
 * supplier???", dialog: both a delivery's DR / invoice and the monthly statement; the owner or an admin only; a
 * receiving stays optional but flagged). The owner files what the supplier handed over, a photo or the PDF with its
 * number, date and total; core/Papers matches each to the receivings, so a delivery that never reached the stock and
 * stock with no paper behind it show here and on the Investigation page.
 *
 *   GET  supplier_papers               the months' papers, matched or not, and the receivings no paper shows
 *   GET  supplier_papers/add           the form (in the dialog)
 *   POST supplier_papers/save          a paper kept: its file (Chat_files' checks), its words, a statement's lines
 *   POST supplier_papers/read          what a DR photo's OCR lines say (#144: read in the browser, pre-fill only)
 *   GET  supplier_papers/show/<id>     one paper: its file, its lines, the receivings it matched
 *   GET  supplier_papers/file/<id>     its file (a picture or a PDF in the page, a spreadsheet downloaded)
 *   POST supplier_papers/remove/<id>   marked removed
 *
 * Only for the shop's owner or an admin (Settings, the config module) and Radiance support, never while viewing as an
 * employee; anyone else gets a 404, as the NTE. Every write is a POST (CSRF checked by modules/guard).
 *
 * #205 (owner, 2026-11-01: "dapat ang DR ay hindi per supplier or sa supplier i-attach, dapat per receiving sya"): a
 * NEW paper is the supplier's monthly statement (Paper_store::NEW_KINDS). A DR goes on its receiving (Attach its DR,
 * modules/receiving_drafts); the DRs filed here before stay, readable and matched, and nothing is deleted.
 */
class Supplier_papers extends Trongate
{
    /** the DR reader's models and runtime, served once for every shop (#144, tools/ocr/README.md) */
    public const OCR_BASE = '/rpos-ocr/v6-tiny/';
    /** the files a paper may be: a photo of it, its PDF, a statement's spreadsheet */
    public const TYPES = ['jpg', 'jpeg', 'png', 'webp', 'pdf', 'xlsx', 'csv'];
    /** the months the list shows, this one included */
    public const MONTHS = [1, 3, 6, 12];
    public const SHOW = ['all', 'missing', 'received'];
    private const FLASH = 'rpos_papers_flash';

    private ?Db $db = null;
    private int $me = 0;

    public function index(): void
    {
        $this->open();
        $months = in_array((int) ($_GET['months'] ?? 3), self::MONTHS, true) ? (int) ($_GET['months'] ?? 3) : 3;
        $show = is_string($_GET['show'] ?? null) && in_array($_GET['show'], self::SHOW, true) ? $_GET['show'] : 'all';
        $from = date('Y-m-01', strtotime(date('Y-m-01') . ' -' . ($months - 1) . ' months'));
        $to = date('Y-m-t');
        $m = $this->store()->matching($from, $to);
        $flash = $_SESSION[self::FLASH] ?? null;
        unset($_SESSION[self::FLASH]);
        $this->page('page', Lang::line('rpos_papers_title'), [
            'months' => $months, 'show' => $show, 'from' => $from, 'to' => $to,
            'rows' => self::rows($m), 'm' => $m, 'flash' => is_array($flash) ? $flash : null,
        ]);
    }

    /**
     * GET supplier_papers/add: the form (a monthly statement). From a receiving (#159's ?receiving=<id>, an old page):
     * its DR goes on the receiving itself now (#205), so Attach its DR opens instead.
     */
    public function add(): void
    {
        $this->open();
        $receiving = is_string($_GET['receiving'] ?? null) && ctype_digit($_GET['receiving']) ? (int) $_GET['receiving'] : 0;
        if ($receiving > 0) {
            $this->go(rpos_url('receiving_drafts/attach/' . $receiving));

            return;
        }
        $this->view('form', ['in' => self::blank(), 'errors' => [], 'suppliers' => $this->store()->suppliers()]);
    }

    public function save(): void
    {
        $this->open(true);
        $in = self::input($_POST);
        $errors = [];
        $parsed = ['lines' => [], 'bad' => []];
        if ($in['kind'] === 'dr') {
            // #205: a DR is no longer filed here; it goes on its receiving
            $errors['kind'] = 'rpos_papers_error_dr_moved';
            $in['kind'] = 'statement';
        } elseif (!in_array($in['kind'], Paper_store::NEW_KINDS, true)) {
            $errors['kind'] = 'rpos_papers_error_kind';
        }
        $date = Papers::date($in['paper_date']);
        if ($date === null) {
            $errors['paper_date'] = 'rpos_papers_error_date';
        }
        $period_to = '';
        if ($in['kind'] === 'statement' && trim($in['period_to']) !== '') {
            $period_to = (string) Papers::date($in['period_to']);
            if ($period_to === '' || ($date !== null && $period_to < $date)) {
                $errors['period_to'] = 'rpos_papers_error_period';
            }
        }
        $total = trim($in['total']) === '' ? 0 : Papers::centavos($in['total']);
        if ($total === null) {
            $errors['total'] = 'rpos_papers_error_total';
        }
        if ($in['kind'] === 'dr' && Papers::ref_key($in['reference']) === '' && (int) $total <= 0 && !isset($errors['total'])) {
            $errors['reference'] = 'rpos_papers_error_dr';
        }
        if ($in['kind'] === 'statement') {
            $parsed = Papers::parse_lines($in['lines']);
            if ($parsed['bad'] !== []) {
                $errors['lines'] = 'rpos_papers_error_lines';
            }
        }
        $suppliers = $this->store()->suppliers();
        if ($in['supplier_id'] !== 0 && !in_array($in['supplier_id'], array_map('intval', array_column($suppliers, 'person_id')), true)) {
            $errors['supplier_id'] = 'rpos_papers_error_supplier';
        }
        $upload = $_FILES['paper_file'] ?? null;
        if (\Radiance\Demo::on()) {
            // the demo shop takes no file (#169, core/Demo)
            Lang::load('rpos_demo');
            $errors['paper_file'] = 'rpos_demo_no_upload';
        } elseif (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $errors['paper_file'] = 'rpos_papers_error_file';
        } elseif (!in_array(strtolower(pathinfo((string) $upload['name'], PATHINFO_EXTENSION)), self::TYPES, true)) {
            $errors['paper_file'] = 'rpos_papers_error_type';
        }
        $kept = null;
        if ($errors === [] && is_array($upload)) {
            $kept = $this->files()->keep((string) $upload['tmp_name'], (string) $upload['name'], (int) $upload['size'], (int) $upload['error'], date('Y-m-d H:i:s'));
            if (is_string($kept)) {
                $errors['paper_file'] = $kept === 'rpos_chat_file_too_big' ? 'rpos_papers_error_big' : 'rpos_papers_error_type';
                $kept = null;
            }
        }
        if ($errors !== [] || $kept === null) {
            $this->view('form', ['in' => $in, 'errors' => $errors, 'bad' => $parsed['bad'], 'suppliers' => $suppliers]);

            return;
        }
        $id = $this->store()->add([
            'kind' => $in['kind'], 'supplier_id' => $in['supplier_id'], 'reference' => mb_substr(trim($in['reference']), 0, 60),
            'paper_date' => (string) $date, 'period_to' => $period_to, 'total' => (int) $total, 'note' => mb_substr(trim($in['note']), 0, 500),
            'file' => ['path' => $kept['path'], 'name' => $kept['name'], 'mime' => $kept['mime'], 'size' => (int) $kept['size']],
            'added_by' => $this->me, 'added_at' => date('Y-m-d H:i:s'),
        ], $parsed['lines']);
        \Radiance\Activity::log($this->db, 'papers.added', 'rpos_supplier_papers', (string) $id, Lang::line('rpos_papers_kind_' . $in['kind']) . (trim($in['reference']) !== '' ? ' ' . trim($in['reference']) : '') . ' · ' . $date);
        $_SESSION[self::FLASH] = ['success', Lang::line('rpos_papers_saved')];
        $this->go(rpos_url('supplier_papers/show/' . $id));
    }

    /**
     * supplier_papers/read (POST, #144): the lines the browser's OCR read off a DR photo (public/js/rpos-papers-ocr.js)
     * -> what they say (core/Papers::read_dr) as JSON, for the form to fill in its empty fields. Nothing is kept.
     */
    public function read(): void
    {
        $this->open(true);
        $lines = is_array($_POST['lines'] ?? null) ? array_values(array_filter($_POST['lines'], 'is_string')) : [];
        $lines = array_map(static fn (string $l): string => mb_substr($l, 0, 300), array_slice($lines, 0, 200));
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(Papers::read_dr($lines, $this->store()->suppliers(), date('Y-m-d')), JSON_UNESCAPED_UNICODE);
    }

    public function show(): void
    {
        $this->open();
        $paper = $this->paper_or_404();
        $from = date('Y-m-01', strtotime((string) $paper['paper_date']));
        $to = date('Y-m-t', strtotime($paper['period_to'] !== '' ? (string) $paper['period_to'] : (string) $paper['paper_date']));
        $m = $this->store()->matching($from, $to);
        $flash = $_SESSION[self::FLASH] ?? null;
        unset($_SESSION[self::FLASH]);
        $this->page('show', Lang::line('rpos_papers_one'), ['paper' => $paper, 'lines' => $this->store()->lines((int) $paper['paper_id']), 'm' => $m, 'flash' => is_array($flash) ? $flash : null]);
    }

    public function file(): void
    {
        $this->open();
        $paper = $this->paper_or_404();
        $path = $this->files()->absolute((string) $paper['file']);
        if ($path === null) {
            http_response_code(404);
            exit;
        }
        $mime = (string) $paper['file_type'];
        $inline = str_starts_with($mime, 'image/') || $mime === 'application/pdf';
        $name = (string) $paper['file_name'];
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $mime . (str_starts_with($mime, 'text/') ? '; charset=utf-8' : ''));
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        if (str_starts_with($mime, 'image/')) {
            header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        }
        readfile($path);
        exit;
    }

    public function remove(): void
    {
        $this->open(true);
        $paper = $this->paper_or_404();
        $this->store()->remove((int) $paper['paper_id']);
        \Radiance\Activity::log($this->db, 'papers.removed', 'rpos_supplier_papers', (string) $paper['paper_id'], Lang::line('rpos_papers_kind_' . $paper['kind']) . (trim((string) $paper['reference']) !== '' ? ' ' . trim((string) $paper['reference']) : '') . ' · ' . $paper['paper_date']);
        $_SESSION[self::FLASH] = ['success', Lang::line('rpos_papers_removed')];
        $this->go(rpos_url('supplier_papers'));
    }

    // =========================================================================================================
    // What the views read
    // =========================================================================================================

    /**
     * One row per paper: how it was matched (a DR: number, amount, sum or none; a statement: its lines matched of all)
     * @return list<array{paper: array, status: string, receivings: list<int>, lines_n: int, lines_matched: int}>
     */
    public static function rows(array $m): array
    {
        $rows = [];
        foreach ($m['papers'] as $p) {
            $id = (int) $p['paper_id'];
            if ($p['kind'] === 'dr') {
                $hit = $m['items']['paper:' . $id] ?? ['how' => 'none', 'receivings' => []];
                $rows[] = ['paper' => $p, 'status' => $hit['how'] === 'none' ? 'missing' : 'received', 'how' => $hit['how'], 'receivings' => $hit['receivings'], 'lines_n' => 0, 'lines_matched' => 0];
                continue;
            }
            $lines = $m['lines'][$id] ?? [];
            $matched = 0;
            $receivings = [];
            foreach ($lines as $l) {
                $hit = $m['items']['line:' . (int) $l['line_id']] ?? ['how' => 'none', 'receivings' => []];
                if ($hit['how'] !== 'none') {
                    $matched++;
                    $receivings = array_merge($receivings, $hit['receivings']);
                }
            }
            $status = $lines === [] ? 'statement' : ($matched === count($lines) ? 'received' : 'missing');
            $rows[] = ['paper' => $p, 'status' => $status, 'how' => '', 'receivings' => $receivings, 'lines_n' => count($lines), 'lines_matched' => $matched];
        }

        return $rows;
    }

    /** centavos as the shop writes money */
    public static function money(int $centavos): string
    {
        return '₱' . number_format($centavos / 100, 2);
    }

    // =========================================================================================================
    // Plumbing
    // =========================================================================================================

    /** @return array<string, mixed> the form's fields as posted (strings, the supplier a number) */
    private static function input(array $post): array
    {
        $in = self::blank();
        foreach (['kind', 'reference', 'paper_date', 'period_to', 'total', 'lines', 'note'] as $k) {
            $in[$k] = is_string($post[$k] ?? null) ? (string) $post[$k] : $in[$k];
        }
        $in['supplier_id'] = ctype_digit((string) ($post['supplier_id'] ?? '')) ? (int) $post['supplier_id'] : 0;

        return $in;
    }

    private static function blank(): array
    {
        return ['kind' => 'statement', 'supplier_id' => 0, 'reference' => '', 'paper_date' => date('Y-m-d'), 'period_to' => '', 'total' => '', 'lines' => '', 'note' => ''];
    }

    private function paper_or_404(): array
    {
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $paper = ctype_digit($segment) && (int) $segment > 0 ? $this->store()->paper((int) $segment) : null;
        if ($paper === null) {
            http_response_code(404);
            exit;
        }

        return $paper;
    }

    private function page(string $view, string $title, array $data): void
    {
        $this->templates->radiance($data + [
            'title' => $title,
            'view_module' => 'supplier_papers',
            'view_file' => $view,
            'menu_module' => 'receivings',
            'dialog_html' => $this->table->dialog(),
        ]);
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

    private function store(): Paper_store
    {
        return new Paper_store($this->db);
    }

    /** the papers' files: the shop's own folder, outside the website, as the chat's */
    private function files(): Chat_files
    {
        return new Chat_files((defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : sys_get_temp_dir() . '/rpos-papers') . '/supplier_papers');
    }

    /** Every request: the owner or an admin (config) or Radiance support, never while viewing; a POST for a write */
    private function open(bool $write = false): void
    {
        $this->db = new Db();
        $this->me = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($this->me <= 0 || \Radiance\Support::viewing() > 0 || (!\Radiance\Support::signed_in($this->db) && !\Radiance\Grants::has_module($this->db, $this->me, 'config'))) {
            http_response_code(404);
            exit;
        }
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        foreach (['common', 'receivings', 'suppliers', 'rpos_papers'] as $file) {
            Lang::load($file);
        }
    }
}
