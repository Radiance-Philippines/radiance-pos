<?php
declare(strict_types=1);
/*
 * posv3.radianceph.com's own home page (owner, 2026-12-07: "gumawa ka ng posv3 homepage", "kasama ang apk at windows
 * downloads"; then "parang hindi informative ang posv3 home walang open your shop? paikutin ang rays ni sinag. at
 * sumunod sa current season / event ang mascot. payagan ang free tier na limited lang ang free"). deploy/site.sh
 * installs it as public_html/index.php; deploy/site/htaccess makes it the site root's index. The shops' own folders
 * keep their own index.php.
 * - "Open your free shop" goes to /signup/ (deploy/site/signup: the free plan, docs/SIGNUP.md); "Sign in to your shop"
 *   goes to the shop's own address.
 * - Sinag is the shops' own (modules/templates/views/sinag.php, core/SinagSeason): today's season or event from
 *   radianceph's calendar, the ray ring turning (public/css/rpos-sinag-motion.css; none for reduced motion), drawn from
 *   the release the paying shops run (core/current) through the /_rpos link site.sh makes to its public folder. When
 *   that cannot be read, the still Sinag (sinag-160.webp) stands in, so the page never breaks.
 * - The free plan's limits are the ones core/Plan enforces (docs/FREE-PLAN.md).
 * - The app downloads come from the apps' own update manifests (downloads.radianceph.com), never a version by hand.
 */
header('Cache-Control: no-cache'); // public, but the season and the release change it (PERFORMANCE_BLUEPRINT.md §3)

