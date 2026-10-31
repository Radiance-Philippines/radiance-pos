<?php
/*
 * The free training's offer (#104), on Home and in the setup check, for the shop's admin (Training::offer): what it is
 * and "Request it", or, with a request open, where it is and "See your request". Gone once a training is done and none
 * is open. $training: Training::offer (null: not shown). Its button carries its icon (#179); on Home the card sits in the
 * "For you" band and $rpos_offer_after adds Home's "Hide for now" beside the button.
 */
if ($training === null || ($training['open'] === null && $training['done'])) {
    return;
}
\Radiance\Lang::load('rpos_training');
$rpos_open = $training['open'];
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-training.css')); ?>">
<aside class="rpos-training-offer" aria-label="<?php echo rpos_t('rpos_training_card_title'); ?>" data-rpos-training-offer="<?php echo rpos_e($rpos_open['status'] ?? 'none'); ?>">
    <?php echo rpos_module_icon('training', ''); ?>
    <p class="rpos-training-offer-text">
        <strong><?php echo rpos_t('rpos_training_card_title'); ?></strong>
        <?php if ($rpos_open === null) : ?>
            <?php echo rpos_t('rpos_training_card_text'); ?>
        <?php elseif ($rpos_open['status'] === 'scheduled') : ?>
            <?php echo rpos_t('rpos_training_status_scheduled_text', Training::when(substr((string) $rpos_open['at'], 0, 10), substr((string) $rpos_open['at'], 11, 5))); ?>
        <?php else : ?>
            <?php echo rpos_t('rpos_training_status_new'); ?> · <?php echo rpos_t('rpos_training_status_new_text', (string) $rpos_open['contact_name']); ?>
        <?php endif; ?>
    </p>
    <span class="rpos-training-offer-actions">
        <a class="rpos-training-offer-go" href="<?php echo rpos_e(rpos_url('training')); ?>"><?php echo rpos_icon($rpos_open === null ? 'send' : 'clipboard-list'); ?><?php echo rpos_t($rpos_open === null ? 'rpos_training_card_go' : 'rpos_training_card_open'); ?></a>
        <?php echo $rpos_offer_after ?? ''; /* Home's "Hide for now" (#179, modules/home/views/foryou.php) */ ?>
    </span>
</aside>
