<?php
require_once __DIR__ . '/lib/Chat_store.php';
require_once __DIR__ . '/lib/Chat_files.php';
require_once __DIR__ . '/lib/Chat_mentions.php';
require_once __DIR__ . '/lib/Chat_presence.php';

/**
 * Staff chat (owner, 2026-10-23: scope "Notice Board live + staff chat"; #32), opened from the top bar's Chat button
 * in the slide-over dialog: the person's conversations on the left (their branches' channels, then their direct
 * ones), the open one on the right (on a phone one after the other). Every signed-in employee has it, as the top
 * bar's Notice; who may read or write a conversation is checked on the server every time (Chat_store).
 *
 *   GET  chat                       the dialog: the list, and the conversation ?open=b<location>|d<person> if given
 *   GET  chat/list                  the list again (a live message, a read elsewhere)
 *   GET  chat/open_thread/{b12|d5|t9}  a branch's channel or the direct conversation with a person (made the first
 *                                  time), or a conversation by its id (a live message's toast)
 *   GET  chat/messages/{thread}     the messages after ?after= (a live message), then read up to the last
 *   GET  chat/earlier/{thread}      the page before ?before=
 *   POST chat/send/{thread}         send body, files[] (Chat_files: known safe types only), mentions[] (records) and people[]
 *                                  (co-workers after "@", #69); answers the new messages
 *   GET  chat/file/{id}             a picture or file of a conversation of the person's (?thumb=1: a picture's small copy)
 *   GET  chat/preview/{id}          the page that draws a document of one of them in the chat's preview (#125)
 *   GET  chat/mention?q=            what "#<q>" finds (JSON): items, sales, receivings the person may open (Chat_mentions)
 *   POST chat/read_thread/{thread}  read up to message_id (the conversation is on screen)
 *   GET  chat/share?ref=item:12     Share in chat (#62): the record's card, the person's branches and people, a note
 *   POST chat/share_send            post the card (and the note) to the chosen conversation, made the first time
 *   GET  chat/person/{id}           a co-worker's card (#73), for people with Employees or Reports: their branches,
 *                                  their sales today (Reports; a co-worker's only with the shop's sales, #96), Send message
 *   POST chat/presence              the browser's heartbeat while a POS page is in front of the person (#105,
 *                                  Chat_presence); want=1 (the chat is open): who they may see online, as JSON
 * The live event of a message (core/Events "chat") goes to the conversation's people with their own badge numbers;
 * reading sends "badge" to the reader, so their other tabs and devices drop the count too. Every list, header, "@" list
 * and card shows who is online (#105: the green dot, "Active 5 min ago"), as Chat_presence::visible lets the person see.
 */
class Chat extends Trongate
{
    private ?Db $db = null;
    private int $me = 0;
    private ?array $can = null;
    private ?array $presence = null;

    public function index(): void
    {
        $this->open();
        $store = $this->store();
        $open = is_string($_GET['open'] ?? null) ? $_GET['open'] : '';
        $thread = $open !== '' ? $this->thread_for_key($open) : null;
        $people = $store->people($this->me);
        echo $this->render('chat', [
            'list' => $store->list($this->me),
            'people' => $people,
            'presence' => $this->presence_of($people),
            'thread_html' => $thread !== null ? $this->thread_html($thread) : '',
            'open_key' => $thread !== null ? $this->key($thread) : '',
        ]);
    }

    public function list(): void
    {
        $this->open();
        $store = $this->store();
        $people = $store->people($this->me);
        echo $this->render('list', ['list' => $store->list($this->me), 'people' => $people, 'presence' => $this->presence_of($people), 'open_key' => is_string($_GET['open'] ?? null) ? $_GET['open'] : '']);
    }

    public function open_thread(): void
    {
        $this->open();
        $thread = $this->thread_for_key((string) (SEGMENTS[3] ?? ''));
        if ($thread === null) {
            $this->refuse('rpos_chat_not_member');
        }
        echo $this->thread_html($thread);
    }

