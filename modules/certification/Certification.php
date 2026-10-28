<?php
require_once dirname(__DIR__) . '/table/Table_list.php';

use Radiance\Lang;

/**
 * Certified Radiance Cashier / Inventory / Manager (#162, core/Certification): each role's tutorials watched to the end,
 * then its exam (10 questions, 8 to pass), then the badge and a certificate to print.
 *
 *   GET  certification                          the person's roles: each one's tutorials (watched or not), the exam
 *   POST certification/watched/<tutorial>       the player: this tutorial was watched to its end (204)
 *   GET  certification/exam/<role>              the exam: a new draw, or the one still open
 *   POST certification/submit/<attempt>         its answers: the score, the badge or when to try again
 *   GET  certification/certificate/<id>/<role>  the certificate to print: one's own, or anyone's for whoever may open
 *                                               Employees
 * Anyone signed in; Radiance support viewing the shop as someone sees only (no exam begins, nothing is marked).
 */
class Certification extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;

    public function index(): void
    {
        $this->open();
        $now = date('Y-m-d H:i:s');
        $roles = [];
        foreach (array_keys(\Radiance\Certification::roles($this->db, $this->person_id)) as $role) {
            $roles[$role] = \Radiance\Certification::status($this->db, $this->person_id, $role, $now);
        }
        $this->templates->radiance([
            'title' => Lang::line('rpos_cert_title'),
            'view_module' => 'certification',
            'view_file' => 'page',
            'roles' => $roles,
            'watched' => \Radiance\Certification::watched($this->db, $this->person_id),
            'person_id' => $this->person_id,
            'viewing' => \Radiance\Support::viewing() > 0,
            'flash' => $this->flash(),
        ]);
    }

    private function flash(): ?string
    {
        $flash = $_SESSION['rpos_cert_flash'] ?? null;
        unset($_SESSION['rpos_cert_flash']);

        return is_string($flash) ? $flash : null;
    }

    /** POST certification/watched/<tutorial>: from the player, once the video was played to its end */
    public function watched(): void
    {
        $this->open();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            exit;
        }
        $id = (string) (SEGMENTS[3] ?? '');
        if (\Radiance\Support::viewing() === 0 && \Radiance\Certification::ready($this->db) && in_array($id, \Radiance\Tutorials::for_person($this->db, $this->person_id), true)) {
            \Radiance\Certification::mark_watched($this->db, $this->person_id, $id, date('Y-m-d H:i:s'));
        }
        http_response_code(204);
    }

    /** GET certification/exam/<role>: the exam, when every tutorial of the role is watched and none failed within the hour */
    public function exam(): void
    {
        $this->open();
        $role = $this->role();
        $now = date('Y-m-d H:i:s');
        $status = \Radiance\Certification::status($this->db, $this->person_id, $role, $now);
        if ($status['open_attempt'] === null && (!$status['can_take'] || \Radiance\Support::viewing() > 0)) {
            $this->back(Lang::line($status['certified'] !== null ? 'rpos_cert_already' : ($status['next_try'] !== null ? 'rpos_cert_wait' : 'rpos_cert_watch_first')));
        }
        $attempt = $status['open_attempt'] ?? \Radiance\Certification::start($this->db, $this->person_id, $role, $now);
        [$row, $paper] = (array) \Radiance\Certification::attempt($this->db, $attempt);
        $this->templates->radiance([
            'title' => Lang::line('rpos_cert_exam_title', Lang::line('rpos_cert_role_' . $role)),
            'view_module' => 'certification',
            'view_file' => 'exam',
            'role' => $role,
            'attempt' => (int) $row['attempt_id'],
            'paper' => $paper,
            'lang' => \Radiance\Lang::code() === 'tl-PH' ? 'tl' : 'en',
        ]);
    }

    /** POST certification/submit/<attempt>: the answers scored once; the result */
    public function submit(): void
    {
        $this->open();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            exit;
        }
        $id = ctype_digit((string) (SEGMENTS[3] ?? '')) ? (int) SEGMENTS[3] : 0;
        $answers = is_array($_POST['answer'] ?? null) ? $_POST['answer'] : [];
        $attempt = \Radiance\Certification::attempt($this->db, $id);
        $result = \Radiance\Certification::finish($this->db, $this->person_id, $id, $answers, date('Y-m-d H:i:s'));
        if ($result === null || $attempt === null) {
            $this->back(Lang::line('rpos_cert_not_yours'));
        }
        [$row, $paper] = $attempt;
        [$score, $asked, $passed] = $result;
        // the tutorials to watch again: those of the questions answered wrong
        $again = [];
        foreach ($paper as [$q, $order]) {
            $shown = $answers[(string) $q['id']] ?? null;
            $right = is_scalar($shown) && ctype_digit((string) $shown) && isset($order[(int) $shown]) && $order[(int) $shown] === (int) $q['answer'];
            if (!$right) {
                $again[(string) $q['source']] = true;
            }
        }
        $this->templates->radiance([
            'title' => Lang::line('rpos_cert_result_title'),
            'view_module' => 'certification',
            'view_file' => 'result',
            'role' => (string) $row['role'],
            'score' => $score,
            'asked' => $asked,
            'passed' => $passed,
            'again' => array_keys($again),
            'next_try' => date('Y-m-d H:i:s', time() + \Radiance\Certification::RETAKE),
            'person_id' => $this->person_id,
        ]);
    }

    /** GET certification/certificate/<person>/<role>: the certificate, a page of its own to print */
    public function certificate(): void
    {
        $this->open();
        $person = ctype_digit((string) (SEGMENTS[3] ?? '')) ? (int) SEGMENTS[3] : 0;
        $role = (string) (SEGMENTS[4] ?? '');
        $may = $person === $this->person_id || \Radiance\Grants::has_module($this->db, $this->person_id, 'employees');
        $cert = $may ? (\Radiance\Certification::certificates($this->db, $person)[$role] ?? null) : null;
        if ($cert === null) {
            http_response_code(404);
            exit;
        }
        $name = $this->db->row('SELECT first_name, last_name FROM {people} WHERE person_id = :p', ['p' => $person]);
        header('Cache-Control: no-store');
        $data = [
            'name' => trim((string) ($name['first_name'] ?? '') . ' ' . (string) ($name['last_name'] ?? '')),
            'role' => $role,
            'earned' => (string) $cert['earned_at'],
            'shop' => \Radiance\AppConfig::get('company'),
            'number' => 'RPOS-' . strtoupper(substr($role, 0, 3)) . '-' . str_pad((string) $cert['attempt_id'], 5, '0', STR_PAD_LEFT),
        ];
        (static function (array $data): void {
            extract($data);
            require __DIR__ . '/views/certificate.php';
        })($data);
    }

    private function role(): string
    {
        $role = (string) (SEGMENTS[3] ?? '');
        if (!isset(\Radiance\Certification::ROLES[$role]) || !isset(\Radiance\Certification::roles($this->db, $this->person_id)[$role])) {
            http_response_code(404);
            exit;
        }

        return $role;
    }

    /** Back to the page, with Sinag saying why */
    private function back(string $message): never
    {
        $_SESSION['rpos_cert_flash'] = $message;
        header('Location: ' . rpos_url('certification'));
        exit;
    }

    private function open(): void
    {
        $this->db = new Db();
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        foreach (['rpos_cert', 'rpos_tutorials', 'common'] as $file) {
            Lang::load($file);
        }
        if ($this->person_id <= 0) {
            http_response_code(403);
            exit;
        }
    }
}
