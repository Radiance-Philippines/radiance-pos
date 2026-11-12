<?php
/*
 * Settings > Time clock, under the switch while it is on (clock.php; #204, owner, 2026-11-01: "sa address and location
 * talaga tayo amg bebase???", his choice: on the map here, or from a phone standing at the branch; on the Time clock tab
 * since #328, owner, 2026-11-12: "Move them to Time clock", before on Stock): each branch's spot, where its people's
 * phones must be to time in, with a small map of it; "Set on the map" opens the map in the slide-over (spot_form.php).
 * Anyone with Settings (the owner or an admin: the clock tab is the shop's, core/SettingsTabs) sets it from anywhere;
 * never while viewing as one of the shop's people ($can_spot). Redrawn after a save ($oob). The maps are drawn by
 * ts/rpos-spot.ts.
 * @var array<int, string> $locations the active branches
 * @var array<int, array{lat: float, lng: float, radius: int, by: string, at: string}> $spots
 */
use Radiance\Lang;
use RposConfig\Form;

$rpos_spot_date = static fn (string $at): string => $at === '' ? '' : date(\Radiance\AppConfig::get('dateformat', 'm/d/Y'), (int) strtotime($at));
?>
<section id="rpos-clock-spots" class="rpos-clock-spots" aria-labelledby="rpos-clock-spots-title" hx-disabled-elt="unset"
         data-rpos-leaflet-js="<?php echo rpos_e(rpos_asset('js/lib/leaflet/leaflet.js')); ?>" data-rpos-leaflet-css="<?php echo rpos_e(rpos_asset('js/lib/leaflet/leaflet.css')); ?>"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <h4 id="rpos-clock-spots-title" class="rpos-clock-spots-title"><span class="glyphicon glyphicon-map-pin" aria-hidden="true"></span> <?php echo rpos_t('rpos_config_spot_title'); ?></h4>
    <p class="rpos-clock-spots-intro"><?php echo rpos_t('rpos_config_spot_intro'); ?></p>
    <ul class="rpos-clock-spots-list" role="list">
        <?php foreach ($locations as $rpos_id => $rpos_name) : ?>
            <?php $rpos_spot = $spots[(int) $rpos_id] ?? null; ?>
            <li class="rpos-clock-spot<?php echo $rpos_spot === null ? ' is-unset' : ''; ?>" data-rpos-clock-spot="<?php echo (int) $rpos_id; ?>">
                <div class="rpos-clock-spot-text">
                    <strong class="rpos-clock-spot-name"><?php echo rpos_e($rpos_name); ?></strong>
                    <?php if ($rpos_spot === null) : ?>
                        <span class="rpos-clock-spot-state is-unset"><?php echo rpos_t('rpos_config_spot_unset'); ?></span>
                    <?php else : ?>
                        <span class="rpos-clock-spot-state"><?php echo rpos_t('rpos_config_spot_set', (string) $rpos_spot['radius']); ?></span>
                        <span class="rpos-clock-spot-meta"><?php echo rpos_e(number_format($rpos_spot['lat'], 5) . ', ' . number_format($rpos_spot['lng'], 5)); ?><?php echo $rpos_spot['by'] !== '' ? ' · ' . rpos_e(Lang::line('rpos_config_spot_by', $rpos_spot['by'], $rpos_spot_date($rpos_spot['at']))) : ''; ?></span>
                    <?php endif; ?>
                </div>
                <?php if ($rpos_spot !== null) : ?>
                    <div class="rpos-clock-spot-map" role="img" aria-label="<?php echo rpos_e(Lang::line('rpos_config_spot_map_label', $rpos_name)); ?>"
                         data-rpos-spot-preview data-lat="<?php echo rpos_e((string) $rpos_spot['lat']); ?>" data-lng="<?php echo rpos_e((string) $rpos_spot['lng']); ?>" data-radius="<?php echo (int) $rpos_spot['radius']; ?>"></div>
                <?php endif; ?>
                <?php if (!empty($can_spot)) : ?>
                    <div class="rpos-clock-spot-actions">
                        <?php echo Table_list::dialog_link(rpos_url('config/spot/' . (int) $rpos_id), Lang::line('rpos_config_spot_dialog_title', $rpos_name),
                            '<span class="glyphicon glyphicon-map-pin" aria-hidden="true"></span> ' . rpos_t($rpos_spot === null ? 'rpos_config_spot_set_button' : 'rpos_config_spot_change_button'),
                            ['submit' => Lang::line('rpos_config_spot_save')], 'button', 'tw-btn tw-btn-sm ' . ($rpos_spot === null ? 'tw-btn-primary' : 'tw-btn-default') . ' modal-dlg'); ?>
                    </div>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if (!\Radiance\Phones::RETIRED) : /* the app's own way, while Radiance Kasama isn't retired (#344) */ ?>
    <p class="rpos-clock-spots-phone"><span class="glyphicon glyphicon-smartphone" aria-hidden="true"></span> <?php echo rpos_t('rpos_config_spot_phone'); ?></p>
    <?php endif; ?>
</section>
