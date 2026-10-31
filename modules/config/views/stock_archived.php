<?php
/*
 * Settings > Stock locations, under the form (#123; owner, 2026-10-26: "branch archive only not deleted. contact
 * radiance support to return."): the archive confirms of the saved locations ($can_archive: person 1, register C-033),
 * and the archived locations, each with "Contact Radiance support to restore."; only Radiance support ("super",
 * $can_restore) has a Restore button there (Config::restore_location refuses anyone else, 403). Redrawn after an
 * archive or a restore ($oob).
 * @var array<int, string> $locations the active ones
 * @var array<int, string> $archived
 */
use Radiance\Lang;

$rpos_archive = !empty($can_archive) && count($locations) > 1;
?>
<section id="rpos-stock-archived" class="rpos-stock-archived"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <?php if ($archived !== []) : ?>
        <h4 class="rpos-stock-archived-title"><?php echo rpos_t('rpos_config_stock_archived'); ?></h4>
        <p class="rpos-stock-archived-intro"><?php echo rpos_t('rpos_config_stock_archived_intro'); ?></p>
        <ul class="rpos-stock-archived-list">
            <?php foreach ($archived as $rpos_id => $rpos_name) : ?>
                <li>
                    <span class="rpos-stock-archived-name"><span class="glyphicon glyphicon-lock" aria-hidden="true"></span> <?php echo rpos_e($rpos_name); ?></span>
                    <span class="rpos-stock-archived-note"><?php echo rpos_t('rpos_config_stock_archived_note'); ?></span>
                    <?php if (!empty($can_restore)) : ?>
                        <button type="button" class="tw-btn tw-btn-default tw-btn-xs rpos-stock-restore" hx-post="<?php echo rpos_e(rpos_url('config/restore_location/' . (int) $rpos_id)); ?>"
                                hx-params="none" hx-swap="none" hx-disabled-elt="this" hx-confirm="<?php echo rpos_e(Lang::line('rpos_config_stock_restore_confirm', $rpos_name)); ?>">
                            <span class="glyphicon glyphicon-refresh" aria-hidden="true"></span> <?php echo rpos_t('rpos_config_stock_restore'); ?></button>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($rpos_archive) : ?>
        <?php foreach ($locations as $rpos_id => $rpos_name) : ?>
            <dialog id="rpos-archive-<?php echo (int) $rpos_id; ?>" class="rpos-confirm" aria-labelledby="rpos-archive-<?php echo (int) $rpos_id; ?>-title">
                <h3 id="rpos-archive-<?php echo (int) $rpos_id; ?>-title" class="rpos-confirm-title"><?php echo rpos_e(Lang::line('rpos_config_stock_archive_title', $rpos_name)); ?></h3>
                <p class="rpos-confirm-text"><?php echo rpos_e(Lang::line('rpos_config_stock_archive_text', $rpos_name)); ?></p>
                <ul class="rpos-confirm-points">
                    <li><?php echo rpos_t('rpos_config_stock_archive_keeps'); ?></li>
                    <li><?php echo rpos_t('rpos_config_stock_archive_stops'); ?></li>
                    <li><?php echo rpos_t('rpos_config_stock_archive_back'); ?></li>
                </ul>
                <div class="rpos-confirm-actions">
                    <form method="dialog"><button type="submit" class="tw-btn tw-btn-default tw-btn-sm"><?php echo rpos_icon('remove'); ?><?php echo rpos_t('rpos_config_stock_archive_cancel'); ?></button></form>
                    <button type="button" class="tw-btn tw-btn-danger tw-btn-sm" hx-post="<?php echo rpos_e(rpos_url('config/archive_location/' . (int) $rpos_id)); ?>" hx-params="none" hx-swap="none" hx-disabled-elt="this">
                        <span class="glyphicon glyphicon-lock" aria-hidden="true"></span> <?php echo rpos_e(Lang::line('rpos_config_stock_archive_go', $rpos_name)); ?></button>
                </div>
            </dialog>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
