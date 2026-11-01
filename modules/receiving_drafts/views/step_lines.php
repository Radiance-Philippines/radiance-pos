<?php
/*
 * Step 2, the lines: each page's photo is read on this phone or PC (the DR reader of Supplier papers, PaddleOCR in the
 * browser: nothing leaves the device but the text), and the shop's DR parser turns the text into the DR's lines, its
 * number, date and totals (core/Pos/Dr_parser). The text read stays in the box under the photo: a line the reader got
 * wrong is corrected there and read again; a page with no photo (or a reader that cannot run here) is typed there.
 * Attaching a DR to a receiving made by hand (#205, $attach), the lines are optional: Skip goes to its number and date.
 */
?>
<section class="rpos-drafts-card">
    <h2><?php echo rpos_icon('eye-open'); ?><?php echo rpos_t('rpos_drafts_step_lines'); ?></h2>
    <p class="rpos-drafts-help"><?php echo rpos_t('rpos_drafts_lines_help'); ?></p>
    <p class="rpos-drafts-ocr-offline" role="status" hidden data-rpos-drafts-offline><?php echo rpos_icon('warning-sign'); ?><?php echo rpos_t('rpos_drafts_offline'); ?></p>
    <?php if ($pages === []) : ?>
        <div class="rpos-drafts-empty">
            <p><?php echo rpos_t('rpos_drafts_pages_none'); ?></p>
            <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'photos')); ?>" class="tw-btn tw-btn-primary"><?php echo rpos_icon('camera'); ?><?php echo rpos_t('rpos_drafts_photos_add'); ?></a>
        </div>
    <?php else : ?>
    <?php $rpos_photos = array_values(array_filter($pages, static fn (array $p): bool => (string) $p['file'] !== '')); ?>
    <?php if ($rpos_photos !== []) : ?>
    <p class="rpos-drafts-read-all">
        <button type="button" class="tw-btn tw-btn-primary" data-rpos-drafts-read-all><?php echo rpos_icon('eye-open'); ?><?php echo rpos_t('rpos_drafts_read_all', (string) count($rpos_photos)); ?></button>
    </p>
    <?php endif; ?>
    <div class="rpos-drafts-read-pages"
         data-rpos-drafts-ocr data-bundle="<?php echo rpos_e(rpos_asset('js/lib/ocr/rpos-ocr.min.js')); ?>" data-base="<?php echo rpos_e($ocr_base); ?>"
         data-read="<?php echo rpos_e(rpos_url('receiving_drafts/read/' . $rpos_id)); ?>" data-next="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'check')); ?>"
         data-first="<?php echo rpos_t('rpos_papers_ocr_first'); ?>" data-reading="<?php echo rpos_t('rpos_drafts_reading'); ?>" data-sending="<?php echo rpos_t('rpos_drafts_sending'); ?>"
         data-done="<?php echo rpos_t('rpos_drafts_read_done_js'); ?>" data-unread="<?php echo rpos_t('rpos_drafts_read_unread_js'); ?>" data-none="<?php echo rpos_t('rpos_drafts_read_none_js'); ?>"
         data-failed="<?php echo rpos_t('rpos_drafts_read_failed'); ?>" data-expired="<?php echo rpos_t('rpos_drafts_session_expired'); ?>" data-offline="<?php echo rpos_t('rpos_drafts_offline'); ?>">
        <?php foreach ($pages as $rpos_p) : $rpos_pn = (int) $rpos_p['page']; $rpos_count = count(array_filter($lines, static fn (array $l): bool => (int) $l['page'] === $rpos_pn)); ?>
        <article class="rpos-drafts-read" data-rpos-drafts-page="<?php echo $rpos_pn; ?>"<?php if ((string) $rpos_p['file'] !== '') : ?> data-src="<?php echo rpos_e(rpos_url('receiving_drafts/page_file/' . (int) $rpos_p['page_id'])); ?>"<?php endif; ?>>
            <div class="rpos-drafts-read-photo">
                <?php if ((string) $rpos_p['file'] !== '') : ?>
                <a href="<?php echo rpos_e(rpos_url('receiving_drafts/page_file/' . (int) $rpos_p['page_id'])); ?>" target="_blank" rel="noopener"><img src="<?php echo rpos_e(rpos_url('receiving_drafts/page_file/' . (int) $rpos_p['page_id'])); ?>" alt="<?php echo rpos_t('rpos_drafts_page_n', (string) $rpos_pn); ?>" loading="lazy" decoding="async"></a>
                <?php else : ?>
                <div class="rpos-drafts-page-typed"><?php echo rpos_icon('pencil'); ?><?php echo rpos_t('rpos_drafts_page_typed'); ?></div>
                <?php endif; ?>
            </div>
            <form method="post" class="rpos-drafts-read-form" action="<?php echo rpos_e(rpos_url('receiving_drafts/read/' . $rpos_id)); ?>">
                <?php echo rpos_csrf_field(); ?>
                <input type="hidden" name="page" value="<?php echo $rpos_pn; ?>">
                <h3><?php echo rpos_t('rpos_drafts_page_n', (string) $rpos_pn); ?> <span class="rpos-drafts-soft"><?php echo rpos_t('rpos_drafts_page_lines_n', (string) $rpos_count); ?></span></h3>
                <?php if ((string) $rpos_p['file'] !== '') : ?>
                <p class="rpos-drafts-read-actions">
                    <button type="button" class="tw-btn tw-btn-default" data-rpos-drafts-read><?php echo rpos_icon('eye-open'); ?><?php echo rpos_t($rpos_count > 0 ? 'rpos_drafts_read_again' : 'rpos_drafts_read_page'); ?></button>
                    <span class="rpos-drafts-ocr" role="status" aria-live="polite" data-rpos-drafts-status hidden></span>
                </p>
                <?php endif; ?>
                <label class="rpos-drafts-field rpos-drafts-field-wide"><span><?php echo rpos_t('rpos_drafts_text'); ?></span>
                    <textarea name="text" rows="8" wrap="off" class="tw-input rpos-drafts-text" spellcheck="false" autocapitalize="characters" placeholder="<?php echo rpos_t('rpos_drafts_text_example'); ?>" data-rpos-drafts-text><?php echo rpos_e((string) $rpos_p['ocr_text']); ?></textarea>
                    <small><?php echo rpos_t('rpos_drafts_text_help'); ?></small>
                </label>
                <button type="submit" class="tw-btn tw-btn-default"><?php echo rpos_icon('refresh'); ?><?php echo rpos_t('rpos_drafts_read_text'); ?></button>
            </form>
        </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="rpos-drafts-pager">
        <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'photos')); ?>" class="tw-btn tw-btn-default"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_drafts_back'); ?></a>
        <?php if ($attach !== null) : /* #205: a DR attached afterwards may keep just its photos, number and date */ ?>
        <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'submit')); ?>" class="tw-btn tw-btn-default" id="rpos-drafts-skip-lines"><?php echo rpos_icon('forward'); ?><?php echo rpos_t('rpos_drafts_attach_skip_lines'); ?></a>
        <?php endif; ?>
        <a href="<?php echo rpos_e(Receiving_drafts::step_link($rpos_id, 'check')); ?>" class="tw-btn tw-btn-primary" data-rpos-drafts-next><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_drafts_next_check'); ?></a>
    </div>
</section>
