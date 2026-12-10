<?php
/*
 * Settings > Table (Mesa) (#392, T2; owner, 2026-11-18: "i update ang format / structure / design ng table tab"; docs/KITCHEN.md
 * section 2). One soft card the whole width: what the tab is, the shop's "Use tables" switch (dinner_table_enable, saved as
 * it is flipped: POST config/save_tables answers a toast and this card again, out of band), then, while on, the areas strip
 * and the list of tables (modules/table: search, Active / Archived / All, pages) whose forms open in the slide-over.
 * Off: the switch and one line on what turning it on does; nothing is deleted. The Floor view and Add many are T3.
 * $mesa_on, $mesa_list_html (while on), $oob (a save's answer)
 */
$rpos_on = !empty($mesa_on);
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-office.css')); ?>">
<section id="rpos-mesa" class="rpos-time-clock rpos-mesa<?php echo $rpos_on ? ' is-on' : ''; ?>" aria-labelledby="rpos-mesa-title" data-rpos-mesa="<?php echo $rpos_on ? 'on' : 'off'; ?>"<?php echo !empty($oob) ? ' hx-swap-oob="true"' : ''; ?>>
    <header class="rpos-time-clock-head">
        <div>
            <h3 id="rpos-mesa-title"><?php echo rpos_icon('layout-grid'); ?><?php echo rpos_t('rpos_mesa_title'); ?></h3>
            <p><?php echo rpos_t('rpos_mesa_lead'); ?></p>
        </div>
    </header>
    <form class="rpos-time-clock-switch-row" action="<?php echo rpos_e(rpos_url('config/save_tables')); ?>" method="post" accept-charset="utf-8"
          hx-post="<?php echo rpos_e(rpos_url('config/save_tables')); ?>" hx-trigger="change" hx-swap="none" hx-disabled-elt="find input[type=checkbox]" data-rpos-time-clock-form>
        <?php echo rpos_csrf_field(); ?>
        <label class="rpos-switch" for="dinner_table_enable">
            <input type="checkbox" role="switch" id="dinner_table_enable" name="dinner_table_enable" value="1"<?php echo $rpos_on ? ' checked' : ''; ?> aria-describedby="rpos-mesa-explained">
            <span class="rpos-switch-track" aria-hidden="true"><span class="rpos-switch-thumb"></span></span>
            <span class="rpos-switch-label"><?php echo rpos_t('rpos_mesa_switch'); ?></span>
        </label>
        <span class="rpos-time-clock-state<?php echo $rpos_on ? ' is-on' : ''; ?>"><?php echo rpos_icon($rpos_on ? 'circle-check' : 'eye-off'); ?><?php echo rpos_t($rpos_on ? 'rpos_mesa_state_on' : 'rpos_mesa_state_off'); ?></span>
        <noscript><button type="submit" class="tw-btn tw-btn-primary tw-btn-sm"><?php echo rpos_icon('save'); ?><?php echo rpos_t('common_submit'); ?></button></noscript>
    </form>
    <p class="rpos-mesa-explained" id="rpos-mesa-explained"><?php echo rpos_icon('circle-alert'); ?><span><?php echo rpos_t($rpos_on ? 'rpos_mesa_explained_on' : 'rpos_mesa_explained_off'); ?></span></p>
    <?php if ($rpos_on) : ?>
    <div class="rpos-mesa-list rpos-office-list" id="rpos-mesa-list" data-rpos-mesa-list data-rpos-failed="<?php echo rpos_e(\Radiance\Lang::line('rpos_mesa_error')); ?>"
         data-error="<?php echo rpos_e(\Radiance\Lang::line('rpos_mesa_error')); ?>" data-offline="<?php echo rpos_e(\Radiance\Lang::line('rpos_mesa_offline')); ?>"
         data-slow="<?php echo rpos_e(\Radiance\Lang::line('rpos_mesa_slow')); ?>" data-retry="<?php echo rpos_e(\Radiance\Lang::line('rpos_mesa_retry')); ?>">
        <div class="rpos-mesa-state" data-rpos-mesa-state hidden role="status" aria-live="polite"></div>
        <?php echo $mesa_list_html; ?>
    </div>
    <?php endif; ?>
</section>
