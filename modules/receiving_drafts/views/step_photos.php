<?php
/*
 * Step 1, the photos: the branch the goods came to, the supplier (it finds the DR's wording remembered for it), and a
 * photo of every page of the DR (several at once; more can be added). A page with no photo can be added to type its
 * lines (the demo shop keeps no photos). Before the draft exists this is the Upload DR form itself. Attaching a DR to
 * a receiving made by hand (#205, $attach): the branch is the receiving's, the supplier starts as the receiving's.
 */
$rpos_location = $draft !== null ? (int) $draft['location_id'] : (int) array_key_first($locations);
$rpos_supplier = $draft !== null ? (int) $draft['supplier_id'] : (int) ($attach['supplier_id'] ?? 0);
?>
<section class="rpos-drafts-card">
    <h2><?php echo rpos_icon('camera'); ?><?php echo rpos_t('rpos_drafts_step_photos'); ?></h2>
    <p class="rpos-drafts-help"><?php echo rpos_t($attach !== null ? 'rpos_drafts_attach_photos_help' : 'rpos_drafts_photos_help'); ?></p>
    <?php if ($attach === null && $locations === []) : ?>
        <div class="tw-alert tw-alert-warning" role="alert"><?php echo rpos_t('rpos_drafts_error_location'); ?></div>
    <?php else : ?>
    <form method="post" enctype="multipart/form-data" class="rpos-drafts-form" action="<?php echo rpos_e($draft === null ? rpos_url('receiving_drafts/create') : rpos_url('receiving_drafts/header/' . $rpos_id)); ?>">
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="step" value="photos">
        <?php if ($attach !== null && $draft === null) : ?><input type="hidden" name="attach_to" value="<?php echo (int) $attach['receiving_id']; ?>"><?php endif; ?>
        <div class="rpos-drafts-fields">
            <?php if ($attach !== null) : ?>
            <p class="rpos-drafts-field"><span><?php echo rpos_t('rpos_drafts_attach_to'); ?></span>
                <strong><a href="<?php echo rpos_e(rpos_url('receivings/receipt/' . (int) $attach['receiving_id'])); ?>">RECV <?php echo (int) $attach['receiving_id']; ?></a></strong>
                <small><?php echo rpos_e(date('M j, Y g:i A', (int) strtotime((string) $attach['receiving_time']))); ?><?php echo trim((string) $attach['reference']) !== '' ? ' · ' . rpos_e((string) $attach['reference']) : ''; ?></small>
            </p>
            <?php else : ?>
            <label class="rpos-drafts-field"><span><?php echo rpos_t('rpos_drafts_branch'); ?></span>
                <select name="location_id" class="tw-input" required>
                    <?php foreach ($locations as $rpos_lid => $rpos_lname) : ?>
                    <option value="<?php echo (int) $rpos_lid; ?>"<?php echo (int) $rpos_lid === $rpos_location ? ' selected' : ''; ?>><?php echo rpos_e((string) $rpos_lname); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php endif; ?>
            <label class="rpos-drafts-field"><span><?php echo rpos_t('suppliers_supplier'); ?></span>
                <select name="supplier_id" class="tw-input">
                    <option value="0"><?php echo rpos_t('rpos_drafts_supplier_later'); ?></option>
                    <?php foreach ($suppliers as $rpos_sid => $rpos_sname) : ?>
                    <option value="<?php echo (int) $rpos_sid; ?>"<?php echo (int) $rpos_sid === $rpos_supplier ? ' selected' : ''; ?>><?php echo rpos_e((string) $rpos_sname); ?></option>
                    <?php endforeach; ?>
                </select>
                <small><?php echo rpos_t('rpos_drafts_supplier_help'); ?></small>
            </label>
            <?php if ($draft === null) : ?>
            <label class="rpos-drafts-field rpos-drafts-field-wide"><span><?php echo rpos_t('rpos_drafts_photos'); ?></span>
                <input type="file" name="photos[]" class="tw-input" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" multiple<?php echo $demo ? ' disabled' : ''; ?>>
                <small><?php echo rpos_t($demo ? 'rpos_drafts_demo_no_photos' : 'rpos_drafts_photos_pick'); ?></small>
            </label>
            <?php endif; ?>
        </div>
        <div class="rpos-drafts-pager">
            <a href="<?php echo rpos_e($attach !== null ? rpos_url('receivings/receipt/' . (int) $attach['receiving_id']) : rpos_url('receiving_drafts')); ?>" class="tw-btn tw-btn-default"><?php echo rpos_icon('arrow-left'); ?><?php echo rpos_t('rpos_drafts_back'); ?></a>
            <?php if ($draft !== null) : ?>
            <button type="submit" name="go" value="" class="tw-btn tw-btn-default"><?php echo rpos_icon('save'); ?><?php echo rpos_t('rpos_drafts_save'); ?></button>
            <?php endif; ?>
            <button type="submit" name="go" value="next" class="tw-btn tw-btn-primary" data-rpos-drafts-busy="<?php echo rpos_t('rpos_drafts_uploading'); ?>"><?php echo rpos_icon('arrow-right'); ?><?php echo rpos_t('rpos_drafts_next_lines'); ?></button>
        </div>
    </form>
    <?php endif; ?>
