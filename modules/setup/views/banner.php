<?php
/*
 * The setup check's bar (#95): at the top of every page for the shop's admin (the "config" grant) on a running shop
 * whose own switch is on (rpos_setup_wizard = '1'), until the check is finished (rpos_setup_checked_at). It opens the
 * check; it never blocks a page. Drawn by modules/templates (Templates::radiance decides).
 */
\Radiance\Lang::load('rpos_setup');
?>
<style>
#ospos .rpos-setup-banner{display:flex;flex-wrap:wrap;align-items:center;gap:8px 14px;margin:0;padding:10px 16px;font-size:14px;line-height:1.4;color:var(--r-ink);background:var(--r-brand-wash);border-bottom:1px solid var(--r-brand-line)}
#ospos .rpos-setup-banner-icon{display:inline-flex;align-items:center;justify-content:center;flex:none;width:24px;height:24px;font-weight:800;color:#fff;background:var(--r-brand);border-radius:999px}
#ospos[data-mode=dark] .rpos-setup-banner-icon{color:#1c1917}
#ospos .rpos-setup-banner-text{flex:1 1 280px;min-width:0}
#ospos .rpos-setup-banner-go{display:inline-flex;align-items:center;min-height:36px;padding:0 14px;font-weight:700;color:var(--r-brand);border:1px solid currentColor;border-radius:999px;text-decoration:none}
@media screen and (max-width:767px),screen and (pointer:coarse){#ospos .rpos-setup-banner-go{min-height:44px}}
</style>
<div class="rpos-setup-banner" role="region" aria-label="<?php echo rpos_t('rpos_setup_title_check'); ?>">
    <span class="rpos-setup-banner-icon" aria-hidden="true">✓</span>
    <span class="rpos-setup-banner-text"><strong><?php echo rpos_t('rpos_setup_banner_title'); ?></strong> <?php echo rpos_t('rpos_setup_banner_text'); ?></span>
    <a class="rpos-setup-banner-go" href="<?php echo rpos_e(rpos_url('setup')); ?>"><?php echo rpos_icon('list-checks'); ?><?php echo rpos_t('rpos_setup_banner_open'); ?></a>
</div>
