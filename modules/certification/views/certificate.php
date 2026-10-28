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
    <link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-cert.css')); ?>">
</head>
<body class="rpos-cert-paper-body">
    <p class="rpos-cert-paper-print"><button type="button" onclick="window.print()"><?php echo rpos_t('rpos_cert_print'); ?></button></p>
    <main class="rpos-cert-paper">
        <div class="rpos-cert-paper-sun" aria-hidden="true"><?php $rpos_sinag = ['id' => 'rpos-cert-sinag', 'face' => 'success', 'size' => 96]; require dirname(__DIR__, 2) . '/templates/views/sinag.php'; ?></div>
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
