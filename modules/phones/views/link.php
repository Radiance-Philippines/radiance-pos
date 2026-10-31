<?php
/* A one-time link QR for one person (Phones::link): scan it with the Radiance POS app on their phone, within $minutes. $person, $url, $minutes */
?>
<div class="rpos-phones-qr" data-rpos-phones-qr>
    <div class="rpos-phones-qr-box" data-rpos-qr="<?php echo rpos_e($url); ?>" role="img" aria-label="<?php echo rpos_t('rpos_phones_qr_label', $person['name']); ?>"></div>
    <div>
        <p><b><?php echo rpos_t('rpos_phones_qr_title', $person['name']); ?></b></p>
        <p><?php echo rpos_t('rpos_phones_qr_help', (string) $minutes); ?></p>
        <p class="rpos-phones-qr-note"><?php echo rpos_t('rpos_phones_qr_once'); ?></p>
    </div>
</div>