    public function messages(): void
    {
        $this->open();
        $thread = $this->member_thread();
        $after = max(0, (int) ($_GET['after'] ?? 0));
        $messages = $this->store()->messages((int) $thread['thread_id'], null, $after);
        $this->read($thread, $messages);
        echo $this->render('messages', ['messages' => $messages, 'thread' => $thread, 'me' => $this->me, 'can' => $this->can(), 'previous' => $this->store()->one_before((int) $thread['thread_id'], $after + 1)]);
    }

    public function earlier(): void
    {
        $this->open();
        $thread = $this->member_thread();
        $before = max(1, (int) ($_GET['before'] ?? 0));
        $messages = $this->store()->messages((int) $thread['thread_id'], $before, null);
        echo $this->render('earlier', ['messages' => $messages, 'thread' => $thread, 'me' => $this->me, 'can' => $this->can(),
            'more' => $messages !== [] && $this->store()->has_before((int) $thread['thread_id'], $messages[0]['message_id'])]);
    }

    public function send(): void
    {
        $this->open(true);
        $thread = $this->member_thread();
        $now = date('Y-m-d H:i:s');
        $mentions = (new Chat_mentions($this->db()))->resolve(array_values(array_filter((array) ($_POST['mentions'] ?? []), 'is_string')), $this->can());
        if (is_string($mentions)) {
            $this->refuse($mentions);
        }
        // every file checked and kept first; one refused refuses the message (nothing of it is kept)
        $uploads = self::uploads($_FILES['files'] ?? null);
        // the demo shop takes no file (#169, core/Demo)
        if ($uploads !== [] && \Radiance\Demo::on()) {
            \Radiance\Lang::load('rpos_demo');
            $this->refuse('rpos_demo_no_upload');
        }
        if (count($uploads) > Chat_files::MAX_FILES) {
            $this->refuse('rpos_chat_file_count', (string) Chat_files::MAX_FILES);
        }
        $files = $this->files();
        $kept = [];
        foreach ($uploads as $u) {
            $one = $files->keep($u['tmp_name'], $u['name'], $u['size'], $u['error'], $now);
            if (is_string($one)) {
                $files->remove($kept);
                $this->refuse($one, $one === 'rpos_chat_file_too_big' ? '10 MB' : Chat_files::display_name($u['name']));
            }
            $kept[] = $one;
        }
        try {
            // the people picked after "@" (#69): Chat_store keeps those of this conversation the text names; 0 is
            // "@everyone" (Chat_store::EVERYONE), anything else that is not a number is dropped
            $people = array_values(array_filter(array_map(static fn ($v): int => is_string($v) && ctype_digit($v) ? (int) $v : -1, (array) ($_POST['people'] ?? [])), static fn (int $id): bool => $id >= 0));
            $result = $this->store()->send($thread, $this->me, is_string($_POST['body'] ?? null) ? $_POST['body'] : '', $now, $kept, $mentions, array_slice($people, 0, Chat_store::MAX_PEOPLE * 2));
        } catch (Throwable $e) {
            $files->remove($kept);
            throw $e;
        }
        if (is_string($result)) {
            $files->remove($kept);
            if ($result === 'empty') {
                http_response_code(204);
                exit;
            }
            $this->refuse($result === 'too_long' ? 'rpos_chat_too_long' : 'rpos_chat_not_member', $result === 'too_long' ? (string) Chat_store::MAX_LENGTH : '');
        }
        $after = max(0, (int) ($_POST['after'] ?? 0));
        $messages = $this->store()->messages((int) $thread['thread_id'], null, $after);
        $this->trigger(['rpos-chat-sent' => ['thread_id' => (int) $thread['thread_id']]]);
        echo $this->render('messages', ['messages' => $messages, 'thread' => $thread, 'me' => $this->me, 'can' => $this->can(), 'previous' => $this->store()->one_before((int) $thread['thread_id'], $after + 1)]);
    }

