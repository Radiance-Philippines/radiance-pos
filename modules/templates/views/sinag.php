<?php
/*
 * Sinag, the Radiance mascot (#220): radianceph's picture in layers (public/images/sinag/*.webp, from radianceph
 * app/visuals/sinag, laid out as app/visuals/Sinag.tsx lays it out: public/css/rpos-sinag.css), in today's season's
 * costume (core/SinagSeason, config/sinag-seasons.json, exported from radianceph by tools/sinag/export.mjs).
 * Bottom to top, as radianceph's costumes.mjs draws them: the costume's behind, the ray ring, its mid, the face, the eyes
 * and the mouth, its features (shades, brows, fangs) or a toast face in their place, its hat, its held props, the hands,
 * its decor (left out under 56 px), its front.
 *
 * The faces (#108), chosen by data-face on the root (public/js/rpos-toast.js, rpos-update.js, the setup guide):
 *   ""       Sinag as drawn (the footer's; the costume's own features on)
 *   success  info  warning  danger: each a picture over the face, hidden until its data-face shows it; it hides the
 *            base layers it replaces (data-hide-<face>: "eye-r mouth", and "features" when it replaces the
 *            costume's), so a season's faces suit its costume (Halloween's "oops" is a vampire's "rawr").
 * Motion (public/css/rpos-sinag-motion.css, public/js/rpos-sinag.js): the ring turns, the hands sway, the eyes blink,
 * the footer's eyes follow the mouse (public/js/rpos-footer.js); none for less motion, paused off screen. A held prop
 * moves with its hand, and a new face cross-fades with the one before it (#221).
 *
 * Reads $rpos_sinag: face, class, size (px, as the place's CSS draws it), follow (the footer's: data-rpos-sinag),
 * season ('auto' today's, 'off' the plain Sinag, or a slug), still (no motion at all: the sign-in page).
 */
