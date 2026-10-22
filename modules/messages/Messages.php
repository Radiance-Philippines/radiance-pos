<?php
require_once __DIR__ . '/lib/Sms_lib.php';

/**
 * Messages (RadOSPOS controllers/Messages.php, views/messages/*; upstream OSPOS's): the Send SMS page, and the SMS
 * form the people lists' phone icon opens (modules/people: Customers, Suppliers, Employees). Everything needs the
 * "messages" grant (Secure_Controller('messages')); sending is a POST (modules/guard checks its CSRF token).
 * Sms_lib explains what "sending" does: as in RadOSPOS, no gateway is called (see there; RPOS_SMS_CAPTURE captures).
 *
 *   GET  messages                    the Send SMS page (phone numbers, comma-separated for several; the message)
 *   POST messages/send               send it: a toast "Message successfully sent to: <phone>" or "unsuccessfully"
 *   GET  messages/view/{person_id}   the SMS form for one person (first / last name, their phone, the shop's
 *                                    saved message msg_msg), into the slide-over dialog
 *   POST messages/send_form/{id}     send it: the dialog closes with the toast
 *
 * As RadOSPOS: the page checks nothing before sending (Sms_lib refuses an empty phone or message); the form needs a
 * phone made of digits (jQuery validate's "number") and a message, here checked on the server.
 */
class Messages extends Trongate
{
    private ?Db $db = null;
    private int $person_id = 0;

    public function index(): void
    {
        $this->open();
        $this->templates->radiance([
            'title' => \Radiance\Lang::line('module_messages'),
            'view_module' => 'messages',
            'view_file' => 'sms',
        ]);
    }

    /** POST: the page's send (Messages::send) */
    public function send(): void
    {
        $this->open(true);
        $phone = self::text($_POST, 'phone');
        $sent = $this->sms()->send($phone, self::text($_POST, 'message'));
        $this->trigger(['rpos-toast' => [
            'type' => $sent ? 'success' : 'danger',
            'message' => \Radiance\Lang::line($sent ? 'messages_successfully_sent' : 'messages_unsuccessfully_sent') . ' ' . $phone,
        ]]);
        header('HX-Reswap: none');
    }

    /** messages/view/{person_id}: the SMS form; Trongate's own view() is still there for a call with a view name */
    public function view(string $view = '', array $data = [], ?bool $return_as_str = null): ?string
    {
        if ($view !== '') {
            return parent::view($view, $data, $return_as_str);
        }
        $this->open();
        $id = $this->segment_id();
        echo $this->form($id, $this->person($id), null, []);

        return null;
    }

    /** POST: the form's send (Messages::send_form): the dialog closes with the toast, as there */
    public function send_form(): void
    {
        $this->open(true);
        $id = $this->segment_id();
        $phone = self::text($_POST, 'phone');
        $message = self::text($_POST, 'message');
        $errors = [];
        if (trim($phone) === '') {
            $errors['phone'] = 'messages_phone_number_required';
        } elseif (!preg_match('/^(?:-?\d+|-?\d{1,3}(?:,\d{3})+)?(?:\.\d+)?$/', $phone)) {
            $errors['phone'] = 'rpos_home_sms_phone_number';
        }
        if (trim($message) === '') {
            $errors['message'] = 'messages_message_required';
        }
        if ($errors !== []) {
            echo $this->form($id, $this->person($id), $_POST, $errors);

            return;
        }
        $sent = $this->sms()->send($phone, $message);
        $this->trigger([
            'rpos-toast' => ['type' => $sent ? 'success' : 'danger', 'message' => \Radiance\Lang::line($sent ? 'messages_successfully_sent' : 'messages_unsuccessfully_sent') . ' ' . $phone],
            'rpos-dialog-close' => true,
        ]);
        header('HX-Reswap: none');
    }

    // ------------------------------------------------------------------ plumbing

    /** Person::get_info: the person's names and phone (any person: customer, supplier, employee); blank when none */
    private function person(?int $id): array
    {
        $row = $id !== null ? $this->db()->row('SELECT person_id, first_name, last_name, phone_number FROM {people} WHERE person_id = :id', ['id' => $id]) : null;

        return $row ?? ['person_id' => '', 'first_name' => '', 'last_name' => '', 'phone_number' => ''];
    }

    /** The SMS form (views/messages/form_sms.php); $posted what was sent back when there is something to fix */
    private function form(?int $id, array $person, ?array $posted, array $errors): string
    {
        return $this->render('form_sms', [
            'person_id' => $id,
            'person' => $person,
            'phone' => $posted !== null ? self::text($posted, 'phone') : (string) $person['phone_number'],
            'message' => $posted !== null ? self::text($posted, 'message') : \Radiance\AppConfig::get('msg_msg'),
            'errors' => $errors,
        ]);
    }

    /** Every request: the wording, the "messages" grant, POST for a write */
    private function open(bool $write = false): void
    {
        foreach (['messages', 'error', 'rpos_home'] as $file) {
            \Radiance\Lang::load($file);
        }
        $this->person_id = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if (!\Radiance\Grants::has_module($this->db(), $this->person_id, 'messages')) {
            http_response_code(403);
            $message = \Radiance\Lang::line('error_no_permission_module') . ' ' . \Radiance\Lang::line('module_messages');
            if (!empty($_SERVER['HTTP_HX_REQUEST'])) {
                $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => $message]]);
                header('HX-Reswap: none');
            } else {
                header('Content-Type: text/plain; charset=utf-8');
                echo $message;
            }
            exit;
        }
    }

    private function sms(): Sms_lib
    {
        return Sms_lib::for_shop();
    }

    /** A posted text field as typed; an array or a missing field is '' */
    private static function text(array $post, string $field): string
    {
        return is_string($post[$field] ?? null) ? $post[$field] : '';
    }

    /** The id in messages/<method>/{id} (Trongate keeps the query string on the last segment) */
    private function segment_id(): ?int
    {
        $segment = explode('?', (string) (SEGMENTS[3] ?? ''))[0];

        return ctype_digit($segment) && (int) $segment > 0 ? (int) $segment : null;
    }

    private function db(): Db
    {
        return $this->db ??= new Db();
    }

    /** HTMX events (HX-Trigger), plain ASCII JSON (a header is read as Latin-1) */
    private function trigger(array $events): void
    {
        header('HX-Trigger: ' . json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP));
    }

    private function render(string $view, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require __DIR__ . '/views/' . $view . '.php';

        return (string) ob_get_clean();
    }
}
