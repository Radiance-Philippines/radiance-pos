<?php
/*
 * The time clock on the branch's PC (#173, modules/clock): the branch, the time, the QR (new every 30 seconds, asked
 * from the server: clock/qr), how long it has left, and what to do. A page of its own, full screen, no one signed in;
 * dark or light as the PC is; soft and round. The QR's asking and drawing: ts/rpos-clock.ts (#202) and rpos-qr.js.
 * $device (core/TimeClock::this_pc)
 * While phones can't time in (#344, core/TimeClock::PHONES_PAUSED): the branch, and that it's paused, with no QR and
 * nothing asked of the server
 */
$rpos_paused = \Radiance\TimeClock::PHONES_PAUSED;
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
    .paused { margin: 8px 0 0; font-size: clamp(22px, 2.6vw, 30px); font-weight: 700; color: var(--brand); }
</style>
<?php if (!$rpos_paused) : ?>
<script src="<?php echo rpos_asset('js/lib/qrcode.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-qr.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-clock.js'); ?>" defer></script>
<?php endif; ?>
</head>
<body>
<?php if ($rpos_paused) : ?>
<main role="status" data-rpos-clock-paused>
    <h1><?php echo rpos_t('rpos_clock_kiosk_title'); ?></h1>
    <p class="branch"><?php echo rpos_e($rpos_branch); ?><?php echo $device['name'] !== '' ? ' · ' . rpos_e($device['name']) : ''; ?></p>
    <p class="paused"><?php echo rpos_t('rpos_clock_paused_title'); ?></p>
    <p class="how"><?php echo rpos_t('rpos_clock_paused'); ?></p>
</main>
<?php else : ?>
<main data-rpos-clock="<?php echo rpos_e(rpos_url('clock/qr')); ?>" data-rpos-clock-reload>
    <h1><?php echo rpos_t('rpos_clock_kiosk_title'); ?></h1>
    <p class="branch"><?php echo rpos_e($rpos_branch); ?><?php echo $device['name'] !== '' ? ' · ' . rpos_e($device['name']) : ''; ?></p>
    <div class="time" data-rpos-clock-time>&nbsp;</div>
    <div class="qr" data-rpos-qr="" role="img" aria-label="<?php echo rpos_t('rpos_clock_qr_label'); ?>"></div>
    <div class="bar" aria-hidden="true"><span data-rpos-clock-bar style="width: 100%"></span></div>
    <p class="how"><?php echo rpos_t('rpos_clock_kiosk_how'); ?></p>
    <p class="how off" data-rpos-clock-off hidden><?php echo rpos_t('rpos_clock_kiosk_off'); ?></p>
</main>
<?php endif; ?>
</body>
</html>
