<?php
declare(strict_types=1);

/*
 * posv3.radianceph.com/signup/: open a free shop (owner, 2026-12-07: "Email verify, tapos auto"). deploy/site.sh copies this
 * folder to public_html/signup/. A thin page: the rules are core/Signup.php of the live release (<home>/core/current).
 *   GET  /signup/            the form
 *   POST /signup/            the form sent: a link is e-mailed
 *   GET  /signup/?t=<token>  the link: a confirm button (a GET changes nothing, so a mail scanner cannot confirm)
 *   POST /signup/?t=<token>  the button: the shop is queued; the page then waits for it
 *   GET  /signup/?status=<slug>&t=<token>  JSON, only for that token's own shop
 * Self-contained look (as ../index.html); no third-party scripts.
 */

// the account's home: HOME on the command line; the web server's PHP has none, so the place of this page
// (<home>/domains/<site>/public_html/signup/index.php) gives it
$user = rtrim((string) (getenv('HOME') ?: dirname(__DIR__, 4)), '/');
$home = getenv('RPOS_HOME') ?: $user . '/radiance-pos';
$lib = $home . '/core/current/core/Signup.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; img-src data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function icon(string $name): string
{
    $paths = [
        'send' => '<path d="M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z"/><path d="m21.854 2.147-10.94 10.939"/>',
        'check' => '<circle cx="12" cy="12" r="10"/><path d="m9 12 2 2 4-4"/>',
        'door' => '<path d="m10 17 5-5-5-5"/><path d="M15 12H3"/><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/>',
        'retry' => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
        'mail' => '<rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>',
        'home' => '<path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .709-1.528l7-5.999a2 2 0 0 1 2.582 0l7 5.999A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
    ];

    return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[$name] . '</svg>';
}