</section>

<?php if ($draft !== null) : ?>
<section class="rpos-drafts-card">
    <h2><?php echo rpos_icon('file'); ?><?php echo rpos_t('rpos_drafts_pages', (string) count($pages)); ?></h2>
    <?php if ($pages === []) : ?>
        <p class="rpos-drafts-none"><?php echo rpos_t('rpos_drafts_pages_none'); ?></p>
    <?php else : ?>
    <ul class="rpos-drafts-pages">
        <?php foreach ($pages as $rpos_p) : ?>
        <li class="rpos-drafts-page">
            <?php if ((string) $rpos_p['file'] !== '') : ?>
            <a href="<?php echo rpos_e(rpos_url('receiving_drafts/page_file/' . (int) $rpos_p['page_id'])); ?>" target="_blank" rel="noopener"><img src="<?php echo rpos_e(rpos_url('receiving_drafts/page_file/' . (int) $rpos_p['page_id'])); ?>" alt="<?php echo rpos_t('rpos_drafts_page_n', (string) (int) $rpos_p['page']); ?>" loading="lazy" decoding="async"></a>
            <?php else : ?>
            <div class="rpos-drafts-page-typed"><?php echo rpos_icon('pencil'); ?><?php echo rpos_t('rpos_drafts_page_typed'); ?></div>
            <?php endif; ?>
            <div class="rpos-drafts-page-foot">
                <strong><?php echo rpos_t('rpos_drafts_page_n', (string) (int) $rpos_p['page']); ?></strong>
                <form method="post" action="<?php echo rpos_e(rpos_url('receiving_drafts/remove_page/' . $rpos_id)); ?>" data-rpos-drafts-confirm="<?php echo rpos_t('rpos_drafts_page_remove_confirm', (string) (int) $rpos_p['page']); ?>">
                    <?php echo rpos_csrf_field(); ?>
                    <input type="hidden" name="page_id" value="<?php echo (int) $rpos_p['page_id']; ?>">
                    <button type="submit" class="tw-btn tw-btn-default tw-btn-sm"><?php echo rpos_icon('trash'); ?><?php echo rpos_t('rpos_drafts_remove'); ?></button>
                </form>
            </div>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="rpos-drafts-add-pages" action="<?php echo rpos_e(rpos_url('receiving_drafts/photos/' . $rpos_id)); ?>">
        <?php echo rpos_csrf_field(); ?>
        <label class="rpos-drafts-field"><span><?php echo rpos_t('rpos_drafts_photos_more'); ?></span>
            <input type="file" name="photos[]" class="tw-input" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" multiple<?php echo $demo ? ' disabled' : ''; ?>>
        </label>
        <button type="submit" class="tw-btn tw-btn-default"<?php echo $demo ? ' disabled' : ''; ?> data-rpos-drafts-busy="<?php echo rpos_t('rpos_drafts_uploading'); ?>"><?php echo rpos_icon('upload'); ?><?php echo rpos_t('rpos_drafts_photos_add'); ?></button>
        <button type="submit" name="blank" value="1" class="tw-btn tw-btn-default"><?php echo rpos_icon('plus'); ?><?php echo rpos_t('rpos_drafts_page_add_typed'); ?></button>
    </form>
</section>
<?php endif; ?>
