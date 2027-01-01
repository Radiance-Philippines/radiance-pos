<?php
declare(strict_types=1);

namespace Radiance;

require_once __DIR__ . '/NewShopCheck.php';

/**
 * The free sign up (owner, 2026-12-07: "payagan ang free tier na limited lang ang free"; "Email verify, tapos auto"):
 * anyone opens a shop from posv3.radianceph.com/signup/. The page (deploy/site/signup/index.php) is thin; the rules are here.
 *
 *   open()     the free plan's limits (core/Plan.php) are live on core/current; until then nothing below accepts a sign up
 *   submit()   checks the form, the abuse limits, keeps the sign up pending and e-mails a link
 *   peek()     what a link's token is: ok / expired / used / invalid
 *   confirm()  (the button on the link's page, a POST) writes run/provision/requests/<slug>.json with "plan": "free";
 *              tools/new-shop.php --queue (the cron) makes the shop and run/plans/<slug>.json
 *   status()   the shop's build state, for that token's own shop only
 *
 * Files, all under <home>/run/signup/ (0600 in 0700 folders), the home being the radiance-pos home:
 *   pending/<sha256(token)>.json      company, slug, email, phone, name, admin_username, admin_password_hash ($2y$, cost 12;
 *                                     the plain password is never kept), expires_at (24 h)
 *   confirmed/<sha256(token)>.json    {slug, at}: lets the status page answer for that token only
 *   limits/<Y-m-d>-<ip hash>.count, limits/<Y-m-d>-all.count   sign ups a day (Asia/Manila); the IP is hashed with salt
 *   salt                              random, makes the IP hashes and the form tokens
 * The token itself is only in the e-mail: the files hold its hash.
 */
final class Signup
{
    public const LINK_HOURS = 24;
    public const PER_IP_DAY = 3;
    public const ALL_DAY = 30;
    public const MIN_FILL_SECONDS = 3;
    public const MAX_FORM_SECONDS = 7200;
    public const MIN_PASSWORD = 10;
    public const BASE = 'https://posv3.radianceph.com';
    public const SUPPORT = 'hello@radianceph.com';
    /** what the free plan stops at (shown on the page; core/Plan enforces them) */
    public const LIMITS = ['branches' => 1, 'people' => 2, 'items' => 300, 'sales_a_month' => 500];

    /** @var callable fn(): int */
    private $clock;
    /** @var callable|null fn(string $to, string $subject, string $html): bool */
    private $mailer;

    /**
     * @param string $home the radiance-pos home (RPOS_HOME)
     * @param string $site posv3's public_html (a shop's folder there means the address is taken)
     */
    public function __construct(private string $home, private string $site, ?callable $clock = null, ?callable $mailer = null, private int $cost = 12)
    {
        $this->clock = $clock ?? static fn (): int => time();
        $this->mailer = $mailer;
    }

    /**
     * The home and site as tools/new-shop.php finds them. $user: the account's home folder when the web server's PHP has
     * no HOME (Hostinger's web PHP has none: the page passes the folder its own place gives)
     */
    public static function fromEnv(?string $user = null): self
    {
        $home = rtrim((string) (getenv('HOME') ?: $user), '/');

        return new self(getenv('RPOS_HOME') ?: $home . '/radiance-pos', $home . '/domains/posv3.radianceph.com/public_html');
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }

    private function dir(string $sub): string
    {
        $dir = $this->home . '/run/signup/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('could not make ' . $dir);
        }

