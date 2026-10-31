<?php
/*
 * The tutorials (#103, Tutorials::index): every one of the person's screens, by group, each a card with its poster,
 * title and line, opening the video in the slide-over. $groups: group => ids
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-tutorials.css')); ?>">
<div class="rpos-tutorials">
    <header class="rpos-tutorials-head">
        <div class="rpos-tutorials-sun" aria-hidden="true"><?php $rpos_sinag = ['id' => 'rpos-tutorials-sinag', 'face' => 'success', 'size' => 72]; require dirname(__DIR__, 2) . '/templates/views/sinag.php'; ?></div>
        <div>
            <h1 class="rpos-tutorials-title"><?php echo rpos_t('rpos_tutorials_title'); ?></h1>
            <p class="rpos-tutorials-lead"><?php echo rpos_t('rpos_tutorials_lead'); ?></p>
            <?php if (!empty($cert)) : /* Certified Radiance (#162): the badge these lead to */ ?>
            <p class="rpos-tutorials-cert"><a class="tw-btn tw-btn-primary tw-btn-sm" href="<?php echo rpos_e(rpos_url('certification')); ?>"><?php \Radiance\Lang::load('rpos_cert'); echo rpos_icon('award'); echo rpos_t('rpos_cert_get'); ?>: <?php echo rpos_t('rpos_cert_title'); ?> →</a></p>
            <?php endif; ?>
        </div>
    </header>
    <?php if ($groups === []) : ?>
        <p class="rpos-note"><?php echo rpos_t('rpos_tutorials_none'); ?></p>
    <?php endif; ?>
    <?php foreach ($groups as $rpos_group => $rpos_ids) : ?>
    <section class="rpos-tutorials-group" aria-labelledby="rpos-tutorials-<?php echo rpos_e($rpos_group); ?>">
        <h2 id="rpos-tutorials-<?php echo rpos_e($rpos_group); ?>"><?php echo rpos_t('rpos_tutorials_group_' . $rpos_group); ?></h2>
        <ul class="rpos-tutorials-grid">
            <?php foreach ($rpos_ids as $rpos_id) : ?>
            <?php $rpos_key = \Radiance\Tutorials::key($rpos_id); $rpos_poster = \Radiance\Tutorials::poster($rpos_id); ?>
            <li class="rpos-tutorials-card" data-rpos-tutorial-card="<?php echo rpos_e($rpos_id); ?>">
                <?php echo Tutorials::link($rpos_id,
                    '<span class="rpos-tutorials-poster">' . ($rpos_poster !== null ? '<img src="' . rpos_e(rpos_asset($rpos_poster)) . '" alt="" loading="lazy" decoding="async" width="480" height="270">' : '')
                    . '<span class="rpos-tutorials-play" aria-hidden="true"><span class="glyphicon glyphicon-play"></span></span></span>'
                    . '<span class="rpos-tutorials-card-text"><strong>' . rpos_t($rpos_key . '_title') . '</strong><span>' . rpos_t($rpos_key . '_lead') . '</span></span>',
                    'modal-dlg rpos-tutorials-open'); ?>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endforeach; ?>
</div>
