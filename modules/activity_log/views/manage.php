<?php
/*
 * The activity log (#97): what it is in one line, Print and CSV of what the filter shows (public/js/rpos-activity.js
 * sends the toolbar's dates, person, kind and search), the list (modules/table: newest first, the phone cards).
 * @var string $table_html  @var bool $ready  the shop file has the log (migration 0014)
 */
?>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-activity.css'); ?>">
<script src="<?php echo rpos_asset('js/rpos-activity.js'); ?>" defer></script>

<div class="rpos-activity">
    <div class="rpos-activity-bar">
        <div class="rpos-activity-heading">
            <h1 class="rpos-activity-title"><span class="glyphicon glyphicon-list-alt" aria-hidden="true"></span> <?php echo rpos_t('rpos_activity_title'); ?></h1>
            <p class="rpos-activity-lead"><?php echo rpos_t('rpos_activity_lead'); ?></p>
        </div>
        <div class="rpos-activity-actions print_hide">
            <button type="button" class="tw-btn tw-btn-info tw-btn-sm" data-rpos-activity-open="<?php echo rpos_e(rpos_url('activity_log/print')); ?>" id="rpos-activity-print"><span class="glyphicon glyphicon-print" aria-hidden="true"></span> <?php echo rpos_t('rpos_activity_print'); ?></button>
            <button type="button" class="tw-btn tw-btn-info tw-btn-sm" data-rpos-activity-open="<?php echo rpos_e(rpos_url('activity_log/csv')); ?>" data-rpos-activity-download id="rpos-activity-csv"><span class="glyphicon glyphicon-download-alt" aria-hidden="true"></span> CSV</button>
        </div>
    </div>
    <?php if (!$ready) : ?>
        <div class="tw-alert tw-alert-warning" role="status"><?php echo rpos_t('rpos_activity_not_ready'); ?></div>
    <?php endif; ?>
    <div id="table_holder" class="rpos-activity-list">
        <?php echo $table_html; ?>
    </div>
    <p class="rpos-activity-kept"><span class="glyphicon glyphicon-lock" aria-hidden="true"></span> <?php echo rpos_t('rpos_activity_kept'); ?></p>
</div>

<?php echo $dialog_html; ?>