$h_sinag = '';
$h_season = null;
$h_css = [];
$h_js = '';
try {
    // the account's home: HOME on the command line; the web server's PHP has none, so the page's own place
    // (<home>/domains/<site>/public_html/index.php) gives it
    $h_core = rtrim((string) (getenv('HOME') ?: dirname(__DIR__, 3)), '/') . '/radiance-pos/core/current/';
    if (!is_file($h_core . 'core/SinagSeason.php') || !is_file($h_core . 'modules/templates/views/sinag.php') || !is_dir(__DIR__ . '/_rpos')) {
        throw new RuntimeException('no release to draw Sinag from');
    }
    defined('APPPATH') || define('APPPATH', $h_core);
    defined('BASE_URL') || define('BASE_URL', '/_rpos/');
    require_once $h_core . 'core/helpers.php';
    require_once $h_core . 'core/SinagSeason.php';
    $rpos_sinag = ['size' => 176, 'season' => 'auto'];
    ob_start();
    require $h_core . 'modules/templates/views/sinag.php';
    $h_sinag = (string) ob_get_clean();
    $h_slug = \Radiance\SinagSeason::today();
    $h_season = $h_slug !== null ? (\Radiance\SinagSeason::season($h_slug)['name'] ?? null) : null;
    $h_css = [rpos_asset('css/rpos-sinag.css'), rpos_asset('css/rpos-sinag-motion.css')];
    $h_js = rpos_asset('js/rpos-sinag.js');
} catch (Throwable $e) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    error_log('posv3 home: Sinag still: ' . $e->getMessage());
    $h_sinag = '';
}
$h = static fn (?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Radiance POS · Radiance Innovation Centers in the Philippines</title>
<meta name="description" content="Radiance POS: the point of sale for Philippine pharmacies and stores. Open a free shop today, sign in to yours, or get the Android and Windows apps.">
<link rel="canonical" href="https://posv3.radianceph.com/">
<?php foreach ($h_css as $h_href) : ?><link rel="stylesheet" href="<?php echo $h($h_href); ?>">
<?php endforeach; ?>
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
.h-hero{display:grid;grid-template-columns:1fr auto;gap:2rem;align-items:center;margin-top:2.5rem}
.h-sun{width:11rem;height:11rem}
.h-eyebrow{margin:0;font-size:.8rem;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#0369a1}
h1{margin:.4rem 0 0;font-size:2.4rem;line-height:1.1;letter-spacing:-.02em}
.h-fil{margin:.4rem 0 0;font-size:1.1rem;color:#475569;font-weight:600}
.h-lead{margin:1rem 0 0;color:#334155;font-size:1.02rem;line-height:1.6;max-width:36rem}
.h-card{background:#fff;border:1px solid #e2e8f0;border-radius:1.25rem;box-shadow:0 1px 2px rgba(15,23,42,.04),0 12px 32px -12px rgba(15,23,42,.12);padding:1.5rem}
.h-open{margin-top:2rem}
.h-open h2,.h-apps h2{margin:0;font-size:1.15rem}
.h-open h2 small,.h-apps h2 small{display:block;font-size:.9rem;font-weight:600;color:#64748b;margin-top:.15rem}
.h-form{display:flex;flex-wrap:wrap;gap:.6rem;margin-top:1rem;align-items:stretch}
.h-field{flex:1 1 18rem;display:flex;align-items:center;border:1px solid #cbd5e1;border-radius:.7rem;background:#fff;overflow:hidden}
.h-field:focus-within{outline:3px solid #7dd3fc;outline-offset:2px;border-color:#0369a1}
.h-field span{padding:0 0 0 .85rem;color:#64748b;font-size:1rem;white-space:nowrap}
.h-field input{flex:1;min-width:6rem;border:0;outline:0;padding:.7rem .85rem .7rem .1rem;font:inherit;font-size:1rem;color:#0f172a;background:transparent}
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
.h-apps{margin-top:2.5rem}
.h-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:1rem;margin-top:1rem}
.h-app{display:flex;flex-direction:column}
.h-app svg.h-icon{color:#0369a1}
.h-app h3{margin:.75rem 0 0;font-size:1.05rem}
.h-app p{margin:.4rem 0 0;color:#475569;font-size:.92rem;line-height:1.5}
.h-app p[lang=fil]{color:#64748b;flex:1}
.h-app .h-btn{margin-top:1rem;align-self:flex-start}
.h-fine{margin:.6rem 0 0;font-size:.78rem;color:#64748b}
.h-soon{margin-top:1rem;align-self:flex-start;display:inline-flex;flex-direction:column;padding:.4rem .8rem;border-radius:999px;background:#f1f5f9;border:1px solid #e2e8f0;font-size:.85rem;font-weight:600}
.h-soon small{font-weight:500;color:#64748b;font-size:.75rem}
.h-example{display:inline-block;padding:.05rem .4rem;border-radius:.4rem;background:#f1f5f9;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.85em;word-break:break-all}
.h-more{display:flex;flex-wrap:wrap;gap:.6rem;margin-top:2rem}
footer{padding:1.5rem 1rem;text-align:center;font-size:.8rem;color:#94a3b8}
@media (max-width:52rem){.h-grid{grid-template-columns:1fr}}
@media (max-width:36rem){.h-hero{grid-template-columns:1fr}.h-sun{width:7rem;height:7rem}h1{font-size:1.9rem}.h-form .h-btn{width:100%}.h-more .h-btn{width:100%}}

.h-top .h-btn{min-height:2.5rem}
.h-ctas{display:flex;flex-wrap:wrap;gap:.6rem;margin-top:1.5rem}
.h-sunbox{display:flex;flex-direction:column;align-items:center;gap:.5rem}
.h-sunbox .rpos-sinag{--rpos-sinag-size:11rem}
.h-season{margin:0;font-size:.8rem;color:#64748b;text-align:center}
.h-sec{margin-top:3rem}
.h-sec>h2{margin:0;font-size:1.5rem;letter-spacing:-.01em}
.h-sec>h2 small{display:block;font-size:1rem;font-weight:600;color:#64748b;margin-top:.15rem}
.h-sec>p{margin:.5rem 0 0;color:#475569;max-width:40rem;line-height:1.6}
.h-feats{display:grid;grid-template-columns:repeat(3,1fr);gap:1rem;margin-top:1.25rem}
.h-feat .h-icon{color:#0369a1}
.h-feat h3{margin:.75rem 0 0;font-size:1.05rem}
.h-feat h3 small{display:block;font-size:.85rem;font-weight:600;color:#64748b}
.h-feat p{margin:.4rem 0 0;color:#475569;font-size:.92rem;line-height:1.5}
.h-feat p[lang=fil]{color:#64748b}
.h-plans{margin-top:1.25rem;padding:0;overflow-x:auto}
.h-plans table{width:100%;border-collapse:collapse;font-size:.92rem;min-width:34rem}
.h-plans th,.h-plans td{padding:.8rem 1rem;border-bottom:1px solid #e2e8f0;text-align:left;vertical-align:middle}
.h-plans tbody tr:last-child th,.h-plans tbody tr:last-child td{border-bottom:0}
.h-plans thead th{font-size:1rem;background:#f8fafc}
.h-plans thead th small,.h-plans tbody th small{display:block;font-weight:500;color:#64748b;font-size:.8rem}
.h-plans tbody th{font-weight:600}
.h-plans td{width:11rem}
.h-plans tfoot td{border-bottom:0;padding-top:1rem;padding-bottom:1rem}
.h-yes{color:#15803d}.h-no{color:#94a3b8}
.h-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.h-plan-note{margin:.75rem 0 0;font-size:.85rem;color:#64748b}
@media (max-width:52rem){.h-feats{grid-template-columns:1fr 1fr}}
@media (max-width:36rem){.h-top{flex-wrap:nowrap}.h-top .h-btn small{display:none}.h-top .h-btn{padding:.5rem .8rem}.h-feats{grid-template-columns:1fr}.h-ctas .h-btn{width:100%}.h-sunbox .rpos-sinag{--rpos-sinag-size:7rem}.h-sunbox{order:-1}}
</style>
</head>
<body>
<main>
  <div class="h-top">
    <a class="h-brand" href="https://radianceph.com/" aria-label="Radiance Innovation Centers in the Philippines">
      <svg viewBox="0 0 32 32" aria-hidden="true"><defs><linearGradient id="nf-beam" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#F38A35"/><stop offset="1" stop-color="#F38A35" stop-opacity="0.35"/></linearGradient></defs><path fill="#0f172a" fill-rule="evenodd" d="M5 4.3A1.3 1.3 0 0 1 6.3 3h10.5a7.6 7.6 0 0 1 0 15.2h-6.6v9.5A1.3 1.3 0 0 1 8.9 29H6.3A1.3 1.3 0 0 1 5 27.7zm5.2 3.6v5.4h6.6a2.7 2.7 0 0 0 0-5.4z"/><path d="M12.6 18.2h3.9L29.5 29H18.2z" fill="url(#nf-beam)"/></svg>
      <span aria-hidden="true"><b>adiance Innovation Centers</b><small>in the Philippines</small></span>
    </a>
    <a class="h-btn h-secondary" href="#sign-in"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10 17 5-5-5-5"/><path d="M15 12H3"/><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/></svg><span>Sign in<small lang="fil">Mag-log in</small></span></a>
  </div>

  <section class="h-hero" aria-labelledby="h-title">
    <div>
      <p class="h-eyebrow">Radiance POS</p>
      <h1 id="h-title">The point of sale behind the counter.</h1>
      <p class="h-fil" lang="fil">Ang POS sa likod ng counter.</p>
      <p class="h-lead">The register, stock and reports for Philippine pharmacies and stores, made and hosted by Radiance. Start free today in any browser; move to the full plan when your shop grows.</p>
      <p class="h-lead" lang="fil">Ang Kahera, Imbentaryo at mga report para sa mga botika at tindahan sa Pilipinas, gawa at pinapatakbo ng Radiance. Magsimula nang libre ngayon sa kahit anong browser; lumipat sa full plan kapag lumaki na ang shop.</p>
      <div class="h-ctas">
        <a class="h-btn h-primary" href="/signup/"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 21v-5a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v5"/><path d="M17.774 10.31a1.12 1.12 0 0 0-1.549 0 2.5 2.5 0 0 1-3.451 0 1.12 1.12 0 0 0-1.548 0 2.5 2.5 0 0 1-3.452 0 1.12 1.12 0 0 0-1.549 0 2.5 2.5 0 0 1-3.77-3.248l2.889-4.184A2 2 0 0 1 7 2h10a2 2 0 0 1 1.653.873l2.895 4.192a2.5 2.5 0 0 1-3.774 3.244"/><path d="M4 10.95V19a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8.05"/></svg><span>Open your free shop<small lang="fil">Magbukas ng libreng shop</small></span></a>
        <a class="h-btn h-secondary" href="#sign-in"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10 17 5-5-5-5"/><path d="M15 12H3"/><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/></svg><span>Sign in to your shop<small lang="fil">Mag-log in sa inyong shop</small></span></a>
      </div>
    </div>
    <div class="h-sunbox">
<?php if ($h_sinag !== '') : ?>
      <?php echo $h_sinag; ?>
<?php if ($h_season !== null) : ?>      <p class="h-season">Sinag is ready for <?php echo $h($h_season); ?></p>
<?php endif; ?>
<?php else : ?>
      <img class="h-sun" src="/sinag-160.webp" width="160" height="160" alt="" aria-hidden="true">
<?php endif; ?>
    </div>
  </section>

  <section class="h-sec" aria-labelledby="h-does-title">
    <h2 id="h-does-title">What it does<small lang="fil">Ano ang kaya nito</small></h2>
    <div class="h-feats">
      <div class="h-card h-feat"><svg class="h-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="14" x="2" y="3" rx="2"/><path d="M8 21h8"/><path d="M12 17v4"/></svg><h3>The register<small lang="fil">Kahera</small></h3><p>Ring up sales with a list or product tiles, take cash, and print the receipt.</p><p lang="fil">Mag-benta gamit ang listahan o mga tile ng produkto, tumanggap ng cash, at mag-print ng resibo.</p></div>
      <div class="h-card h-feat"><svg class="h-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 21.73a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73z"/><path d="M12 22V12"/><path d="m3.3 7 8.7 5 8.7-5"/></svg><h3>Stock<small lang="fil">Imbentaryo</small></h3><p>Items, prices, deliveries and counts, with what is running low.</p><p lang="fil">Mga item, presyo, deliveries at bilang, pati ang mga paubos na.</p></div>
      <div class="h-card h-feat"><svg class="h-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v16a2 2 0 0 0 2 2h16"/><path d="M18 17V9"/><path d="M13 17V5"/><path d="M8 17v-3"/></svg><h3>Reports<small lang="fil">Mga report</small></h3><p>The day's sales, the cash count and what sold, per branch.</p><p lang="fil">Ang benta ng araw, ang bilang ng cash at ang nabenta, bawat branch.</p></div>
      <div class="h-card h-feat"><svg class="h-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg><h3>Your people<small lang="fil">Tauhan</small></h3><p>Each person signs in with their own account, and sees only what they are allowed to.</p><p lang="fil">Bawat tao ay may sariling sign-in, at nakikita lang ang puwede sa kanila.</p></div>
      <div class="h-card h-feat"><svg class="h-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 12h-5"/><path d="M15 8h-5"/><path d="M19 17V5a2 2 0 0 0-2-2H4"/><path d="M8 21h12a2 2 0 0 0 2-2v-1a1 1 0 0 0-1-1H11a1 1 0 0 0-1 1v1a2 2 0 1 1-4 0V5a2 2 0 1 0-4 0v2a1 1 0 0 0 1 1h3"/></svg><h3>BIR books<small lang="fil">Mga libro ng BIR</small></h3><p>Official receipts, the Z reading and the BIR books, on the full plan.</p><p lang="fil">Opisyal na resibo, Z reading at mga libro ng BIR, sa full plan.</p></div>
      <div class="h-card h-feat"><svg class="h-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 2v4"/><path d="m16.2 7.8 2.9-2.9"/><path d="M18 12h4"/><path d="m16.2 16.2 2.9 2.9"/><path d="M12 18v4"/><path d="m4.9 19.1 2.9-2.9"/><path d="M2 12h4"/><path d="m4.9 4.9 2.9 2.9"/></svg><h3>Hosted for you<small lang="fil">Kami ang bahala</small></h3><p>No server in the back room: we run it, keep backups and answer when you need help.</p><p lang="fil">Walang server na aalagaan: kami ang nagpapatakbo, nagba-backup at tumutulong.</p></div>
    </div>
  </section>

  <section class="h-sec" id="plans" aria-labelledby="h-plans-title">
    <h2 id="h-plans-title">Free and full plans<small lang="fil">Libre at full plan</small></h2>
    <p>Start free with one branch. Your data stays when you move to the full plan. <span lang="fil">Magsimula nang libre sa isang branch. Hindi mawawala ang data kapag lumipat sa full plan.</span></p>
    <div class="h-card h-plans">
      <table>
        <thead><tr><th scope="col"><span class="h-sr">What you get</span></th><th scope="col">Free<small lang="fil">Libre</small></th><th scope="col">Full plan<small lang="fil">Full plan</small></th></tr></thead>
        <tbody>
          <tr><th scope="row">Kahera, Imbentaryo and reports<small lang="fil">Kahera, Imbentaryo at mga report</small></th><td><svg class="h-yes" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><span class="h-sr">Yes</span></td><td><svg class="h-yes" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><span class="h-sr">Yes</span></td></tr>
          <tr><th scope="row">Branches<small lang="fil">Mga branch</small></th><td>1</td><td>As many as you need</td></tr>
          <tr><th scope="row">People who sign in<small lang="fil">Mga taong nagsa-sign in</small></th><td>2</td><td>As many as you need</td></tr>
          <tr><th scope="row">Items<small lang="fil">Mga item</small></th><td>300</td><td>No limit</td></tr>
          <tr><th scope="row">Sales a month<small lang="fil">Benta bawat buwan</small></th><td>500</td><td>No limit</td></tr>
          <tr><th scope="row">E-wallets, gift cards, kits, invoices, expenses, supplier orders, chat, notices, time clock<small lang="fil">E-wallet, gift card, kit, invoice, gastos, order sa supplier, chat, paalala, time clock</small></th><td><svg class="h-no" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg><span class="h-sr">No</span></td><td><svg class="h-yes" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><span class="h-sr">Yes</span></td></tr>
          <tr><th scope="row">Android and Windows apps<small lang="fil">Android at Windows na app</small></th><td><svg class="h-no" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg><span class="h-sr">No</span></td><td><svg class="h-yes" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><span class="h-sr">Yes</span></td></tr>
          <tr><th scope="row">Official BIR receipts and books<small lang="fil">Opisyal na resibo at libro ng BIR</small></th><td><svg class="h-no" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg><span class="h-sr">No</span></td><td><svg class="h-yes" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><span class="h-sr">Yes</span></td></tr>
          <tr><th scope="row">Setup and training from Radiance<small lang="fil">Setup at training mula sa Radiance</small></th><td><svg class="h-no" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg><span class="h-sr">No</span></td><td><svg class="h-yes" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><span class="h-sr">Yes</span></td></tr>
        </tbody>
        <tfoot><tr><td></td><td><a class="h-btn h-primary" href="/signup/"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 21v-5a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v5"/><path d="M17.774 10.31a1.12 1.12 0 0 0-1.549 0 2.5 2.5 0 0 1-3.451 0 1.12 1.12 0 0 0-1.548 0 2.5 2.5 0 0 1-3.452 0 1.12 1.12 0 0 0-1.549 0 2.5 2.5 0 0 1-3.77-3.248l2.889-4.184A2 2 0 0 1 7 2h10a2 2 0 0 1 1.653.873l2.895 4.192a2.5 2.5 0 0 1-3.774 3.244"/><path d="M4 10.95V19a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8.05"/></svg><span>Open free<small lang="fil">Magbukas</small></span></a></td><td><a class="h-btn h-secondary" href="mailto:hello@radianceph.com?subject=Radiance%20POS%20full%20plan"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg><span>Talk to us<small lang="fil">Kausapin kami</small></span></a></td></tr></tfoot>
      </table>
    </div>
    <p class="h-plan-note">A free shop's receipts say "This is not an official receipt". For BIR-registered receipts, use the full plan. <span lang="fil">Ang resibo ng libreng shop ay may nakasulat na "Hindi ito opisyal na resibo". Para sa resibong rehistrado sa BIR, gamitin ang full plan.</span></p>
  </section>

  <section class="h-card h-open h-sec" id="sign-in" aria-labelledby="h-open-title">
    <h2 id="h-open-title">Sign in to your shop<small lang="fil">Mag-log in sa inyong shop</small></h2>
    <form class="h-form" id="h-form" novalidate>
      <label class="h-field" for="h-shop">
        <span aria-hidden="true">posv3.radianceph.com/</span>
        <input id="h-shop" name="shop" type="text" inputmode="url" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" enterkeyhint="go" placeholder="your-shop" aria-label="Your shop's name in its address" aria-describedby="h-shop-note h-shop-err" maxlength="64">
      </label>
      <button class="h-btn h-primary" type="submit"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10 17 5-5-5-5"/><path d="M15 12H3"/><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/></svg><span>Go to my shop<small lang="fil">Pumunta sa shop</small></span></button>
    </form>
    <p class="h-note" id="h-shop-note">Your shop's address is on your sign-in page and in the e-mail we sent when your shop was made. <span lang="fil">Nasa sign-in page po ninyo ito at sa e-mail na ipinadala namin noong ginawa ang inyong shop.</span></p>
    <p class="h-err" id="h-shop-err" role="alert" hidden></p>
  </section>

  <section class="h-apps h-sec" aria-labelledby="h-apps-title">
    <h2 id="h-apps-title">Get the apps<small lang="fil">I-download ang mga app</small></h2>
    <p>The apps are part of the full plan. <span lang="fil">Kasama ang mga app sa full plan.</span></p>
    <div class="h-grid">
      <div class="h-card h-app" id="h-android">
        <svg class="h-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="14" height="20" x="5" y="2" rx="2" ry="2"/><path d="M12 18h.01"/></svg>
        <h3>Android</h3>
        <p>For phones and tablets: the register, Office and reports.</p>
        <p lang="fil">Para sa phone at tablet: ang Kahera, Office at mga report.</p>
        <div data-slot="action"><span class="h-soon">Checking…<small lang="fil">Tinitingnan…</small></span></div>
      </div>
      <div class="h-card h-app" id="h-windows">
        <svg class="h-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 5a2 2 0 0 1 2 2v8.526a2 2 0 0 0 .212.897l1.068 2.127a1 1 0 0 1-.9 1.45H3.62a1 1 0 0 1-.9-1.45l1.068-2.127A2 2 0 0 0 4 15.526V7a2 2 0 0 1 2-2z"/><path d="M20.054 15.987H3.946"/></svg>
        <h3>Windows</h3>
        <p>For the counter PC.</p>
        <p lang="fil">Para sa PC sa counter.</p>
        <div data-slot="action"><span class="h-soon">Checking…<small lang="fil">Tinitingnan…</small></span></div>
      </div>
      <div class="h-card h-app">
        <svg class="h-icon" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/></svg>
        <h3>Any browser</h3>
        <p>Nothing to install: open your shop's address, like <span class="h-example">posv3.radianceph.com/your-shop/</span></p>
        <p lang="fil">Walang ii-install: buksan lang po ang address ng inyong shop.</p>
        <a class="h-btn h-secondary" href="#sign-in"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10 17 5-5-5-5"/><path d="M15 12H3"/><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/></svg><span>Sign in to your shop<small lang="fil">Mag-log in sa shop</small></span></a>
      </div>
    </div>
  </section>

  <div class="h-more">
    <a class="h-btn h-secondary" href="https://radianceph.com/pos/"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg><span>About Radiance POS<small lang="fil">Tungkol sa Radiance POS</small></span></a>
    <a class="h-btn h-secondary" href="https://academy.radianceph.com/"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.42 10.922a1 1 0 0 0-.019-1.838L12.83 5.18a2 2 0 0 0-1.66 0L2.6 9.08a1 1 0 0 0 0 1.832l8.57 3.908a2 2 0 0 0 1.66 0z"/><path d="M22 10v6"/><path d="M6 12.5V16a6 3 0 0 0 12 0v-3.5"/></svg><span>Learn it in Radiance Academy<small lang="fil">Pag-aralan sa Radiance Academy</small></span></a>
    <a class="h-btn h-secondary" href="mailto:support@radianceph.com"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg><span>Ask us for help<small lang="fil">Humingi ng tulong</small></span></a>
  </div>
</main>
<footer>© Radiance Innovation Centers in the Philippines</footer>
<?php if ($h_js !== '') : ?><script src="<?php echo $h($h_js); ?>" defer></script>
<?php endif; ?>
<script>
(function () {
  // Sign in to your shop: the name as it appears in the address (letters, digits, - and _), then that shop's own page
  var form = document.getElementById('h-form');
  var input = document.getElementById('h-shop');
  var err = document.getElementById('h-shop-err');
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var v = (input.value || '').trim().replace(/^https?:\/\//i, '').replace(/^posv3\.radianceph\.com\/?/i, '').replace(/\/.*$/, '').toLowerCase();
    if (!/^[a-z0-9][a-z0-9_-]{0,63}$/.test(v)) {
      err.textContent = 'Type your shop\'s name as it is in its address, like your-shop. / I-type po ang pangalan ng shop gaya ng nasa address nito.';
      err.hidden = false;
      input.setAttribute('aria-invalid', 'true');
      input.focus();
      return;
    }
    err.hidden = true;
    input.removeAttribute('aria-invalid');
    window.location.href = '/' + encodeURIComponent(v) + '/';
  });

  // The apps: what their update manifests say today
  var icon = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3"/><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/></svg>';
  var ANDROID = { 24: '7', 26: '8', 28: '9', 29: '10', 30: '11', 31: '12', 33: '13', 34: '14' };
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function soon(slot) { slot.innerHTML = '<span class="h-soon">Coming soon<small lang="fil">Malapit na</small></span>'; }
  function app(id, manifest, label, labelFil, fine) {
    var slot = document.querySelector('#' + id + ' [data-slot=action]');
    fetch(manifest, { cache: 'no-store' }).then(function (r) { if (r.status === 404) return null; if (!r.ok) throw new Error(String(r.status)); return r.json(); }).then(function (m) {
      var file = m && (m.apk || m.installer || m.url);
      if (!m || typeof m.version !== 'string' || typeof file !== 'string' || file.indexOf('https://') !== 0) { soon(slot); return; }
      var parts = ['Version ' + esc(m.version)];
      if (typeof m.size === 'number') parts.push(Math.round(m.size / 1e6) + ' MB');
      var f = fine(m); if (f) parts.push(f);
      slot.innerHTML = '<a class="h-btn h-primary" href="' + esc(file) + '" download>' + icon + '<span>' + label + '<small lang="fil">' + labelFil + '</small></span></a><p class="h-fine">' + parts.join(' · ') + '</p>';
    }).catch(function () {
      // a missing manifest's 404 carries no CORS header, so it fails like a network error: online means not out yet
      if (navigator.onLine !== false) { soon(slot); return; }
      // offline: not "coming soon", just not known right now
      slot.innerHTML = '<a class="h-btn h-secondary" href="https://radianceph.com/pos/#download">' + icon + '<span>See the downloads<small lang="fil">Tingnan ang mga download</small></span></a>';
    });
  }
  app('h-android', 'https://downloads.radianceph.com/radiance-pos-android/latest.json', 'Download the APK', 'I-download ang APK',
    function (m) { return ANDROID[m.minAndroid] ? 'Android ' + ANDROID[m.minAndroid] + ' or newer' : ''; });
  app('h-windows', 'https://downloads.radianceph.com/radiance-pos-windows/latest.json', 'Download for Windows', 'I-download para sa Windows',
    function () { return 'Windows 10 or 11'; });
})();
</script>
</body>
</html>
