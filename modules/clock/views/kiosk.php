<?php
/*
 * The time clock on the branch's PC (#173, modules/clock): the branch, the time, the QR (new every 30 seconds, asked
 * from the server: clock/qr), how long it has left, and what to do. A page of its own, full screen, no one signed in;
 * dark or light as the PC is; soft and round. $device (core/TimeClock::device)
 */
$rpos_branch = (string) ($this->db->value('SELECT location_name FROM {stock_locations} WHERE location_id = :l', ['l' => $device['location_id']]) ?? '');
?><!doctype html>
<html lang="<?php echo rpos_e(substr(\Radiance\Lang::code(), 0, 2)); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo rpos_t('rpos_clock_title'); ?> · <?php echo rpos_e($rpos_branch); ?></title>
<style>
    :root { color-scheme: light dark; --ink: #1c1917; --muted: #57534e; --page: #fafaf9; --card: #fff; --line: #e7e5e4; --brand: #d97706; }
    @media (prefers-color-scheme: dark) { :root { --ink: #f5f5f4; --muted: #d6d3d1; --page: #0c0a09; --card: #1c1917; --line: #292524; --brand: #fbbf24; } }
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 18px/1.5 "Source Sans 3", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: radial-gradient(ellipse at 50% 110%, rgba(251, 191, 36, .25), transparent 60%), var(--page); }
    main { display: grid; gap: 12px; justify-items: center; padding: 16px; text-align: center; }
    h1 { margin: 0; font-size: clamp(24px, 3.4vw, 40px); }
    .branch { margin: -8px 0 0; font-size: clamp(17px, 2.2vw, 24px); color: var(--muted); }
    .time { font-size: clamp(32px, 5vw, 64px); font-weight: 700; line-height: 1.1; letter-spacing: .02em; }
    .qr { width: min(50vmin, 480px); height: min(50vmin, 480px); padding: 16px; background: #fff; border: 1px solid var(--line); border-radius: 32px; box-shadow: 0 20px 60px -20px rgba(0, 0, 0, .35); }
    .qr svg { display: block; width: 100%; height: 100%; }
    .bar { width: min(50vmin, 480px); height: 10px; overflow: hidden; background: var(--line); border-radius: 999px; }
    .bar span { display: block; height: 100%; background: linear-gradient(90deg, #fbbf24, #ea580c); border-radius: 999px; transition: width 1s linear; }
    .how { max-width: 34em; margin: 0; color: var(--muted); }
    .off { color: #e11d48; font-weight: 600; }
</style>
<script src="<?php echo rpos_asset('js/lib/qrcode.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-qr.js'); ?>" defer></script>
</head>
<body>
<main data-rpos-clock="<?php echo rpos_e(rpos_url('clock/qr')); ?>">
    <h1><?php echo rpos_t('rpos_clock_kiosk_title'); ?></h1>
    <p class="branch"><?php echo rpos_e($rpos_branch); ?><?php echo $device['name'] !== '' ? ' · ' . rpos_e($device['name']) : ''; ?></p>
    <div class="time" data-rpos-clock-time>&nbsp;</div>
    <div class="qr" data-rpos-qr="" role="img" aria-label="<?php echo rpos_t('rpos_clock_qr_label'); ?>"></div>
    <div class="bar" aria-hidden="true"><span data-rpos-clock-bar style="width: 100%"></span></div>
    <p class="how"><?php echo rpos_t('rpos_clock_kiosk_how'); ?></p>
    <p class="how off" data-rpos-clock-off hidden><?php echo rpos_t('rpos_clock_kiosk_off'); ?></p>
</main>
<script>
/* the QR from the server, again before its window ends (the PC's own clock doesn't count); ES5 for old PCs */
(function () {
    'use strict';
    var root = document.querySelector('[data-rpos-clock]');
    var box = root.querySelector('[data-rpos-qr]');
    var bar = root.querySelector('[data-rpos-clock-bar]');
    var time = root.querySelector('[data-rpos-clock-time]');
    var off = root.querySelector('[data-rpos-clock-off]');
    var left = 0;
    var ask = function () {
        var x = new XMLHttpRequest();
        x.open('GET', root.getAttribute('data-rpos-clock'), true);
        x.onload = function () {
            var r = null;
            try { r = JSON.parse(x.responseText); } catch (e) {}
            if (x.status !== 200 || !r || !r.ok) { off.hidden = false; if (x.status === 403) { location.reload(); } setTimeout(ask, 10000); return; }
            off.hidden = true;
            box.setAttribute('data-rpos-qr', r.qr);
            time.textContent = r.time;
            left = r.left;
            bar.style.width = (100 * left / 30) + '%';
            setTimeout(ask, Math.max(1, left) * 1000 + 300);
        };
        x.onerror = function () { off.hidden = false; setTimeout(ask, 10000); };
        x.send();
    };
    setInterval(function () { if (left > 0) { left -= 1; bar.style.width = (100 * left / 30) + '%'; } }, 1000);
    ask();
}());
</script>
</body>
</html>