function page(string $title, string $body, string $script = ''): void
{
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e($title) ?> · Radiance POS</title>
<style>
*,*::before,*::after{box-sizing:border-box}
html,body{margin:0;min-height:100%}
body{font-family:"Poppins",system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;color:#0f172a;background:#f6f8fb;background-image:radial-gradient(60rem 30rem at 50% -10rem,#e8f1fb 0,rgba(232,241,251,0) 70%),radial-gradient(40rem 24rem at 100% 110%,#fff3e2 0,rgba(255,243,226,0) 70%);display:flex;flex-direction:column;min-height:100vh;-webkit-font-smoothing:antialiased}
main{flex:1;width:100%;max-width:64rem;margin:0 auto;padding:2rem 1rem 1rem}
.h-top{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap}
.h-brand{display:inline-flex;align-items:center;text-decoration:none;color:#0f172a}
.h-brand svg{width:2.25rem;height:2.25rem;flex:none}
.h-brand span{margin-left:calc(-.048 * 2.25rem);display:flex;flex-direction:column;text-align:left;line-height:1.1}
.h-brand b{font-size:.95rem;font-weight:700;letter-spacing:-.01em}
.h-brand small{font-size:.75rem;color:#64748b}
.h-eyebrow{margin:0;font-size:.8rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#0369a1}
h1{margin:.4rem 0 0;font-size:2.4rem;line-height:1.1;letter-spacing:-.02em}
.h-fil{margin:.4rem 0 0;font-size:1.1rem;color:#475569;font-weight:600}
.h-lead{margin:1rem 0 0;color:#334155;font-size:1.02rem;line-height:1.6;max-width:36rem}
.h-card{background:#fff;border:1px solid #e2e8f0;border-radius:1.25rem;box-shadow:0 1px 2px rgba(15,23,42,.04),0 12px 32px -12px rgba(15,23,42,.12);padding:1.5rem}
.h-note{margin:.6rem 0 0;font-size:.85rem;color:#64748b}
.h-err{margin:.6rem 0 0;font-size:.9rem;color:#b91c1c}
.h-btn{display:inline-flex;align-items:center;justify-content:center;gap:.45rem;min-height:2.75rem;padding:.6rem 1.15rem;border-radius:.7rem;font-weight:600;font-size:.95rem;text-decoration:none;line-height:1.15;border:0;cursor:pointer;font-family:inherit;transition:background-color 160ms cubic-bezier(0.22,1,0.36,1),transform 100ms cubic-bezier(0.22,1,0.36,1)}
.h-btn:active{transform:scale(.97)}
@media (prefers-reduced-motion:reduce){.h-btn{transition:background-color 150ms}.h-btn:active{transform:none}}
.h-btn:focus-visible{outline:3px solid #7dd3fc;outline-offset:2px}
.h-btn svg{flex:none}
.h-primary{background:#0369a1;color:#fff;box-shadow:0 6px 16px -8px rgba(3,105,161,.7)}
.h-primary:hover{background:#075985}
.h-secondary{background:#fff;color:#0f172a;border:1px solid #cbd5e1}
.h-secondary:hover{background:#f8fafc}
.h-btn span{display:flex;flex-direction:column;align-items:flex-start;text-align:left}
.h-btn small{display:block;font-weight:500;font-size:.75rem;opacity:.85}
.h-fine{margin:.6rem 0 0;font-size:.78rem;color:#64748b}
.h-example{display:inline-block;padding:.05rem .4rem;border-radius:.4rem;background:#f1f5f9;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.85em;word-break:break-all}
footer{padding:1.5rem 1rem;text-align:center;font-size:.8rem;color:#94a3b8}
.s-card{margin-top:2rem}
.s-card h1{font-size:1.9rem}
.s-card h2{margin:1.5rem 0 .25rem;font-size:1.05rem}
.s-row{display:grid;grid-template-columns:1fr 1fr;gap:1rem}
.s-f{display:flex;flex-direction:column;margin-top:1rem}
.s-f label{font-weight:600;font-size:.92rem}
.s-f label small{display:block;font-weight:500;color:#64748b;font-size:.8rem}
.s-f input[type=text],.s-f input[type=email],.s-f input[type=tel],.s-f input[type=password]{margin-top:.35rem;width:100%;border:1px solid #cbd5e1;border-radius:.7rem;background:#fff;padding:.7rem .85rem;font:inherit;font-size:1rem;color:#0f172a;min-height:2.75rem}
.s-f input:focus-visible{outline:3px solid #7dd3fc;outline-offset:2px;border-color:#0369a1}
.s-f input[aria-invalid=true]{border-color:#b91c1c}
.s-addr{display:flex;align-items:center;margin-top:.35rem;border:1px solid #cbd5e1;border-radius:.7rem;background:#fff;overflow:hidden}
.s-addr:focus-within{outline:3px solid #7dd3fc;outline-offset:2px;border-color:#0369a1}
.s-addr span{padding:0 0 0 .85rem;color:#64748b;white-space:nowrap}
.s-addr input{flex:1;min-width:5rem;border:0!important;outline:0!important;margin:0!important;border-radius:0!important;background:transparent!important}
.s-prev{margin:.4rem 0 0;font-size:.85rem;color:#475569;word-break:break-all}
.s-help{margin:.3rem 0 0;font-size:.8rem;color:#64748b}
.s-err{margin:.35rem 0 0;font-size:.9rem;color:#b91c1c}
.s-hp{position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden}
.s-limits{margin:1.5rem 0 0;padding:1rem 1.15rem;border:1px solid #e2e8f0;border-radius:1rem;background:#f8fafc;font-size:.92rem}
.s-limits ul{margin:.4rem 0 .6rem;padding-left:1.2rem}
.s-limits li{margin:.2rem 0}
.s-agree{display:flex;gap:.6rem;align-items:flex-start;font-weight:600}
.s-agree input{width:1.25rem;height:1.25rem;margin-top:.15rem;flex:none}
.s-state{margin-top:1rem;padding:1rem 1.15rem;border-radius:1rem;border:1px solid #e2e8f0;background:#f8fafc}
.s-state.bad{border-color:#fecaca;background:#fef2f2}
.s-state.ok{border-color:#bbf7d0;background:#f0fdf4}
.s-state p{margin:.2rem 0}
.s-state [lang=fil]{color:#475569}
.s-act{margin-top:1.25rem;display:flex;gap:.6rem;flex-wrap:wrap}
.s-dots{display:inline-block;width:1rem;height:1rem;border:3px solid #bae6fd;border-top-color:#0369a1;border-radius:50%;vertical-align:-.2rem;margin-right:.4rem;animation:s-spin 1s linear infinite}
@keyframes s-spin{to{transform:rotate(360deg)}}
@media (prefers-reduced-motion:reduce){.s-dots{animation:none}}
@media (max-width:36rem){.s-row{grid-template-columns:1fr}.s-act .h-btn{width:100%}}
</style>
</head>
<body>
<main>
  <div class="h-top">
    <a class="h-brand" href="https://radianceph.com/" aria-label="Radiance Innovation Centers in the Philippines">
      <svg viewBox="0 0 32 32" aria-hidden="true"><defs><linearGradient id="nf-beam" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#F38A35"/><stop offset="1" stop-color="#F38A35" stop-opacity="0.35"/></linearGradient></defs><path fill="#0f172a" fill-rule="evenodd" d="M5 4.3A1.3 1.3 0 0 1 6.3 3h10.5a7.6 7.6 0 0 1 0 15.2h-6.6v9.5A1.3 1.3 0 0 1 8.9 29H6.3A1.3 1.3 0 0 1 5 27.7zm5.2 3.6v5.4h6.6a2.7 2.7 0 0 0 0-5.4z"/><path d="M12.6 18.2h3.9L29.5 29H18.2z" fill="url(#nf-beam)"/></svg>
      <span aria-hidden="true"><b>adiance Innovation Centers</b><small>in the Philippines</small></span>
    </a>
  </div>
  <section class="h-card s-card">
<?= $body ?>
  </section>
</main>
<footer>© Radiance Innovation Centers in the Philippines</footer>
<?php if ($script !== '') { echo "<script>\n", $script, "\n</script>\n"; } ?>
</body>
</html>
<?php
}

/** A plain state page (English, then Filipino) and the end of the request */
function state(string $kind, string $en, string $fil, string $actions = '', int $code = 200): never
{
    http_response_code($code);
    page('Free shop', '<h1>' . ($kind === 'bad' ? 'Something is not right' : 'Radiance POS') . '</h1>'
        . '<div class="s-state ' . $kind . '" role="' . ($kind === 'bad' ? 'alert' : 'status') . '"><p>' . $en . '</p><p lang="fil">' . $fil . '</p></div>'
        . ($actions !== '' ? '<div class="s-act">' . $actions . '</div>' : ''));
    exit;
}

if (!is_file($lib)) {
    state('bad', 'Sign up is not available right now. Please try again later, or write to hello@radianceph.com.',
        'Hindi pa magagamit ang sign up ngayon. Subukan po ulit mamaya, o sumulat sa hello@radianceph.com.', '', 503);
}
require_once $lib;

use Radiance\Signup;

$signup = Signup::fromEnv($user);
$support = Signup::SUPPORT;
$btnAgain = '<a class="h-btn h-primary" href="/signup/">' . icon('retry') . '<span>Start again<small lang="fil">Ulitin</small></span></a>';
$btnHome = '<a class="h-btn h-secondary" href="/">' . icon('home') . '<span>Back to the home page<small lang="fil">Bumalik sa home page</small></span></a>';
$btnMail = '<a class="h-btn h-secondary" href="mailto:' . $support . '">' . icon('mail') . '<span>Write to ' . $support . '<small lang="fil">Sumulat sa ' . $support . '</small></span></a>';

$soon = static fn () => state('ok', 'Free sign up opens soon. Please come back in a little while, or write to ' . $support . '.',
    'Malapit nang magbukas ang libreng sign up. Bumalik po kayo maya-maya, o sumulat sa ' . $support . '.', $btnMail . $btnHome, 503);
$token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ---- the status, as JSON (only for the token's own shop) ----
if (isset($_GET['status'])) {
    header('Content-Type: application/json');
    echo json_encode($signup->status($token, is_string($_GET['status']) ? $_GET['status'] : ''));
    exit;
}

// ---- the status page: polls until the shop is made ----
function waiting(string $slug, string $token, string $note = ''): never
{
    global $support, $btnMail;
    $url = Signup::BASE . '/' . $slug . '/';
    $script = <<<'JS'
(function () {
  var box = document.getElementById('s-wait'), tries = 0;
  var T = box.getAttribute('data-t'), S = box.getAttribute('data-s');
  function show(cls, html) { box.className = 's-state ' + cls; box.setAttribute('role', cls === 'bad' ? 'alert' : 'status'); box.innerHTML = html; }
  function poll() {
    tries++;
    fetch('?status=' + encodeURIComponent(S) + '&t=' + encodeURIComponent(T), { cache: 'no-store' })
      .then(function (r) { if (!r.ok) throw new Error(); return r.json(); })
      .then(function (d) {
        if (d.state === 'done') { document.getElementById('s-open').hidden = false; show('ok', '<p><b>Your shop is ready.</b></p><p lang="fil">Handa na po ang inyong shop.</p>'); return; }
        if (d.state === 'failed' || d.state === 'refused') { show('bad', '<p>We could not make your shop. Please write to hello@radianceph.com and we will help.</p><p lang="fil">Hindi nagawa ang inyong shop. Sumulat po sa hello@radianceph.com at tutulungan namin kayo.</p>'); return; }
        if (tries > 90) { show('bad', '<p>This is taking longer than usual. Your shop will still be made: please check again in a few minutes, or write to hello@radianceph.com.</p><p lang="fil">Mas matagal kaysa dati. Gagawin pa rin ang inyong shop: tingnan po ulit pagkalipas ng ilang minuto, o sumulat sa hello@radianceph.com.</p>'); return; }
        setTimeout(poll, 3000);
      })
      .catch(function () { if (tries > 90) { show('bad', '<p>We lost the connection. Reload this page to check again.</p><p lang="fil">Nawala ang koneksyon. I-reload po ang page para tingnan ulit.</p>'); return; } setTimeout(poll, 5000); });
  }
  poll();
})();
JS;
    page('Making your shop', '<h1>Making your shop<small class="h-fil" lang="fil" style="display:block;font-size:1rem">Ginagawa ang inyong shop</small></h1>' . $note
        . '<div class="s-state" id="s-wait" role="status" data-t="' . e($token) . '" data-s="' . e($slug) . '"><p><span class="s-dots" aria-hidden="true"></span>Your shop is being made. This takes about a minute; keep this page open.</p><p lang="fil">Ginagawa na ang inyong shop. Mga isang minuto po ito; huwag isara ang page.</p></div>'
        . '<div class="s-act" id="s-open" hidden><a class="h-btn h-primary" href="' . e($url) . '">' . icon('door') . '<span>Open your shop<small lang="fil">Buksan ang inyong shop</small></span></a></div>', $script);
    exit;
}

// the free plan's limits are not live yet (core/Plan.php): nothing is shown to fill in, mailed or confirmed
if (!$signup->open()) {
    $soon();
}

// ---- the link ----
if ($token !== '') {
    $peek = $signup->peek($token);
    if ($method === 'POST' && $peek['state'] === 'ok') {
        $done = $signup->confirm($token);
        if ($done['state'] === 'queued') {
            waiting($done['slug'], $token);
        }
        $peek = $done;
    }
    switch ($peek['state']) {
        case 'ok':
            $d = $peek['data'];
            page('Confirm your shop', '<h1>Confirm your free shop<small class="h-fil" lang="fil" style="display:block;font-size:1rem">Kumpirmahin ang inyong libreng shop</small></h1>'
                . '<p class="h-lead">Shop: <b>' . e((string) $d['company']) . '</b><br>Address: <span class="h-example">posv3.radianceph.com/' . e((string) $d['slug']) . '/</span></p>'
                . '<form method="post" action="?t=' . e($token) . '"><div class="s-act"><button class="h-btn h-primary" type="submit">' . icon('check') . '<span>Open my shop<small lang="fil">Buksan ang aking shop</small></span></button></div></form>');
            exit;
        case 'used':
            waiting($peek['slug'], $token, '<p class="h-note">This link was used already. Here is where your shop is. / Nagamit na ang link na ito. Narito ang inyong shop.</p>');
        case 'closed':
            $soon();
        case 'expired':
            state('bad', 'This link is more than ' . Signup::LINK_HOURS . ' hours old. Please sign up again.', 'Lampas ' . Signup::LINK_HOURS . ' oras na ang link na ito. Mag-sign up po ulit.', $btnAgain . $btnHome, 410);
        case 'taken':
            state('bad', 'That address was just taken. Please start again and choose another address.', 'Kakakuha lang ng iba sa address na iyon. Ulitin po at pumili ng ibang address.', $btnAgain, 409);
        default:
            state('bad', 'This link is not valid. It may have been used, or the address was typed wrongly.', 'Hindi valid ang link na ito. Baka nagamit na ito, o mali ang pagkaka-type ng address.', $btnAgain . $btnMail, 404);
    }
}

// ---- the form ----
$cookie = is_string($_COOKIE['rsu'] ?? null) && preg_match('/^[0-9a-f]{32}$/D', $_COOKIE['rsu']) === 1 ? $_COOKIE['rsu'] : '';
if ($cookie === '') {
    $cookie = Signup::newCookie();
    setcookie('rsu', $cookie, ['expires' => 0, 'path' => '/signup/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
}
$in = $method === 'POST' ? $_POST : [];
$errors = [];
if ($method === 'POST') {
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    try {
        $r = $signup->submit($in, $ip, $cookie);
    } catch (Throwable $ex) {
        error_log('signup: ' . $ex->getMessage());
        $r = ['status' => 'error'];
    }
    switch ($r['status']) {
        case 'sent':
            state('ok', 'Check your e-mail. We sent a link to <b>' . e((string) ($in['email'] ?? '')) . '</b>. Press it to open your shop. It works once, for ' . Signup::LINK_HOURS . ' hours. Look in the spam folder too.',
                'Tingnan po ang inyong e-mail. Nagpadala kami ng link sa <b>' . e((string) ($in['email'] ?? '')) . '</b>. Pindutin ito para mabuksan ang inyong shop. Isang beses lang ito gumagana, sa loob ng ' . Signup::LINK_HOURS . ' oras. Tingnan din po ang spam folder.', $btnHome);
        case 'closed':
            $soon();
        case 'limit':
            state('bad', $r['limit'] === 'ip' ? 'Too many shops were opened from your connection today. Please try again tomorrow, or write to ' . $support . '.' : 'Free shops are full for today. Please try again tomorrow, or write to ' . $support . '.',
                $r['limit'] === 'ip' ? 'Masyadong marami nang shop ang nabuksan mula sa inyong koneksyon ngayong araw. Subukan po bukas, o sumulat sa ' . $support . '.' : 'Puno na ang mga libreng shop ngayong araw. Subukan po bukas, o sumulat sa ' . $support . '.', $btnMail . $btnHome, 429);
        case 'error':
            state('bad', 'We could not send the e-mail. Please try again in a few minutes, or write to ' . $support . '.', 'Hindi naipadala ang e-mail. Subukan po ulit pagkalipas ng ilang minuto, o sumulat sa ' . $support . '.', $btnAgain . $btnMail, 500);
        default:
            $errors = $r['errors'] ?? [];
            http_response_code(422);
    }
}
$token_field = $signup->formToken($cookie);

$val = static fn (string $k): string => e(is_string($in[$k] ?? null) ? $in[$k] : '');
/** One field: label (English / Filipino), the input's own attributes and its error */
$field = static function (string $name, string $en, string $fil, string $attrs, string $help = '', string $type = 'text') use ($val, &$errors): string {
    $has = isset($errors[$name]);
    $desc = ($help !== '' ? 'h-' . $name . ' ' : '') . ($has ? 'e-' . $name : '');
    $secret = $type === 'password';

    return '<div class="s-f"><label for="f-' . $name . '">' . $en . '<small lang="fil">' . $fil . '</small></label>'
        . '<input id="f-' . $name . '" name="' . $name . '" type="' . $type . '" ' . $attrs . ($secret ? '' : ' value="' . $val($name) . '"')
        . ($has ? ' aria-invalid="true"' : '') . ($desc !== '' ? ' aria-describedby="' . trim($desc) . '"' : '') . '>'
        . ($help !== '' ? '<p class="s-help" id="h-' . $name . '">' . $help . '</p>' : '')
        . ($has ? '<p class="s-err" id="e-' . $name . '">' . e($errors[$name]) . '</p>' : '') . '</div>';
};
$l = Signup::LIMITS;
$form = '<h1>Open a free shop<small class="h-fil" lang="fil" style="display:block;font-size:1rem">Magbukas ng libreng shop</small></h1>'
    . '<p class="h-lead">Fill in the form. We e-mail you a link; press it and your shop is made by itself.</p><p class="h-lead" lang="fil">Punan po ang form. Magpapadala kami ng link sa e-mail; pindutin ito at kusang gagawin ang inyong shop.</p>';
if (isset($errors['form'])) {
    $form .= '<div class="s-state bad" role="alert"><p>' . e($errors['form']) . '</p></div>';
}
$form .= '<form method="post" action="/signup/" id="s-form" novalidate>'
    . '<input type="hidden" name="form_token" value="' . e($token_field) . '">'
    . '<div class="s-hp" aria-hidden="true"><label>Website<input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label></div>'
    . $field('company', 'Shop name', 'Pangalan ng shop', 'autocomplete="organization" maxlength="100" enterkeyhint="next" required')
    . '<div class="s-f"><label for="f-slug">Shop address<small lang="fil">Address ng shop</small></label>'
    . '<div class="s-addr"><span aria-hidden="true">posv3.radianceph.com/</span><input id="f-slug" name="slug" type="text" inputmode="url" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" maxlength="40" enterkeyhint="next" required placeholder="your-shop" value="' . $val('slug') . '"'
    . ' aria-describedby="h-slug' . (isset($errors['slug']) ? ' e-slug' : '') . '"' . (isset($errors['slug']) ? ' aria-invalid="true"' : '') . '></div>'
    . '<p class="s-help" id="h-slug">2 to 40 small letters, numbers or dashes. <span lang="fil">2 hanggang 40 maliit na letra, numero o gitling.</span></p>'
    . '<p class="s-prev" id="s-prev" aria-live="polite">Your shop will be at posv3.radianceph.com/<b id="s-prev-slug">your-shop</b>/</p>'
    . (isset($errors['slug']) ? '<p class="s-err" id="e-slug">' . e($errors['slug']) . '</p>' : '') . '</div>'
    . '<div class="s-row">'
    . $field('name', 'Your name', 'Pangalan ninyo', 'autocomplete="name" maxlength="100" enterkeyhint="next" required')
    . $field('phone', 'Mobile (optional)', 'Mobile (hindi kailangan)', 'autocomplete="tel" inputmode="tel" maxlength="40" enterkeyhint="next"', '', 'tel')
    . '</div>'
    . $field('email', 'E-mail', 'E-mail', 'autocomplete="email" inputmode="email" autocapitalize="none" maxlength="100" enterkeyhint="next" required', 'We send the link here. <span lang="fil">Dito namin ipapadala ang link.</span>', 'email')
    . $field('admin_username', 'Sign-in name', 'Sign-in name', 'autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" maxlength="32" enterkeyhint="next" required', '5 to 32 letters, numbers or . _ @ - <span lang="fil">5 hanggang 32 letra, numero o . _ @ -</span>')
    . '<div class="s-row">'
    . $field('password', 'Password', 'Password', 'autocomplete="new-password" minlength="' . Signup::MIN_PASSWORD . '" enterkeyhint="next" required', 'At least ' . Signup::MIN_PASSWORD . ' characters. <span lang="fil">Hindi bababa sa ' . Signup::MIN_PASSWORD . ' karakter.</span>', 'password')
    . $field('password2', 'Repeat the password', 'Ulitin ang password', 'autocomplete="new-password" enterkeyhint="go" required', '', 'password')
    . '</div>'
    . '<div class="s-limits"><b>The free plan</b> <span lang="fil">(Ang libreng plan)</span><ul>'
    . '<li>Register, Inventory and reports only <span lang="fil">(Kahera, Imbentaryo at mga report lang)</span></li>'
    . '<li>' . $l['branches'] . ' branch, ' . $l['people'] . ' people who sign in <span lang="fil">(' . $l['branches'] . ' branch, ' . $l['people'] . ' taong mag-log in)</span></li>'
    . '<li>' . $l['items'] . ' items, ' . $l['sales_a_month'] . ' sales a month <span lang="fil">(' . $l['items'] . ' item, ' . $l['sales_a_month'] . ' benta bawat buwan)</span></li>'
    . '<li>No apps, browser only <span lang="fil">(Walang app, browser lang)</span></li>'
    . '<li>Receipts are not official BIR receipts <span lang="fil">(Hindi opisyal na resibo ng BIR ang mga resibo)</span></li></ul>'
    . '<p style="margin:0">The full plan lifts all of this. <span lang="fil">Inaalis ng buong plan ang lahat ng ito.</span></p></div>'
    . '<div class="s-f"><label class="s-agree" for="f-agree"><input id="f-agree" name="agree" type="checkbox" value="1" required' . (($in['agree'] ?? '') !== '' ? ' checked' : '') . (isset($errors['agree']) ? ' aria-invalid="true" aria-describedby="e-agree"' : '') . '>'
    . '<span>I agree to the free plan\'s limits<small lang="fil">Sumasang-ayon ako sa mga limitasyon ng libreng plan</small></span></label>'
    . (isset($errors['agree']) ? '<p class="s-err" id="e-agree">' . e($errors['agree']) . '</p>' : '') . '</div>'
    . '<div class="s-act"><button class="h-btn h-primary" type="submit" id="s-send">' . icon('send') . '<span id="s-send-text">Send me the link<small lang="fil">Ipadala ang link</small></span></button>'
    . '<a class="h-btn h-secondary" href="/">' . icon('home') . '<span>Cancel<small lang="fil">Kanselahin</small></span></a></div>'
    . '</form>';
$script = <<<'JS'
(function () {
  // the address as the person types the shop's name, and a live preview; then "sending" so a second press does nothing
  var company = document.getElementById('f-company'), slug = document.getElementById('f-slug');
  var prev = document.getElementById('s-prev-slug'), touched = slug.value !== '';
  function clean(v) { return v.toLowerCase().replace(/[^a-z0-9-]+/g, '-').replace(/^-+/, '').replace(/-{2,}/g, '-').slice(0, 40); }
  function show() { prev.textContent = slug.value.replace(/-+$/, '') || 'your-shop'; }
  slug.addEventListener('input', function () { touched = true; var c = clean(slug.value); if (c !== slug.value) slug.value = c; show(); });
  company.addEventListener('input', function () { if (!touched) { slug.value = clean(company.value).replace(/-+$/, ''); show(); } });
  show();
  var form = document.getElementById('s-form'), btn = document.getElementById('s-send');
  form.addEventListener('submit', function () {
    slug.value = slug.value.replace(/-+$/, '');
    btn.disabled = true;
    document.getElementById('s-send-text').innerHTML = 'Sending…<small lang="fil">Ipinapadala…</small>';
  });
  window.addEventListener('pageshow', function () { btn.disabled = false; });
  var bad = form.querySelector('[aria-invalid=true]'); if (bad) bad.focus();
})();
JS;
page('Open a free shop', $form, $script);
