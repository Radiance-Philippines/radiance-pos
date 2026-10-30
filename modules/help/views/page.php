<?php
/*
 * Help / FAQ (#170, Help::index): Sinag and the search box, then the person's questions by group, each a disclosure
 * with its answer and the tutorials it points to (the slide-over); then how to reach Radiance. help#q-<id> opens one
 * (public/js/rpos-help.js). $groups: group => ids, $tutorials: the person's tutorials, $training: may ask for it.
 */
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-tutorials.css')); ?>">
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-help.css')); ?>">
<script src="<?php echo rpos_asset('js/rpos-help.js'); ?>" defer></script>
<div class="rpos-help" data-rpos-help>
    <header class="rpos-help-head">
        <div class="rpos-help-sun" aria-hidden="true"><?php $rpos_sinag = ['id' => 'rpos-help-sinag', 'face' => 'info', 'size' => 72]; require dirname(__DIR__, 2) . '/templates/views/sinag.php'; ?></div>
        <div class="rpos-help-intro">
            <h1 class="rpos-help-title"><?php echo rpos_t('rpos_help_title'); ?></h1>
            <p class="rpos-help-lead"><?php echo rpos_t('rpos_help_lead'); ?></p>
        </div>
    </header>
    <?php if ($groups === []) : ?>
        <p class="rpos-note"><?php echo rpos_t('rpos_help_none'); ?></p>
    <?php else : ?>
    <div class="rpos-help-search">
        <label class="tw-sr-only" for="rpos-help-find"><?php echo rpos_t('rpos_help_search'); ?></label>
        <span class="glyphicon glyphicon-search" aria-hidden="true"></span>
        <input type="search" id="rpos-help-find" class="tw-input" autocomplete="off" placeholder="<?php echo rpos_t('rpos_help_search_placeholder'); ?>" data-rpos-help-find>
    </div>
    <p class="rpos-help-nothing" role="status" hidden data-rpos-help-nothing><?php echo rpos_t('rpos_help_search_none'); ?></p>
    <?php endif; ?>
    <?php foreach ($groups as $rpos_group => $rpos_ids) : ?>
    <section class="rpos-help-group" aria-labelledby="rpos-help-<?php echo rpos_e($rpos_group); ?>" data-rpos-help-group>
        <h2 id="rpos-help-<?php echo rpos_e($rpos_group); ?>"><?php echo rpos_t('rpos_help_group_' . $rpos_group); ?></h2>
        <?php foreach ($rpos_ids as $rpos_id) : ?>
        <?php $rpos_key = \Radiance\Help::key($rpos_id); $rpos_watch = array_values(array_intersect(\Radiance\Help::ALL[$rpos_id][2], $tutorials)); ?>
        <details class="rpos-help-q" id="q-<?php echo rpos_e($rpos_id); ?>" data-rpos-help-q>
            <summary><?php echo rpos_t($rpos_key . '_q'); ?></summary>
            <div class="rpos-help-a">
                <?php foreach (\Radiance\Help::paragraphs(\Radiance\Lang::line($rpos_key . '_a')) as $rpos_p) : ?>
                <p><?php echo rpos_e($rpos_p); ?></p>
                <?php endforeach; ?>
                <?php if ($rpos_watch !== []) : ?>
                <p class="rpos-help-watch">
                    <?php foreach ($rpos_watch as $rpos_t) : ?>
                        <?php echo Tutorials::link($rpos_t, '<span aria-hidden="true">▶</span> ' . rpos_t('rpos_help_watch') . ': ' . rpos_t(\Radiance\Tutorials::key($rpos_t) . '_title'), 'modal-dlg rpos-tutorials-offer-go'); ?>
                    <?php endforeach; ?>
                </p>
                <?php endif; ?>
            </div>
        </details>
        <?php endforeach; ?>
    </section>
    <?php endforeach; ?>
    <aside class="rpos-help-contact" aria-labelledby="rpos-help-contact">
        <h2 id="rpos-help-contact"><?php echo rpos_t('rpos_help_contact_title'); ?></h2>
        <ul>
            <li><span class="glyphicon glyphicon-comment" aria-hidden="true"></span> <?php echo rpos_t('rpos_help_contact_team'); ?></li>
            <li><span class="glyphicon glyphicon-envelope" aria-hidden="true"></span> <?php echo rpos_t('rpos_help_contact_email'); ?> <a href="mailto:support@radianceph.com">support@radianceph.com</a>
                <small><?php echo rpos_t('rpos_help_contact_note'); ?></small></li>
            <?php if ($tutorials !== []) : ?>
            <li><span class="rpos-help-play" aria-hidden="true">▶</span> <a href="<?php echo rpos_e(rpos_url('tutorials')); ?>"><?php echo rpos_t('rpos_help_contact_tutorials'); ?></a></li>
            <?php endif; ?>
            <?php if (!empty($training)) : ?>
            <li><span class="glyphicon glyphicon-calendar" aria-hidden="true"></span> <a href="<?php echo rpos_e(rpos_url('training')); ?>"><?php echo rpos_t('rpos_help_contact_training'); ?></a></li>
            <?php endif; ?>
        </ul>
    </aside>
</div>