$rpos_sg = ($rpos_sinag ?? []) + ['face' => '', 'class' => '', 'size' => 80, 'follow' => false, 'season' => 'auto', 'still' => false];
$rpos_sg_size = max(16, (int) $rpos_sg['size']);
$rpos_sg_small = $rpos_sg_size < 56;
$rpos_sg_slug = $rpos_sg['season'] === 'auto' ? \Radiance\SinagSeason::today() : ($rpos_sg['season'] === 'off' ? null : (string) $rpos_sg['season']);
$rpos_sg_costume = $rpos_sg_slug !== null ? \Radiance\SinagSeason::season($rpos_sg_slug) : null;
$rpos_sg_slug = $rpos_sg_costume !== null ? $rpos_sg_slug : null;
$rpos_sg_layers = (array) ($rpos_sg_costume['layers'] ?? []);
$rpos_sg_everyday = (array) (\Radiance\SinagSeason::config()['everyday']['faces'] ?? []);
$rpos_sg_src = static function (string $stem) use ($rpos_sg_small): string {
    return \Radiance\SinagSeason::src('images/sinag/' . $stem . ($rpos_sg_small ? '-sm' : '') . '.webp');
};
$rpos_sg_box = static function ($box): string {
    $box = array_map('floatval', array_values((array) $box)) + [0.0, 0.0, 100.0];

    return 'left:' . round($box[0], 3) . '%;top:' . round($box[1], 3) . '%;width:' . round($box[2], 3) . '%';
};
$rpos_sg_layer = static function (string $name) use ($rpos_sg_layers, $rpos_sg_slug, $rpos_sg_small, $rpos_sg_src, $rpos_sg_box): string {
    if ($rpos_sg_slug === null || !isset($rpos_sg_layers[$name]) || ($name === 'decor' && $rpos_sg_small)) {
        return '';
    }

    return '<img class="rpos-sl rpos-sl-' . $name . '" src="' . rpos_e($rpos_sg_src('seasons/' . $rpos_sg_slug . '/' . $name)) . '" style="' . $rpos_sg_box($rpos_sg_layers[$name]) . '" alt="" draggable="false" decoding="async">';
};
// each face: the season's own, else the plain Sinag's (with the costume's features off while it shows)
$rpos_sg_faces = '';
$rpos_sg_hides = [];
foreach (\Radiance\SinagSeason::FACES as $rpos_sg_kind) {
    $rpos_sg_own = $rpos_sg_costume !== null && array_key_exists($rpos_sg_kind, (array) ($rpos_sg_costume['faces'] ?? []));
    $rpos_sg_face = $rpos_sg_own ? $rpos_sg_costume['faces'][$rpos_sg_kind] : ($rpos_sg_everyday[$rpos_sg_kind] ?? null);
    if (!is_array($rpos_sg_face)) {
        continue;
    }
    $rpos_sg_hide = array_values(array_intersect(\Radiance\SinagSeason::BASE, (array) ($rpos_sg_face['hides'] ?? [])));
    if (!empty($rpos_sg_face['box'])) {
        $rpos_sg_stem = $rpos_sg_own ? 'seasons/' . $rpos_sg_slug . '/face-' . $rpos_sg_kind : 'everyday/' . $rpos_sg_kind;
        $rpos_sg_faces .= '<img class="rpos-sf rpos-sf-' . $rpos_sg_kind . '" src="' . rpos_e($rpos_sg_src($rpos_sg_stem)) . '" style="' . $rpos_sg_box($rpos_sg_face['box']) . '" alt="" draggable="false" decoding="async">';
        if (isset($rpos_sg_layers['features'])) {
            $rpos_sg_hide[] = 'features';
        }
    }
    if ($rpos_sg_hide !== []) {
        $rpos_sg_hides[$rpos_sg_kind] = implode(' ', $rpos_sg_hide);
    }
}
// the held prop moves with the hand that holds it (#221): it sits in a box the size and place of that hand, which sways
// as the hand does (rpos-sinag.css, rpos-sinag-motion.css); a prop in both hands has both hands bob together, upright
$rpos_sg_hold = $rpos_sg_slug !== null && isset($rpos_sg_layers['held']) ? \Radiance\SinagSeason::held_by($rpos_sg_slug) : '';
$rpos_sg_held = static function () use ($rpos_sg_hold, $rpos_sg_layers, $rpos_sg_layer, $rpos_sg_slug, $rpos_sg_src): string {
    if ($rpos_sg_hold === '') {
        return $rpos_sg_layer('held');
    }
    [$hl, $ht, $hw, $hh] = \Radiance\SinagSeason::HANDS[$rpos_sg_hold === 'r' ? 'r' : 'l'];
    $box = array_map('floatval', array_values((array) $rpos_sg_layers['held'])) + [0.0, 0.0, 100.0];
    $style = 'left:' . round(($box[0] - $hl) / $hw * 100, 3) . '%;top:' . round(($box[1] - $ht) / $hh * 100, 3) . '%;width:' . round($box[2] / $hw * 100, 3) . '%';

    return '<span class="rpos-sl-hold rpos-sl-hold-' . $rpos_sg_hold . '"><img class="rpos-sl rpos-sl-held" src="' . rpos_e($rpos_sg_src('seasons/' . $rpos_sg_slug . '/held')) . '" style="' . $style . '" alt="" draggable="false" decoding="async"></span>';
};
$rpos_sg_ring = \Radiance\SinagSeason::src('images/sinag/ring-240.webp');
$rpos_sg_base = static function (string $name): string {
    return '<img class="rpos-sl rpos-sl-' . $name . '" src="' . rpos_e(\Radiance\SinagSeason::src('images/sinag/' . $name . '.webp')) . '" alt="" draggable="false" decoding="async">';
};
?>
<span class="rpos-sinag<?php echo $rpos_sg_small ? ' is-small' : ''; ?><?php echo $rpos_sg['class'] !== '' ? ' ' . rpos_e((string) $rpos_sg['class']) : ''; ?>" data-face="<?php echo rpos_e((string) $rpos_sg['face']); ?>"<?php echo $rpos_sg_slug !== null ? ' data-season="' . rpos_e($rpos_sg_slug) . '"' : ''; ?><?php foreach ($rpos_sg_hides as $rpos_sg_kind => $rpos_sg_hide) { echo ' data-hide-' . $rpos_sg_kind . '="' . rpos_e($rpos_sg_hide) . '"'; } ?><?php echo $rpos_sg['follow'] ? ' data-rpos-sinag' : ''; ?><?php echo $rpos_sg['still'] ? ' data-still' : ''; ?><?php echo $rpos_sg_hold === 'both' ? ' data-hold="both"' : ''; ?> style="--rpos-sinag-size:<?php echo $rpos_sg_size; ?>px" aria-hidden="true">
    <span class="rpos-sinag-body">
        <span class="rpos-sinag-halo"></span>
        <span class="rpos-sinag-art">
            <?php echo $rpos_sg_layer('behind'); ?>
            <span class="rpos-sinag-ring"><img class="rpos-sl rpos-sl-ring" src="<?php echo rpos_e($rpos_sg_ring); ?>"<?php if (!$rpos_sg_small) : ?> srcset="<?php echo rpos_e($rpos_sg_ring); ?> 240w, <?php echo rpos_e(\Radiance\SinagSeason::src('images/sinag/ring.webp')); ?> 480w" sizes="<?php echo (int) round($rpos_sg_size * 1.13); ?>px"<?php endif; ?> alt="" draggable="false" decoding="async"></span>
            <?php echo $rpos_sg_layer('mid'); ?>
            <?php echo $rpos_sg_base('face'); ?>
            <span class="rpos-sinag-face">
                <span class="rpos-sinag-eyes"><?php echo $rpos_sg_base('eye-l') . $rpos_sg_base('eye-r'); ?></span>
                <?php echo $rpos_sg_base('mouth'); ?>
                <?php echo $rpos_sg_layer('features') . $rpos_sg_faces . $rpos_sg_layer('hat'); ?>
            </span>
            <?php echo $rpos_sg_held(); ?>
            <?php echo $rpos_sg_base('hand-l') . $rpos_sg_base('hand-r'); ?>
            <?php echo $rpos_sg_layer('decor') . $rpos_sg_layer('front'); ?>
        </span>
    </span>
</span>