    /**
     * GET chat/share?ref=<kind>:<id>: Share in chat (owner, 2026-10-24: "add share button to entities -> share in
     * internal chat only.", #62), from an item, a sale's receipt or a receiving's receipt. Only what the person may
     * mention (Chat_mentions: their module, receivings not in linked mode, and the record is there).
     */
    public function share(): void
    {
        $this->open();
        $ref = is_string($_GET['ref'] ?? null) ? $_GET['ref'] : '';
        $mentions = (new Chat_mentions($this->db()))->resolve([$ref], $this->can());
        if (is_string($mentions) || $mentions === []) {
            $this->refuse('rpos_chat_mention_refused');
        }
        $store = $this->store();
        echo $this->render('share', ['ref' => $ref, 'card' => $mentions[0], 'list' => $store->list($this->me), 'people' => $store->people($this->me)]);
    }

    /** POST chat/share_send: ref, to (b<location> | d<person>), body (the note, may be empty) */
    public function share_send(): void
    {
        $this->open(true);
        $mentions = (new Chat_mentions($this->db()))->resolve([is_string($_POST['ref'] ?? null) ? $_POST['ref'] : ''], $this->can());
        if (is_string($mentions) || $mentions === []) {
            $this->refuse('rpos_chat_mention_refused');
        }
        $to = is_string($_POST['to'] ?? null) ? $_POST['to'] : '';
        if (preg_match('/^[bd]\d{1,10}$/', $to) !== 1) {
            $this->refuse('rpos_chat_share_pick');
        }
        $thread = $this->thread_for_key($to);
        if ($thread === null) {
            $this->refuse('rpos_chat_not_member');
        }
        $result = $this->store()->send($thread, $this->me, is_string($_POST['body'] ?? null) ? $_POST['body'] : '', date('Y-m-d H:i:s'), [], $mentions);
        if (is_string($result)) {
            $this->refuse($result === 'too_long' ? 'rpos_chat_too_long' : 'rpos_chat_not_member', $result === 'too_long' ? (string) Chat_store::MAX_LENGTH : '');
        }
        $this->trigger([
            'rpos-dialog-close' => true,
            'rpos-toast' => ['type' => 'success', 'message' => \Radiance\Lang::line('rpos_chat_shared', $this->store()->title($thread, $this->me))],
        ]);
        header('HX-Reswap: none');
    }

    /**
     * GET chat/person/{id}: a co-worker's card, shown when their name is hovered (owner, 2026-10-25: "if admin / have
     * permission hover user can pop up name and sales today and send message", #73). Only for people with Employees or
     * Reports (else 403, and the page shows no card); sales today (as Home's "My sales today" counts them) only with
     * Reports, and on a co-worker's card only with "See the whole shop's sales" (#96: else one's own card only); Send
     * message opens the direct conversation.
     */
    public function person(): void
    {
        $this->open();
        $db = $this->db();
        $people = \Radiance\Grants::has_module($db, $this->me, 'employees');
        $reports = \Radiance\Grants::has_module($db, $this->me, 'reports');
        if (!$people && !$reports) {
            http_response_code(403);
            exit;
        }
        $id = (int) explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $row = $db->row('SELECT p.person_id, p.first_name, p.last_name FROM {people} p JOIN {employees} e ON e.person_id = p.person_id WHERE p.person_id = :id AND e.deleted = 0', ['id' => $id]);
        // Radiance support has no card (#124, core/Support): it is not one of the shop's people
        if ($row === null || \Radiance\Support::is($db, $id)) {
            http_response_code(404);
            exit;
        }
        $sales = null;
        // #96: someone else's sales only for who may see the whole shop's sales; one's own card always has them
        if ($reports && \Radiance\Grants::sees_sales_of($db, $this->me, $id)) {
            require_once dirname(__DIR__) . '/home/lib/Home_remittance.php';
            $today = date('Y-m-d');
            $remittance = new Home_remittance($db);
            $sales = [
                'total' => array_sum(array_column($remittance->branches($id, $today, $today, (int) \Radiance\AppConfig::get('currency_decimals', '2')), 'sale_price')),
                'count' => count(array_unique(array_column($remittance->sales($id, $today, $today), 'sale_id'))),
            ];
        }
        header('Cache-Control: private, max-age=60');
        echo $this->render('person', [
            // Certified Radiance (#162): the badges they earned
            'certified' => array_keys(\Radiance\Certification::certificates($db, $id)),
            // Refer & earn (#171): their Referrer badge, if any
            'referrer' => \Radiance\Referrals::level_of($id),
            'person' => ['id' => $id, 'name' => trim($row['first_name'] . ' ' . $row['last_name'])],
            'branches' => array_values($this->store()->locations($id)),
            'sales' => $sales,
            'me' => $this->me,
            // online, active, last seen (#105): as the chat lets this person see them
            'presence' => $this->presence_of()[$id] ?? null,
        ]);
    }

