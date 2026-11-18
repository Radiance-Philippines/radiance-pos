<?php
/*
 * Settings > Kitchen's stations (#392, T9): the default station for categories with no station, then a card per active station
 * (name, ticket copies, Default badge; Edit, Move up, Move down, Archive) in the order set, "Add a station", and the archived
 * ones under a fold with Restore. Nothing is deleted. Redrawn out of band after every change ($oob).
 * $stations (active and archived, KitchenRouting::stations), $default_station (the active default's id or null), $can_kitchen
 */
use Radiance\KitchenRouting;

$rpos_active = array_values(array_filter($stations ?? [], static fn (array $s): bool => (int) $s['deleted'] === 0));
$rpos_archived = array_values(array_filter($stations ?? [], static fn (array $s): bool => (int) $s['deleted'] === 1));
$rpos_can = !empty($can_kitchen);
$rpos_post = static fn (string $path, int $id): string => rpos_e(rpos_url('config/' . $path . '/' . $id));
?>
<div class="rpos-kitchen-stations" id="rpos-kitchen-stations"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <h4 class="rpos-ew-wallets-title"><?php echo rpos_icon('list-checks'); ?><?php echo rpos_t('rpos_kitchen_stations'); ?></h4>
    <?php if ($rpos_active === []) : ?>
        <p class="rpos-ew-wallets-none rpos-kitchen-none"><?php echo rpos_t('rpos_kitchen_none'); ?></p>
    <?php else : ?>
    <form class="rpos-kitchen-default" action="<?php echo rpos_e(rpos_url('config/save_kitchen')); ?>" method="post" accept-charset="utf-8"
          hx-post="<?php echo rpos_e(rpos_url('config/save_kitchen')); ?>" hx-trigger="change" hx-swap="none" hx-disabled-elt="find select">
        <?php echo rpos_csrf_field(); ?>
        <label for="rpos-kitchen-default"><?php echo rpos_icon('star'); ?><?php echo rpos_t('rpos_kitchen_default_label'); ?></label>
        <select id="rpos-kitchen-default" name="<?php echo rpos_e(KitchenRouting::DEFAULT_KEY); ?>" class="tw-input tw-input-sm" aria-describedby="rpos-kitchen-default-help"<?php echo $rpos_can ? '' : ' disabled'; ?>>
            <option value=""<?php echo $default_station === null ? ' selected' : ''; ?>><?php echo rpos_t('rpos_kitchen_default_none'); ?></option>
            <?php foreach ($rpos_active as $rpos_s) : ?>
                <option value="<?php echo (int) $rpos_s['station_id']; ?>"<?php echo (int) $default_station === (int) $rpos_s['station_id'] ? ' selected' : ''; ?>><?php echo rpos_e((string) $rpos_s['name']); ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($rpos_can) : ?>
        <noscript><button type="submit" class="tw-btn tw-btn-primary tw-btn-sm"><?php echo rpos_icon('save'); ?><?php echo rpos_t('rpos_kitchen_save'); ?></button></noscript>
        <?php endif; ?>
        <p id="rpos-kitchen-default-help" class="rpos-kitchen-help"><?php echo rpos_t('rpos_kitchen_default_help'); ?></p>
    </form>
    <?php endif; ?>
    <ul class="rpos-ew-tiles rpos-kitchen-tiles" role="list">
        <?php foreach ($rpos_active as $rpos_i => $rpos_s) : ?>
            <?php $rpos_id = (int) $rpos_s['station_id']; ?>
            <li class="rpos-ew-tile rpos-kitchen-tile" data-rpos-station="<?php echo $rpos_id; ?>">
                <h5><?php echo rpos_e((string) $rpos_s['name']); ?>
                    <?php if ($default_station !== null && (int) $default_station === $rpos_id) : ?><span class="rpos-ew-chip rpos-kitchen-default-chip"><?php echo rpos_icon('star'); ?><?php echo rpos_t('rpos_kitchen_default_badge'); ?></span><?php endif; ?>
                </h5>
                <p class="rpos-ew-tile-sub"><?php echo (int) $rpos_s['copies'] === 1 ? rpos_t('rpos_kitchen_copies_one') : rpos_t('rpos_kitchen_copies_many', (string) (int) $rpos_s['copies']); ?></p>
                <?php if ($rpos_can) : ?>
                <div class="rpos-ew-tile-actions">
                    <?php echo Table_list::dialog_link(rpos_url('config/station/' . $rpos_id), \Radiance\Lang::line('rpos_kitchen_station_edit_title', (string) $rpos_s['name']),
                        rpos_icon('pencil') . rpos_t('rpos_kitchen_edit'), ['submit' => \Radiance\Lang::line('rpos_kitchen_save')], 'button', 'tw-btn tw-btn-default tw-btn-sm'); ?>
                    <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo $rpos_post('move_station', $rpos_id); ?>" hx-vals='{"dir": "up"}' hx-swap="none" hx-disabled-elt="this"<?php echo $rpos_i === 0 ? ' disabled' : ''; ?>><?php echo rpos_icon('arrow-up'); ?><?php echo rpos_t('rpos_kitchen_up'); ?></button>
                    <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo $rpos_post('move_station', $rpos_id); ?>" hx-vals='{"dir": "down"}' hx-swap="none" hx-disabled-elt="this"<?php echo $rpos_i === count($rpos_active) - 1 ? ' disabled' : ''; ?>><?php echo rpos_icon('arrow-down'); ?><?php echo rpos_t('rpos_kitchen_down'); ?></button>
                    <button type="button" class="tw-btn tw-btn-default tw-btn-sm" hx-post="<?php echo $rpos_post('archive_station', $rpos_id); ?>" hx-vals='{"archived": "1"}' hx-swap="none" hx-disabled-elt="this"
                            hx-confirm="<?php echo rpos_e(\Radiance\Lang::line('rpos_kitchen_archive_confirm', (string) $rpos_s['name'])); ?>"><?php echo rpos_icon('archive'); ?><?php echo rpos_t('rpos_kitchen_archive'); ?></button>
                </div>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        <?php if ($rpos_can) : ?>
        <li class="rpos-ew-tile rpos-ew-tile-add">
            <?php echo str_replace('<button type="button"', '<button type="button" id="rpos-kitchen-add"', Table_list::dialog_link(rpos_url('config/station/0'), \Radiance\Lang::line('rpos_kitchen_station_new_title'),
                rpos_icon('plus') . rpos_t('rpos_kitchen_add'), ['submit' => \Radiance\Lang::line('rpos_kitchen_save')], 'button', 'tw-btn tw-btn-primary')); ?>
        </li>
        <?php endif; ?>
    </ul>
    <?php if ($rpos_archived !== []) : ?>
        <details class="rpos-ew-archived">
            <summary><?php echo rpos_t('rpos_kitchen_archived_list', (string) count($rpos_archived)); ?></summary>
            <ul role="list">
                <?php foreach ($rpos_archived as $rpos_s) : ?>
                    <li><span><?php echo rpos_e((string) $rpos_s['name']); ?></span>
                        <?php if ($rpos_can) : ?>
                        <button type="button" class="tw-btn tw-btn-default tw-btn-xs" hx-post="<?php echo $rpos_post('archive_station', (int) $rpos_s['station_id']); ?>" hx-vals='{"archived": "0"}' hx-swap="none" hx-disabled-elt="this"><?php echo rpos_icon('archive-restore'); ?><?php echo rpos_t('rpos_kitchen_restore'); ?></button>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
</div>
