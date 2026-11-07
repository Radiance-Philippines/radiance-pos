<?php
/*
 * The certificate (#162), a page of its own to print (A4 landscape): the person's name, Certified Radiance <role>, the
 * shop, the day, its number, Sinag. $name, $role, $earned, $shop, $number.
 */
$rpos_role_name = \Radiance\Lang::line('rpos_cert_role_' . $role);
$rpos_day = date(\Radiance\AppConfig::get('dateformat', 'm/d/Y'), strtotime($earned) ?: time());
?><!doctype html>
<html lang="<?php echo rpos_e(\Radiance\Lang::code()); ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo rpos_t('rpos_cert_certificate_title'); ?> · <?php echo rpos_e($name); ?></title>
    <link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-sinag.css')); ?>">
    <link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-cert.css')); ?>">
</head>
<body class="rpos-cert-paper-body">
    <p class="rpos-cert-paper-print"><button type="button" onclick="window.print()"><svg class="rpos-print-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align: -3px; margin-right: 6px"><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6"/><rect x="6" y="14" width="12" height="8" rx="1"/></svg><?php echo rpos_t('rpos_cert_print'); ?></button></p>
    <main class="rpos-cert-paper">
        <div class="rpos-cert-paper-sun" aria-hidden="true"><?php $rpos_sinag = ['face' => 'success', 'size' => 96, 'season' => 'off']; require dirname(__DIR__, 2) . '/templates/views/sinag.php'; ?></div>
        <p class="rpos-cert-paper-kicker"><?php echo rpos_t('rpos_cert_certificate_title'); ?></p>
        <h1 class="rpos-cert-paper-name"><?php echo rpos_e($name); ?></h1>
        <p class="rpos-cert-paper-text"><?php echo rpos_t('rpos_cert_certificate_text'); ?></p>
        <p class="rpos-cert-paper-role"><?php echo rpos_t('rpos_cert_badge', $rpos_role_name); ?></p>
        <p class="rpos-cert-paper-at"><?php echo rpos_t('rpos_cert_certificate_at', $shop, $rpos_day); ?></p>
        <footer class="rpos-cert-paper-foot">
            <span>Radiance Innovation Centers in the Philippines · Radiance POS V3</span>
            <span><?php echo rpos_t('rpos_cert_certificate_no', $number); ?></span>
        </footer>
    </main>
</body>
</html>