    /**
     * POST chat/presence: the heartbeat of a POS page in front of the person (public/js/rpos-presence.js, #105). Their
     * row moves on at most once a minute (Chat_presence::touch); with want=1 (the chat is open) the answer is who they
     * may see online, {"people": {"<id>": ["on" | "away" | "seen", "<words>"]}}, so the dots and words follow without a
     * reload. It never waits for anyone: the session is let go at once and left as it was (a heartbeat does not keep a
     * sign-in alive, nor holds up the person's other requests), and a shop file busy saving a sale skips this beat
     * (200 ms at most; the next one writes). Shops with live updates off: 204, nothing written.
     */
    public function presence(): void
    {
        $this->me = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if ($this->me <= 0) {
            http_response_code(401);
            exit;
        }
        header('Cache-Control: no-store');
        if (!Chat_presence::enabled()) {
            http_response_code(204);
            exit;
        }
        $db = $this->db();
        if ($db->driver() === 'sqlite') {
            $db->pdo()->exec('PRAGMA busy_timeout = 200');
        }
        $now = date('Y-m-d H:i:s');
        (new Chat_presence($db))->touch($this->me, $now);
        if (empty($_POST['want'])) {
            http_response_code(204);
            exit;
        }
        \Radiance\Lang::load('rpos_chat');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['people' => (object) Chat_presence::wire($this->presence_of(null, $now))], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        exit;
    }

    /** GET chat/mention?q=: what "#<q>" finds, as JSON for the box's list */
    public function mention(): void
    {
        $this->open();
        $q = is_string($_GET['q'] ?? null) ? mb_substr($_GET['q'], 0, 60) : '';
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['results' => (new Chat_mentions($this->db()))->search($q, $this->can())], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        exit;
    }