        return $dir;
    }

    private function salt(): string
    {
        $file = $this->dir('') . '/salt';
        if (!is_file($file)) {
            @file_put_contents($file . '.new', bin2hex(random_bytes(32)), LOCK_EX);
            @chmod($file . '.new', 0600);
            // a second request making it at once: the first rename wins, both then read the same file
            @rename($file . '.new', $file);
        }

        return trim((string) file_get_contents($file));
    }

    private function write(string $file, array $data): void
    {
        $tmp = $file . '.tmp' . bin2hex(random_bytes(3));
        if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
            throw new \RuntimeException('could not write ' . basename($file));
        }
        chmod($tmp, 0600);
        rename($tmp, $file);
    }

    private function day(): string
    {
        return (new \DateTimeImmutable('@' . $this->now()))->setTimezone(new \DateTimeZone('Asia/Manila'))->format('Y-m-d');
    }

    // ---- the form's own token (CSRF and the fill time): <issued at>.<hmac(salt, cookie|issued at)> ----

    /** A new browser cookie value for the form */
    public static function newCookie(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function formToken(string $cookie): string
    {
        $at = (string) $this->now();

        return $at . '.' . hash_hmac('sha256', $cookie . '|' . $at, $this->salt());
    }

    /** null: fine; otherwise 'csrf' (not ours / not this browser), 'fast' (a bot's speed), 'old' (the page is stale) */
    public function checkFormToken(string $cookie, string $token): ?string
    {
        if ($cookie === '' || preg_match('/^(\d{9,12})\.([0-9a-f]{64})$/D', $token, $m) !== 1
            || !hash_equals(hash_hmac('sha256', $cookie . '|' . $m[1], $this->salt()), $m[2])) {
            return 'csrf';
        }
        $age = $this->now() - (int) $m[1];
        if ($age < self::MIN_FILL_SECONDS) {
            return 'fast';
        }

        return $age > self::MAX_FORM_SECONDS ? 'old' : null;
    }

    // ---- the limits ----

    private function ipKey(string $ip): string
    {
        return substr(hash('sha256', $this->salt() . '|' . $ip), 0, 24);
    }

    private function counterFile(string $name): string
    {
        return $this->dir('limits') . '/' . $this->day() . '-' . $name . '.count';
    }

    private function count(string $file): int
    {
        return is_file($file) ? (int) file_get_contents($file) : 0;
    }

    /** null: room left; 'ip' or 'all': that limit is reached today */
    public function limitReached(string $ip): ?string
    {
        if ($this->count($this->counterFile('all')) >= self::ALL_DAY) {
            return 'all';
        }

        return $this->count($this->counterFile($this->ipKey($ip))) >= self::PER_IP_DAY ? 'ip' : null;
    }

    /** Runs $fn with the one exclusive lock every counter change and check goes through */
    private function locked(callable $fn): mixed
    {
        $h = fopen($this->dir('limits') . '/.lock', 'c');
        if ($h === false) {
            throw new \RuntimeException('could not lock the limits');
        }
        flock($h, LOCK_EX);
        try {
            return $fn();
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    private function add(string $file, int $by): void
    {
        file_put_contents($file, (string) max(0, $this->count($file) + $by));
        @chmod($file, 0600);
    }

    /**
     * Check and count in one step, under one lock, so two requests at once cannot both pass the last place: null when a
     * place was taken for this IP and in all today; 'ip' or 'all' when that limit is reached (nothing counted)
     */
    public function reserve(string $ip): ?string
    {
        return $this->locked(function () use ($ip): ?string {
            $limit = $this->limitReached($ip);
            if ($limit === null) {
                $this->add($this->counterFile($this->ipKey($ip)), 1);
                $this->add($this->counterFile('all'), 1);
            }

            return $limit;
        });
    }

    /** The place reserved is given back (the e-mail could not be sent) */
    private function refund(string $ip): void
    {
        $this->locked(function () use ($ip): void {
            $this->add($this->counterFile($this->ipKey($ip)), -1);
            $this->add($this->counterFile('all'), -1);
        });
    }

    /** Old counters and used or expired files cleared (called by submit; nothing else needs a cron) */
    private function tidy(): void
    {
        // by the date in the name (<Y-m-d>-<who>.count), not the file's time
        $oldest = (new \DateTimeImmutable('@' . ($this->now() - 3 * 86400)))->setTimezone(new \DateTimeZone('Asia/Manila'))->format('Y-m-d');
        foreach (glob($this->dir('limits') . '/*.count') ?: [] as $f) {
            if (substr(basename($f), 0, 10) < $oldest) {
                @unlink($f);
            }
        }
        foreach (glob($this->dir('pending') . '/*.json') ?: [] as $f) {
            $d = json_decode((string) @file_get_contents($f), true);
            if (!is_array($d) || (int) ($d['expires_at'] ?? 0) < $this->now() - 86400) {
                @unlink($f);
            }
        }
        foreach (glob($this->dir('confirmed') . '/*.json') ?: [] as $f) {
            $c = json_decode((string) @file_get_contents($f), true);
            if (!is_array($c) || (int) ($c['at'] ?? 0) < $this->now() - 7 * 86400) {
                @unlink($f);
            }
        }
    }

    /**
     * The free plan's limits are live on the line new shops run on (core/current has core/Plan.php): until then a free shop
     * would have no limits, so nothing is accepted, mailed or queued
     */
    public function open(): bool
    {
        return is_file($this->home . '/core/current/core/Plan.php');
    }

    // ---- sign up ----

    /**
     * The address is in the queue or being built: taken for now. An unconfirmed sign up never holds an address (it could be
     * squatted): conflicts are settled when the link is pressed
     */
    private function slugInFlight(string $slug): bool
    {
        if (is_file($this->home . '/run/provision/requests/' . $slug . '.json')) {
            return true;
        }
        $status = json_decode((string) @file_get_contents($this->home . '/run/provision/status/' . $slug . '.json'), true);

        return is_array($status) && ($status['state'] ?? '') === 'building';
    }

    /**
     * The form, checked: [clean values, errors]. An error is a field => plain words (English / Filipino).
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    public function check(array $in): array
    {
        $text = static fn (string $k): string => is_string($in[$k] ?? null) ? trim(preg_replace('/\s+/u', ' ', $in[$k]) ?? '') : '';
        $password = is_string($in['password'] ?? null) ? $in['password'] : '';
        $repeat = is_string($in['password2'] ?? null) ? $in['password2'] : '';
        $name = $text('name');
        // the rules of a new shop, once (core/NewShopCheck); the hash is checked after it is made
        [$spec, $errors] = rpos_new_shop_check([
            'slug' => $text('slug'), 'company' => $text('company'), 'phone' => $text('phone'), 'email' => $text('email'),
            'admin_username' => $text('admin_username'), 'admin_password_hash' => '$2y$12$' . str_repeat('a', 53),
        ], $this->home, $this->site);
        $spec['name'] = $name;
        if ($text('admin_username') === '') {
            $errors['admin_username'] = 'The sign-in name is 5 to 32 letters, numbers or . _ @ -, and not "super".';
        }
        if ($spec['email'] === '') {
            $errors['email'] = 'Your e-mail is needed, we send the link there.';
        }
        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = $name === '' ? 'Your name is needed.' : 'At most 100 characters.';
        }
        if ($spec['phone'] !== '' && preg_match('/^[0-9 +()\-]{7,40}$/', $spec['phone']) !== 1) {
            $errors['phone'] = 'A mobile number has digits, spaces, + ( ) or dashes only.';
        }
        if (!isset($errors['slug']) && $this->slugInFlight($spec['slug'])) {
            $errors['slug'] = 'That address is being made for someone else right now. Choose another.';
        }
        if (mb_strlen($password) < self::MIN_PASSWORD) {
            $errors['password'] = 'The password is at least ' . self::MIN_PASSWORD . ' characters.';
        } elseif (strlen($password) > 72) {
            $errors['password'] = 'The password is at most 72 characters.';
        } elseif ($repeat !== $password) {
            $errors['password2'] = 'The two passwords are not the same.';
        }
        if (($in['agree'] ?? '') === '') {
            $errors['agree'] = 'Please agree to the free plan\'s limits to go on.';
        }
        unset($errors['admin_password']);

        return [$spec, $errors];
    }

    /**
     * A sign up. status: "sent" (the link is on its way; also for a honeypot hit, so a bot learns nothing), "invalid"
     * (errors: field => words; "form" for the page's own token), "limit" (limit: ip|all), "error" (the e-mail could not be sent), "closed" (open() is false)
     * @return array{status: string, errors?: array<string, string>, limit?: string}
     */
    public function submit(array $in, string $ip, string $cookie): array
    {
        if (!$this->open()) {
            return ['status' => 'closed'];
        }
        if (is_string($in['website'] ?? null) && $in['website'] !== '') {
            return ['status' => 'sent']; // the honeypot: a person never sees this field
        }
        $form = $this->checkFormToken($cookie, is_string($in['form_token'] ?? null) ? $in['form_token'] : '');
        if ($form !== null) {
            return ['status' => 'invalid', 'errors' => ['form' => match ($form) {
                'fast' => 'That was very quick. Please check the form and send it again.',
                'old' => 'This page was open for a long time. Please send the form again.',
                default => 'The form could not be checked. Please reload the page and try again.',
            }]];
        }
        [$spec, $errors] = $this->check($in);
        if ($errors !== []) {
            return ['status' => 'invalid', 'errors' => $errors];
        }
        $this->tidy();
        // reserve first (check and count under one lock), refund when anything after it fails
        $limit = $this->reserve($ip);
        if ($limit !== null) {
            return ['status' => 'limit', 'limit' => $limit];
        }
        $token = bin2hex(random_bytes(24));
        $file = $this->dir('pending') . '/' . hash('sha256', $token) . '.json';
        try {
            $this->write($file, [
            'company' => $spec['company'], 'slug' => $spec['slug'], 'email' => $spec['email'], 'phone' => $spec['phone'],
            'name' => $spec['name'], 'admin_username' => $spec['admin_username'],
            'admin_password_hash' => password_hash((string) $in['password'], PASSWORD_BCRYPT, ['cost' => $this->cost]),
            'created_at' => $this->now(), 'expires_at' => $this->now() + self::LINK_HOURS * 3600,
            ]);
            $sent = $this->send($spec['email'], 'Confirm your free Radiance POS shop', self::linkMail($spec['slug'], self::BASE . '/signup/?t=' . $token));
        } catch (\Throwable $e) {
            // no address, token or password in the log, whatever the message carries
            error_log('signup: ' . preg_replace(['/\S+@\S+/', '/[0-9a-f]{32,}/i'], '…', $e->getMessage()));
            $sent = false;
        }
        if (!$sent) {
            @unlink($file);
            $this->refund($ip);

            return ['status' => 'error'];
        }

        return ['status' => 'sent'];
    }

    // ---- the link ----

    private function tokenFile(string $sub, string $token): ?string
    {
        return preg_match('/^[0-9a-f]{48}$/D', $token) === 1 ? $this->dir($sub) . '/' . hash('sha256', $token) . '.json' : null;
    }

    /**
     * What a link is: "ok" (data: the pending sign up), "expired", "used" (confirmed already; slug), "closed", "taken" (the address
     * was taken meanwhile) or "invalid"
     * @return array{state: string, data?: array<string, mixed>, slug?: string}
     */
    public function peek(string $token): array
    {
        $pending = $this->tokenFile('pending', $token);
        if ($pending === null) {
            return ['state' => 'invalid'];
        }
        $d = is_file($pending) ? json_decode((string) @file_get_contents($pending), true) : null;
        if (is_array($d)) {
            return (int) ($d['expires_at'] ?? 0) < $this->now() ? ['state' => 'expired'] : ['state' => 'ok', 'data' => $d];
        }
        $c = json_decode((string) @file_get_contents((string) $this->tokenFile('confirmed', $token)), true);

        return is_array($c) && is_string($c['slug'] ?? null) ? ['state' => 'used', 'slug' => $c['slug']] : ['state' => 'invalid'];
    }

    /**
     * The button: the request is queued, once. state "queued" (slug), or "expired" / "used" / "taken" / "invalid" as peek()
     * @return array{state: string, slug?: string}
     */
    public function confirm(string $token): array
    {
        $peek = $this->peek($token);
        if ($peek['state'] !== 'ok') {
            return $peek;
        }
        if (!$this->open()) {
            return ['state' => 'closed']; // the pending sign up stays: the link works once the plan's limits are live
        }
        $pending = (string) $this->tokenFile('pending', $token);
        // the claim: only one request renames the file, so a link works once even when pressed twice at the same time
        $claimed = $pending . '.claimed';
        if (!@rename($pending, $claimed)) {
            return ['state' => 'used', 'slug' => (string) $peek['data']['slug']];
        }
        $d = $peek['data'];
        [$spec, $errors] = rpos_new_shop_check($d + ['admin_password_hash' => (string) $d['admin_password_hash']], $this->home, $this->site);
        $slug = (string) $d['slug'];
        $request = $this->home . '/run/provision/requests/' . $slug . '.json';
        if (isset($errors['slug']) || $this->slugInFlight($slug)) {
            @unlink($claimed);

            return ['state' => 'taken'];
        }
        if ($errors !== []) {
            @unlink($claimed);

            return ['state' => 'invalid'];
        }
        $dir = dirname($request);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            @rename($claimed, $pending);
            throw new \RuntimeException('could not make ' . $dir);
        }
        // atomic and never over an existing request: written aside, then linked into place (link() fails when it exists)
        $body = json_encode([
            'slug' => $slug, 'company' => $spec['company'], 'address' => '', 'phone' => $spec['phone'], 'email' => $spec['email'],
            'location' => '', 'admin_username' => $spec['admin_username'], 'admin_password_hash' => $spec['admin_password_hash'],
            'plan' => 'free', 'contact_name' => (string) ($d['name'] ?? ''), 'requested_at' => gmdate('c', $this->now()), 'source' => 'signup',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!$this->createNew($request, (string) $body)) {
            @unlink($claimed);

            return ['state' => 'taken'];
        }
        $this->write((string) $this->tokenFile('confirmed', $token), ['slug' => $slug, 'at' => $this->now()]);
        @unlink($claimed);

        return ['state' => 'queued', 'slug' => $slug];
    }

    /** $file made with $body (0600), only if it does not exist; whole when it appears; false when it exists */
    private function createNew(string $file, string $body): bool
    {
        $tmp = $file . '.new' . bin2hex(random_bytes(3));
        if (file_put_contents($tmp, $body) === false) {
            throw new \RuntimeException('could not write ' . basename($file));
        }
        chmod($tmp, 0600);
        if (@link($tmp, $file)) {
            @unlink($tmp);

            return true;
        }
        @unlink($tmp);
        if (is_file($file)) {
            return false;
        }
        // no hard links here: exclusive create instead (the new-shop queue reads *.json only after it is whole)
        $h = @fopen($file . '.part', 'x');
        if ($h === false) {
            return false;
        }
        fwrite($h, $body);
        fclose($h);
        chmod($file . '.part', 0600);

        return !is_file($file) && @rename($file . '.part', $file);
    }

    /**
     * The shop's state for the status page, for the token's own shop only: {state: waiting|building|done|failed|refused|unknown, url?}
     * @return array<string, string>
     */
    public function status(string $token, string $slug): array
    {
        $c = json_decode((string) @file_get_contents((string) $this->tokenFile('confirmed', $token)), true);
        if (!is_array($c) || ($c['slug'] ?? null) !== $slug || preg_match('/^[a-z0-9-]{1,40}$/D', $slug) !== 1) {
            return ['state' => 'unknown'];
        }
        $s = json_decode((string) @file_get_contents($this->home . '/run/provision/status/' . $slug . '.json'), true);
        if (!is_array($s) || (int) strtotime((string) ($s['at'] ?? '')) < (int) $c['at'] - 5) {
            return ['state' => is_file($this->home . '/run/provision/requests/' . $slug . '.json') ? 'waiting' : 'unknown'];
        }
        $state = in_array($s['state'] ?? '', ['building', 'done', 'failed', 'refused'], true) ? (string) $s['state'] : 'unknown';

        return ['state' => $state] + ($state === 'done' ? ['url' => self::BASE . '/' . $slug . '/'] : []);
    }

    // ---- mail: Sales_mail, with the account Radiance Flow deploys (run/config/posv3.json), else PHP mail() ----

    /** @param callable|null $mailer fn(to, subject, html): bool, in place of sending (tests) */
    private function send(string $to, string $subject, string $html): bool
    {
        if ($this->mailer !== null) {
            return (bool) ($this->mailer)($to, $subject, $html);
        }
        // the sign up page and tools/new-shop.php have no autoloader: Sales_mail::send() needs Staging (as tools/live-forward.php)
        require_once __DIR__ . '/Staging.php';
        require_once dirname(__DIR__) . '/modules/sales/Sales_mail.php';
        // the web server's PHP has no HOME, so Sales_mail's own check cannot find a staging copy's marker: ask with this home
        if (Staging::on(null, $this->home)) {
            error_log('signup: refused outbound mail on staging');

            return false;
        }
        $cfg = json_decode((string) @file_get_contents($this->home . '/run/config/posv3.json'), true);
        $cfg = is_array($cfg) ? $cfg : [];
        $settings = ['email' => self::SUPPORT, 'company' => 'Radiance POS', 'protocol' => 'mail'];
        if (is_string($cfg['smtp_host'] ?? null) && $cfg['smtp_host'] !== '') {
            $settings = [
                'email' => is_string($cfg['smtp_from'] ?? null) && $cfg['smtp_from'] !== '' ? $cfg['smtp_from'] : self::SUPPORT,
                'company' => is_string($cfg['smtp_from_name'] ?? null) && $cfg['smtp_from_name'] !== '' ? $cfg['smtp_from_name'] : 'Radiance POS',
                'protocol' => 'smtp', 'smtp_host' => $cfg['smtp_host'], 'smtp_port' => (string) ($cfg['smtp_port'] ?? 465),
                'smtp_user' => (string) ($cfg['smtp_user'] ?? ''), 'smtp_pass' => (string) ($cfg['smtp_pass'] ?? ''),
                'smtp_crypto' => (string) ($cfg['smtp_crypto'] ?? 'ssl'), 'smtp_timeout' => '10',
            ];
        }

        return (new \Sales_mail($settings))->send($to, $subject, $html);
    }

    /** The welcome mail (tools/new-shop.php, once the shop is made) */
    public function welcome(array $spec, string $url): bool
    {
        return $this->send((string) $spec['email'], 'Your Radiance POS shop is ready', self::welcomeMail($url));
    }

    private static function wrap(string $inner): string
    {
        return '<!doctype html><html lang="en"><body style="font-family:Arial,Helvetica,sans-serif;color:#0f172a;line-height:1.5;max-width:34rem">'
            . $inner . '<p style="color:#64748b;font-size:12px">Radiance Innovation Centers in the Philippines</p></body></html>';
    }

    /** Fixed text, the shop's address (checked: small letters, numbers, dashes) and the link: nothing a person typed */
    public static function linkMail(string $slug, string $link): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $btn = '<p><a href="' . $e($link) . '" style="display:inline-block;background:#0369a1;color:#fff;padding:10px 18px;border-radius:10px;text-decoration:none;font-weight:bold">Confirm and open my shop</a></p>';

        return self::wrap('<p>Someone asked for a free Radiance POS shop at <b>posv3.radianceph.com/' . $e($slug) . '/</b> with this e-mail address. Press the button to open it. The link works once and for ' . self::LINK_HOURS . ' hours.</p>'
            . $btn . '<p style="color:#475569" lang="fil">May humiling ng libreng Radiance POS shop sa <b>posv3.radianceph.com/' . $e($slug) . '/</b> gamit ang e-mail address na ito. Pindutin po ang button para mabuksan ito. Isang beses lang gumagana ang link, at hanggang ' . self::LINK_HOURS . ' oras.</p>'
            . '<p style="font-size:13px;color:#64748b">If the button does not work, open this address: ' . $e($link) . '<br>If you did not ask for this, ignore this e-mail: nothing is made.</p>');
    }

    /** Fixed text and the shop's address, nothing a person typed */
    public static function welcomeMail(string $url): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return self::wrap('<p>Your free Radiance POS shop is ready.</p><p>Address: <a href="' . $e($url) . '">' . $e($url) . '</a><br>Sign in with the sign-in name and password you chose.</p>'
            . '<p lang="fil">Handa na po ang inyong libreng Radiance POS shop. Address: ' . $e($url) . '. Mag-log in gamit ang sign-in name at password na pinili ninyo.</p>'
            . '<p style="font-size:13px;color:#64748b">Free plan: Register, Inventory and reports, 1 branch, 2 people who sign in, 300 items, 500 sales a month, no apps. Receipts are not official BIR receipts. Need more? Write to ' . self::SUPPORT . '.</p>');
    }
}
