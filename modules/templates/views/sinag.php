<?php
/*
 * Sinag, the Radiance sun (images/sinag.svg), drawn inline: one SVG with every face's parts, the face shown chosen by
 * data-face on the <svg> (public/css/rpos-toast.css swaps a few parts, nothing is a separate image) (#108):
 *   ""       the footer's: open eyes and a smile (what shows without the stylesheet too)
 *   success  a wink and a grin        info     calm
 *   warning  worried brows, a wavy mouth        danger   "oops": wide eyes, an "o", a drop of sweat
 * Used by the footer (its face looks at the mouse, public/js/rpos-footer.js), the toasts (modules/table/views/dialog.php:
 * Sinag says them, public/js/rpos-toast.js) and the setup guide (modules/setup/views/wizard.php).
 * Reads $rpos_sinag: id (its gradients' prefix, unique on the page), face, class, size, follow (the footer's sun).
 */
$rpos_s = ($rpos_sinag ?? []) + ['id' => 'rpos-sinag', 'face' => '', 'class' => '', 'size' => 80, 'follow' => false];
$rpos_g = rpos_e((string) $rpos_s['id']);
$rpos_ink = '#0C1D38';
?>
<svg class="rpos-sinag<?php echo $rpos_s['class'] !== '' ? ' ' . rpos_e((string) $rpos_s['class']) : ''; ?>" data-face="<?php echo rpos_e((string) $rpos_s['face']); ?>"<?php echo $rpos_s['follow'] ? ' data-rpos-sinag' : ''; ?> viewBox="0 0 80 80" width="<?php echo (int) $rpos_s['size']; ?>" height="<?php echo (int) $rpos_s['size']; ?>" aria-hidden="true" focusable="false">
    <defs>
        <radialGradient id="<?php echo $rpos_g; ?>-sh"><stop offset="0" stop-color="#FFAE63" stop-opacity="0.55"/><stop offset="1" stop-color="#FFAE63" stop-opacity="0"/></radialGradient>
        <radialGradient id="<?php echo $rpos_g; ?>-sc" cx="0.38" cy="0.34" r="0.75"><stop offset="0" stop-color="#FFFBEF"/><stop offset="0.45" stop-color="#FFD789"/><stop offset="1" stop-color="#F59A3E"/></radialGradient>
        <linearGradient id="<?php echo $rpos_g; ?>-sr" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#FFE2A8" stop-opacity="0"/><stop offset="0.5" stop-color="#FFD38A"/><stop offset="1" stop-color="#FFE2A8" stop-opacity="0"/></linearGradient>
    </defs>
    <g class="rpos-sinag-body">
        <circle cx="40" cy="40" r="39" fill="url(#<?php echo $rpos_g; ?>-sh)"/>
        <g class="rpos-sinag-rays">
            <path d="M40 3 L42.6 37.4 L77 40 L42.6 42.6 L40 77 L37.4 42.6 L3 40 L37.4 37.4 Z" fill="url(#<?php echo $rpos_g; ?>-sr)"/>
            <path d="M40 14 L41.6 38.4 L66 40 L41.6 41.6 L40 66 L38.4 41.6 L14 40 L38.4 38.4 Z" fill="#FFE7B8" opacity="0.8" transform="rotate(45 40 40)"/>
        </g>
        <circle cx="40" cy="40" r="18" fill="url(#<?php echo $rpos_g; ?>-sc)"/>
        <g class="rpos-sinag-face">
            <g class="rpos-sinag-eyes">
                <g class="rpos-sf-eye-l"><ellipse cx="33.2" cy="38.2" rx="2.7" ry="3.6" fill="<?php echo $rpos_ink; ?>"/><circle cx="34.1" cy="36.8" r="0.95" fill="#fff"/></g>
                <g class="rpos-sf-eye-r"><ellipse cx="46.8" cy="38.2" rx="2.7" ry="3.6" fill="<?php echo $rpos_ink; ?>"/><circle cx="47.7" cy="36.8" r="0.95" fill="#fff"/></g>
                <path class="rpos-sf-wink" display="none" d="M43.9 38.9 Q46.8 35.3 49.7 38.9" fill="none" stroke="<?php echo $rpos_ink; ?>" stroke-width="1.9" stroke-linecap="round"/>
                <g class="rpos-sf-wide" display="none"><circle cx="33.2" cy="38.4" r="3.3" fill="<?php echo $rpos_ink; ?>"/><circle cx="46.8" cy="38.4" r="3.3" fill="<?php echo $rpos_ink; ?>"/><circle cx="34.4" cy="37.1" r="1.15" fill="#fff"/><circle cx="48" cy="37.1" r="1.15" fill="#fff"/></g>
            </g>
            <path class="rpos-sf-worried" display="none" d="M30.4 33.6 L35.8 31.2 M44.2 31.2 L49.6 33.6" fill="none" stroke="<?php echo $rpos_ink; ?>" stroke-width="1.6" stroke-linecap="round"/>
            <path class="rpos-sf-raised" display="none" d="M30 32.6 Q33.1 29.9 36.2 31.6 M43.8 31.6 Q46.9 29.9 50 32.6" fill="none" stroke="<?php echo $rpos_ink; ?>" stroke-width="1.6" stroke-linecap="round"/>
            <g class="rpos-sinag-cheeks"><ellipse cx="29.4" cy="44.2" rx="2.7" ry="1.7" fill="#FF7E8A" opacity="0.45"/><ellipse cx="50.6" cy="44.2" rx="2.7" ry="1.7" fill="#FF7E8A" opacity="0.45"/></g>
            <path class="rpos-sf-smile" d="M35.6 45.2 Q40 48.8 44.4 45.2" fill="none" stroke="<?php echo $rpos_ink; ?>" stroke-width="1.8" stroke-linecap="round"/>
            <g class="rpos-sf-grin" display="none"><path d="M34.6 44.4 Q40 51.4 45.4 44.4 Q40 46.3 34.6 44.4 Z" fill="<?php echo $rpos_ink; ?>"/><path d="M37.5 47.8 Q40 49.6 42.5 47.8 Q40 46.9 37.5 47.8 Z" fill="#FF8F9B"/></g>
            <path class="rpos-sf-calm" display="none" d="M36.4 45.9 Q40 47.6 43.6 45.9" fill="none" stroke="<?php echo $rpos_ink; ?>" stroke-width="1.8" stroke-linecap="round"/>
            <path class="rpos-sf-wavy" display="none" d="M35.2 46.9 Q37.6 44.9 40 46.7 Q42.4 48.5 44.8 46.5" fill="none" stroke="<?php echo $rpos_ink; ?>" stroke-width="1.8" stroke-linecap="round"/>
            <ellipse class="rpos-sf-o" display="none" cx="40" cy="47.2" rx="2.3" ry="2.8" fill="<?php echo $rpos_ink; ?>"/>
            <path class="rpos-sf-sweat" display="none" d="M55.6 27 C57.5 29.8 57.9 31.2 57.9 32.1 A2.3 2.3 0 0 1 53.3 32.1 C53.3 31.2 53.7 29.8 55.6 27 Z" fill="#7DD3FC"/>
        </g>
    </g>
</svg>
