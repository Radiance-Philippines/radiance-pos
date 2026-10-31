<?php
/*
 * Profile's Sales register view (#188; owner: "the list / tiles is on the user profile"): the person's own List or
 * Tiles, or the shop's default (Configuration > General), one tap each like the language above it. Posted to
 * home/register_view, which answers this block drawn again (and a toast); on the register page itself the page opens
 * again in the chosen view (public/js/rpos-tiles.js).
 * @var string $own '' (the shop's default), list or tiles
 * @var string $shop the shop's default (list or tiles)
 * @var array<string, string> $labels choice => its name
 */
$rpos_icons = ['' => 'store', 'list' => 'list', 'tiles' => 'layout-grid'];
?>
<div class="radiance-profile-language rpos-profile-register" id="rpos-profile-register">
    <p class="radiance-profile-caption" id="profile_register_label"><?= rpos_t('rpos_home_register_view') ?></p>
    <ul class="tw-tabs radiance-profile-languages rpos-profile-views" role="group" aria-labelledby="profile_register_label">
        <?php foreach ($labels as $rpos_value => $rpos_label) : ?>
            <?php $rpos_value = (string) $rpos_value; $rpos_active = $rpos_value === $own; ?>
            <li<?= $rpos_active ? ' class="active"' : '' ?>><a href="#" role="button" data-register-view="<?= rpos_e($rpos_value) ?>" aria-pressed="<?= $rpos_active ? 'true' : 'false' ?>"<?php if (!$rpos_active) : ?> hx-post="<?= rpos_e(rpos_url('home/register_view')) ?>" hx-vals="<?= rpos_e(json_encode(['view' => $rpos_value])) ?>" hx-target="#rpos-profile-register" hx-swap="outerHTML"<?php endif; ?>><?= rpos_icon($rpos_icons[$rpos_value] ?? 'list') ?><?= rpos_e($rpos_label) ?></a></li>
        <?php endforeach; ?>
    </ul>
    <p class="radiance-profile-hint"><?= rpos_t('rpos_home_register_hint') ?></p>
</div>
