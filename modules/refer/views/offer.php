<?php
/*
 * Refer & earn's card on Home (#171): what it is and "Get your link", for a person who may refer and has not opened the
 * page yet (Refer::offer); after that the profile and Help lead there. $refer: Refer::offer (false: not shown). In
 * Home's "For you" band (#179), $rpos_offer_after adds Home's "Hide for now" beside its button.
 */
if (empty($refer)) {
    return;
}
\Radiance\Lang::load('rpos_refer');
$rpos_amount = '₱' . number_format(\Radiance\Referrals::AMOUNT);
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-refer.css')); ?>">
<aside class="rpos-refer-offer" aria-label="<?php echo rpos_t('rpos_refer_card_title', $rpos_amount); ?>" data-rpos-refer-offer>
    <?php echo rpos_module_icon('refer', ''); ?>
    <p class="rpos-refer-offer-text">
        <strong><?php echo rpos_t('rpos_refer_card_title', $rpos_amount); ?></strong>
        <?php echo rpos_t('rpos_refer_card_text', $rpos_amount); ?>
    </p>
    <span class="rpos-refer-offer-actions">
        <a class="rpos-refer-offer-go" href="<?php echo rpos_e(rpos_url('refer')); ?>"><?php echo rpos_icon('link'); ?><?php echo rpos_t('rpos_refer_card_go'); ?></a>
        <?php echo $rpos_offer_after ?? ''; /* Home's "Hide for now" (#179, modules/home/views/foryou.php) */ ?>
    </span>
</aside>
