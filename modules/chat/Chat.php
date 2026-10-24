<?php
require_once __DIR__ . '/lib/Chat_store.php';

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
 *   POST chat/send/{thread}         send body; answers the new message (and the HTMX event that clears the box)
 *   POST chat/read_thread/{thread}  read up to message_id (the conversation is on screen)
 * The live event of a message (core/Events "chat") goes to the conversation's people with their own badge numbers;
 * reading sends "badge" to the reader, so their other tabs and devices drop the count too.
 */
class Chat extends Trongate
{
    private ?Db $db = null;
    private int $me = 0;

    public function index(): void
    {
        $this->open();
        $store = $this->store();
        $open = is_string($_GET['open'] ?? null) ? $_GET['open'] : '';
        $thread = $open !== '' ? $this->thread_for_key($open) : null;
        echo $this->render('chat', [
            'list' => $store->list($this->me),
            'people' => $store->people($this->me),
            'thread_html' => $thread !== null ? $this->thread_html($thread) : '',
            'open_key' => $thread !== null ? $this->key($thread) : '',
        ]);
    }

    public function list(): void
    {
        $this->open();
        $store = $this->store();
        echo $this->render('list', ['list' => $store->list($this->me), 'people' => $store->people($this->me), 'open_key' => is_string($_GET['open'] ?? null) ? $_GET['open'] : '']);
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
        echo $this->render('messages', ['messages' => $messages, 'thread' => $thread, 'me' => $this->me, 'previous' => $this->store()->one_before((int) $thread['thread_id'], $after + 1)]);
    }

    public function earlier(): void
    {
        $this->open();
        $thread = $this->member_thread();
        $before = max(1, (int) ($_GET['before'] ?? 0));
        $messages = $this->store()->messages((int) $thread['thread_id'], $before, null);
        echo $this->render('earlier', ['messages' => $messages, 'thread' => $thread, 'me' => $this->me,
            'more' => $messages !== [] && $this->store()->has_before((int) $thread['thread_id'], $messages[0]['message_id'])]);
    }

    public function send(): void
    {
        $this->open(true);
        $thread = $this->member_thread();
        $result = $this->store()->send($thread, $this->me, is_string($_POST['body'] ?? null) ? $_POST['body'] : '', date('Y-m-d H:i:s'));
        if (is_string($result)) {
            if ($result === 'empty') {
                http_response_code(204);
                exit;
            }
            $this->refuse($result === 'too_long' ? 'rpos_chat_too_long' : 'rpos_chat_not_member', $result === 'too_long' ? (string) Chat_store::MAX_LENGTH : '');
        }
        $after = max(0, (int) ($_POST['after'] ?? 0));
        $messages = $this->store()->messages((int) $thread['thread_id'], null, $after);
        $this->trigger(['rpos-chat-sent' => ['thread_id' => (int) $thread['thread_id']]]);
        echo $this->render('messages', ['messages' => $messages, 'thread' => $thread, 'me' => $this->me, 'previous' => $this->store()->one_before((int) $thread['thread_id'], $after + 1)]);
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

        return $this->render('thread', [
            'thread' => $thread,
            'title' => $store->title($thread, $this->me),
            'count' => $thread['kind'] === 'location' ? count($store->members($thread)) : 2,
            'messages' => $messages,
            'more' => $messages !== [] && $store->has_before((int) $thread['thread_id'], $messages[0]['message_id']),
            'me' => $this->me,
            'key' => $this->key($thread),
        ]);
    }

    /** The messages are on screen: read up to the last one, and the reader's other tabs and devices hear of it */
    private function read(array $thread, array $messages): void
    {
        if ($messages === []) {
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

    private function store(): Chat_store
    {
        return new Chat_store($this->db());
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
