<?php
/*
 * A branch's time-clock spot on a map (#204), in the slide-over, in three short steps: 1. find the branch (its address,
 * the search asked of OpenStreetMap's own place search only when Find is pressed, Philippine places first), 2. put the
 * pin on the branch's door (tap the map or drag the pin; or this PC's own location, often rough on a desktop), 3. how far
 * from it a time in may be (30–1000 m). Save: Config::save_spot (TimeClock::set_spot and the activity log, as the app's
 * Set the shop's spot here). public/js/rpos-spot.js draws the map and keeps the hidden lat / lng.
 * @var int $location_id
 * @var string $name the branch
 * @var array{lat: float, lng: float, radius: int}|null $spot the stored one
 * @var array<string, string> $values what was sent (a form back with what to fix)
 * @var array<string, string> $errors field => language key
 */
$rpos_action = rpos_url('config/save_spot/' . $location_id);
$rpos_lat = $values['lat'] ?? ($spot !== null ? (string) $spot['lat'] : '');
$rpos_lng = $values['lng'] ?? ($spot !== null ? (string) $spot['lng'] : '');
$rpos_radius = (int) ($values['radius'] ?? ($spot !== null ? $spot['radius'] : \Radiance\TimeClock::RADIUS));
$rpos_radius = max(30, min(1000, $rpos_radius));
$rpos_lang = substr(\Radiance\Lang::code(), 0, 2);
?>
<div id="rpos-spot-form-wrap" class="rpos-office-form rpos-spot-form" data-rpos-dialog-default="submit">
    <ul class="error_message_box"<?php echo $errors !== [] ? ' role="alert"' : ''; ?>>
        <?php foreach ($errors as $rpos_field => $rpos_key) : ?>
            <li><label class="has-error" data-field="<?php echo rpos_e((string) $rpos_field); ?>"><?php echo rpos_t($rpos_key); ?></label></li>
        <?php endforeach; ?>
    </ul>
    <form action="<?php echo rpos_e($rpos_action); ?>" id="rpos-spot-form" method="post" accept-charset="utf-8" novalidate autocomplete="off"
          hx-post="<?php echo rpos_e($rpos_action); ?>" hx-target="#rpos-spot-form-wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form
          data-rpos-spot-editor data-lang="<?php echo rpos_e($rpos_lang); ?>"
          <?php foreach (['searching', 'none', 'error', 'short', 'locating', 'accuracy', 'here_failed'] as $rpos_t) : ?>data-t-<?php echo $rpos_t; ?>="<?php echo rpos_e(\Radiance\Lang::line('rpos_config_spot_js_' . $rpos_t)); ?>" <?php endforeach; ?>
          data-rpos-leaflet-js="<?php echo rpos_e(rpos_asset('js/lib/leaflet/leaflet.js')); ?>" data-rpos-leaflet-css="<?php echo rpos_e(rpos_asset('js/lib/leaflet/leaflet.css')); ?>">
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="lat" value="<?php echo rpos_e($rpos_lat); ?>" data-rpos-spot-lat>
        <input type="hidden" name="lng" value="<?php echo rpos_e($rpos_lng); ?>" data-rpos-spot-lng>

        <ol class="rpos-spot-steps">
            <li class="rpos-spot-step">
                <h5 class="rpos-spot-step-title"><span class="rpos-spot-step-n" aria-hidden="true">1</span> <?php echo rpos_t('rpos_config_spot_step_find'); ?></h5>
                <div class="rpos-spot-find">
                    <label for="rpos-spot-q" class="tw-sr-only"><?php echo rpos_t('rpos_config_spot_search_label'); ?></label>
                    <input type="search" id="rpos-spot-q" class="tw-input" maxlength="200" placeholder="<?php echo rpos_t('rpos_config_spot_search_placeholder', $name); ?>" data-rpos-spot-q enterkeyhint="search">
                    <button type="button" class="tw-btn tw-btn-default tw-btn-sm" data-rpos-spot-search><span class="glyphicon glyphicon-search" aria-hidden="true"></span> <?php echo rpos_t('rpos_config_spot_search'); ?></button>
                </div>
                <p class="rpos-spot-status" role="status" aria-live="polite" data-rpos-spot-status></p>
                <ul class="rpos-spot-results" data-rpos-spot-results hidden></ul>
            </li>
            <li class="rpos-spot-step">
                <h5 class="rpos-spot-step-title"><span class="rpos-spot-step-n" aria-hidden="true">2</span> <?php echo rpos_t('rpos_config_spot_step_pin'); ?></h5>
                <div class="rpos-spot-map" data-rpos-spot-map role="application" aria-label="<?php echo rpos_e(\Radiance\Lang::line('rpos_config_spot_map_label', $name)); ?>"></div>
                <p class="rpos-spot-pin" data-rpos-spot-pin data-none="<?php echo rpos_t('rpos_config_spot_no_pin_yet'); ?>"><?php echo $rpos_lat !== '' ? rpos_e(number_format((float) $rpos_lat, 5) . ', ' . number_format((float) $rpos_lng, 5)) : rpos_t('rpos_config_spot_no_pin_yet'); ?></p>
                <div class="rpos-spot-here" data-rpos-spot-here hidden>
                    <button type="button" class="tw-btn tw-btn-default tw-btn-sm" data-rpos-spot-here-button><span class="glyphicon glyphicon-monitor" aria-hidden="true"></span> <?php echo rpos_t('rpos_config_spot_here'); ?></button>
                    <span class="rpos-spot-here-note"><?php echo rpos_t('rpos_config_spot_here_note'); ?></span>
                </div>
            </li>
            <li class="rpos-spot-step">
                <h5 class="rpos-spot-step-title"><span class="rpos-spot-step-n" aria-hidden="true">3</span> <label for="rpos-spot-radius"><?php echo rpos_t('rpos_config_spot_step_radius'); ?></label></h5>
                <div class="rpos-spot-radius">
                    <input type="range" id="rpos-spot-radius" name="radius" min="30" max="1000" step="10" value="<?php echo $rpos_radius; ?>" data-rpos-spot-radius>
                    <output for="rpos-spot-radius" class="rpos-spot-radius-value" data-rpos-spot-radius-value><?php echo $rpos_radius; ?> m</output>
                </div>
                <p class="rpos-spot-help"><?php echo rpos_t('rpos_config_spot_radius_help'); ?></p>
            </li>
        </ol>
    </form>
</div>