    /** chat/file/{id}: a kept picture or file, only to the people of its conversation */
    public function file(): void
    {
        $this->open();
        $file = $this->member_file();
        $thumb = !empty($_GET['thumb']) && $file['thumb'] !== null;
        $path = $this->files()->absolute((string) ($thumb ? $file['thumb'] : $file['path']));
        if ($path === null) {
            http_response_code(404);
            exit;
        }
        // shown in the page: pictures, PDF, TXT; everything else is a download. Nothing served runs as a page.
        $inline = $file['kind'] === 'image' || in_array($file['mime'], ['application/pdf', 'text/plain'], true);
        $name = (string) $file['name'];
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $file['mime'] . (str_starts_with((string) $file['mime'], 'text/') ? '; charset=utf-8' : ''));
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._ -]/', '_', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        if ($file['kind'] === 'image' || $file['mime'] === 'text/plain') {
            header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        }
        readfile($path);
        exit;
    }

    /**
     * chat/preview/{id}: the page that draws a document in the chat's preview (owner, 2026-10-27: "this is download only
     * no preview"; #125), only to the people of its conversation. It is the frame's page only: rpos-chat.js fetches the
     * file (chat/file) and hands it over, so the page asks for nothing itself. Its own origin (sandbox), so a document
     * drawn in it never reaches the POS page, its session or its cookies; only its own scripts run (nonce), nothing is
     * fetched (no connect-src), pictures and fonts only from the file itself (data:, blob:), framed by the POS only.
     */
    public function preview(): void
    {
        $this->open();
        $file = $this->member_file();
        $preview = Chat_files::preview($file);
        if ($preview === null) {
            http_response_code(404);
            exit;
        }
        $nonce = base64_encode(random_bytes(16));
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: sandbox allow-scripts allow-modals; default-src 'none'; script-src 'nonce-" . $nonce . "'; style-src 'unsafe-inline'; img-src data: blob:; font-src data: blob:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
        $kind = $preview[0];
        $libs = $preview[1];
        $name = (string) $file['name'];
        require __DIR__ . '/views/preview.php';
        exit;
    }

    /** The kept file of the address (chat/file/{id}, chat/preview/{id}) if the person is of its conversation; else 404 */
    private function member_file(): array
    {
        $id = explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $file = ctype_digit($id) ? $this->store()->file((int) $id) : null;
        $thread = $file !== null ? $this->store()->thread((int) $file['thread_id']) : null;
        if ($file === null || $thread === null || !$this->store()->is_member($thread, $this->me)) {
            http_response_code(404);
            exit;
        }

        return $file;
    }

    public function read_thread(): void
    {
        $this->open(true);
        $thread = $this->member_thread();
        $id = max(0, (int) ($_POST['message_id'] ?? 0));
        $last = (int) $thread['last_message_id'];
        if ($id > 0 && $this->store()->read_up_to((int) $thread['thread_id'], $this->me, min($id, $last))) {
            \Radiance\Events::emit_with_badges($this->db(), [$this->me], 'badge', ['thread_id' => (int) $thread['thread_id']], date('Y-m-d H:i:s'));
        }
        http_response_code(204);
        exit;
    }

    // ------------------------------------------------------------------ the conversation pane

    private function thread_html(array $thread): string
    {
        $store = $this->store();
        $messages = $store->messages((int) $thread['thread_id']);
        $this->read($thread, $messages);
        $members = $store->members($thread);

        return $this->render('thread', [
            'thread' => $thread,
            'title' => $store->title($thread, $this->me),
            'count' => $thread['kind'] === 'location' ? count($members) : 2,
            'members' => $members,
            'presence' => $this->presence_of(),
            'messages' => $messages,
            'more' => $messages !== [] && $store->has_before((int) $thread['thread_id'], $messages[0]['message_id']),
            'me' => $this->me,
            'can' => $this->can(),
            'key' => $this->key($thread),
            'mentionable' => $store->mentionable($thread, $this->me),
        ]);
    }

    /** The messages are on screen: read up to the last one, and the reader's other tabs and devices hear of it */
    private function read(array $thread, array $messages): void
    {
        // Radiance support viewing the shop as this person (#130) reads nothing for them
        if ($messages === [] || \Radiance\Support::viewing() > 0) {
            return;
        }
        $last = end($messages)['message_id'];
        if ($this->store()->read_up_to((int) $thread['thread_id'], $this->me, $last)) {
            \Radiance\Events::emit_with_badges($this->db(), [$this->me], 'badge', ['thread_id' => (int) $thread['thread_id']], date('Y-m-d H:i:s'));
            // this tab at once (the others through the stream)
            $this->trigger(['rpos-badges' => \Radiance\Badges::counts($this->db(), $this->me)]);
        }
    }

    /** b<location> or d<person> (made the first time), or t<thread>: the conversation, or null when it is not the person's */
    private function thread_for_key(string $key): ?array
    {
        $key = explode('?', $key)[0];
        if (!preg_match('/^([bdt])(\d{1,10})$/', $key, $m)) {
            return null;
        }
        $now = date('Y-m-d H:i:s');
        if ($m[1] === 't') {
            // a conversation by its id (a live message's toast): only when it is the person's
            $thread = $this->store()->thread((int) $m[2]);

            return $thread !== null && $this->store()->is_member($thread, $this->me) ? $thread : null;
        }

        return $m[1] === 'b' ? $this->store()->branch($this->me, (int) $m[2], $now) : $this->store()->direct($this->me, (int) $m[2], $now);
    }

    private function key(array $thread): string
    {
        if ($thread['kind'] === 'location') {
            return 'b' . (int) $thread['location_id'];
        }

        return 'd' . ((int) $thread['person_low'] === $this->me ? (int) $thread['person_high'] : (int) $thread['person_low']);
    }

    /** chat/<action>/{thread}: the conversation when the person is in it, else refused */
    private function member_thread(): array
    {
        $id = explode('?', (string) (SEGMENTS[3] ?? ''))[0];
        $thread = ctype_digit($id) ? $this->store()->thread((int) $id) : null;
        if ($thread === null || !$this->store()->is_member($thread, $this->me)) {
            $this->refuse('rpos_chat_not_member');
        }

        return $thread;
    }

    // ------------------------------------------------------------------ plumbing

    private function open(bool $write = false): void
    {
        foreach (['rpos_chat', 'common'] as $file) {
            \Radiance\Lang::load($file);
        }
        $this->me = (int) ($_SESSION['rpos_person_id'] ?? 0);
        if ($write && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            exit;
        }
        if ($this->me <= 0) {
            http_response_code(401);
            exit;
        }
    }

    /** A refusal as a toast (HX-Trigger), the request's target left as it is */
    private function refuse(string $key, string $arg = ''): never
    {
        http_response_code(403);
        header('HX-Reswap: none');
        $this->trigger(['rpos-toast' => ['type' => 'danger', 'message' => \Radiance\Lang::line($key, $arg)]]);
        exit;
    }

    /**
     * $_FILES['files'] as a list (PHP gives each field as its own array)
     * @return list<array{name: string, tmp_name: string, size: int, error: int}>
     */
    private static function uploads(mixed $field): array
    {
        if (!is_array($field) || !isset($field['name'])) {
            return [];
        }
        $out = [];
        foreach ((array) $field['name'] as $i => $name) {
            if ((int) ($field['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $out[] = ['name' => (string) $name, 'tmp_name' => (string) ($field['tmp_name'][$i] ?? ''), 'size' => (int) ($field['size'][$i] ?? 0), 'error' => (int) ($field['error'][$i] ?? UPLOAD_ERR_NO_FILE)];
        }

        return $out;
    }

    /** @return array{item: bool, sale: bool, receiving: bool} the kinds the person may mention and open */
    private function can(): array
    {
        return $this->can ??= (new Chat_mentions($this->db()))->can($this->me, Guard::linked());
    }

    /** The shop's chat_files folder (outside the website) */
    private function files(): Chat_files
    {
        return new Chat_files((defined('RPOS_TENANT_DIR') ? RPOS_TENANT_DIR : sys_get_temp_dir() . '/rpos-chat') . '/chat_files');
    }

    private function store(): Chat_store
    {
        return new Chat_store($this->db());
    }

    /**
     * Who the person may see online (#105, Chat_presence::visible), once per request
     * @param array<int, string>|null $people Chat_store::people($this->me), when already read
     * @return array<int, array{state: string, text: string}>
     */
    private function presence_of(?array $people = null, ?string $now = null): array
    {
        return $this->presence ??= (new Chat_presence($this->db()))->visible($this->me, $now ?? date('Y-m-d H:i:s'), $people);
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
