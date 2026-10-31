<?php
/*
 * Home's "For you" band (#179, modules/home/views/home.php): one grid item across the dashboard's width, under its
 * first band. Its cards side by side (one column on a phone): Sinag's setup list (#158, loaded after the page shows,
 * a skeleton card until then), the free training's offer (#104) and Refer & earn (#171), each with "Hide for now"
 * (Home::hide, Home_cards: 30 days, this person only); then Home's tutorials (#103) as a slim row. The band hides
 * itself when nothing is left in it (public/js/rpos-home.js). $rail, $checklist, $training, $refer, $tutorials (Home::index)
 */
// the promos as the band's cards, each with "Hide for now" (POST home/hide: the card goes, Sinag says where it still is)
$rpos_cards = [];
foreach (['training', 'refer'] as $rpos_card) {
    $rpos_offer_after = '<button type="button" class="rpos-home-promo-hide" hx-post="' . rpos_e(rpos_url('home/hide')) . '" hx-vals="' . rpos_e((string) json_encode(['card' => $rpos_card])) . '"'
        . ' hx-target="closest [data-rpos-home-card]" hx-swap="outerHTML" title="' . rpos_t('rpos_home_hide_title') . '">' . rpos_icon('eye-off') . rpos_t('rpos_home_hide') . '</button>';
    ob_start();
    if ($rpos_card === 'training') {
        $training ??= null;
        require dirname(__DIR__, 2) . '/training/views/offer.php';
    } else {
        $refer ??= false;
        require dirname(__DIR__, 2) . '/refer/views/offer.php';
    }
    $rpos_html = trim((string) ob_get_clean());
    if ($rpos_html !== '') {
        $rpos_cards[$rpos_card] = $rpos_html;
    }
}
$rpos_offer_after = '';
?>
<section class="rpos-home-foryou" style="--p-r: <?php echo (int) $rail['phone']; ?>; --t-r: <?php echo (int) $rail['tablet']; ?>; --d-r: <?php echo (int) $rail['wide']; ?>" aria-labelledby="rpos-home-foryou-title" data-rpos-home-foryou>
    <h2 class="rpos-home-foryou-title" id="rpos-home-foryou-title"><?php echo rpos_t('rpos_home_for_you'); ?></h2>
    <div class="rpos-home-foryou-cards"<?php echo empty($checklist) && $rpos_cards === [] ? ' hidden' : ''; ?>>
        <?php if (!empty($checklist)) : /* Sinag's setup list (#158): asked for after the page shows; nothing comes back once all is set up */ ?>
        <div class="rpos-home-card rpos-home-card-loading" id="rpos-home-checklist" hx-get="<?php echo rpos_e(rpos_url('home/checklist')); ?>" hx-trigger="load" hx-swap="outerHTML" aria-busy="true">
            <span class="rpos-skeleton-box rpos-home-card-tile" aria-hidden="true"></span>
            <span class="rpos-home-card-text" aria-hidden="true"><span class="rpos-skeleton-bar" style="width: 62%"></span><span class="rpos-skeleton-bar" style="width: 38%"></span></span>
        </div>
        <?php endif; ?>
        <?php foreach ($rpos_cards as $rpos_card => $rpos_html) : ?>
        <div class="rpos-home-promo rpos-home-promo-<?php echo rpos_e($rpos_card); ?>" data-rpos-home-card="<?php echo rpos_e($rpos_card); ?>">
            <?php echo $rpos_html; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php if (!empty($tutorials)) : /* Home's tutorials (#103), here rather than under the top bar; Itago hides them on this device */ ?>
    <?php
    $rpos_tutorials = $tutorials;
    $rpos_current = 'home';
    $rpos_page_name = \Radiance\Lang::line('module_home');
    $rpos_tutorials_card = true;
    require dirname(__DIR__, 2) . '/tutorials/views/offer.php';
    ?>
    <?php endif; ?>
</section>
