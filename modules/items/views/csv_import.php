<?php
/*
 * "Item Import from CSV" (RadOSPOS views/items/form_csv_import.php): the template to download, the file to send.
 * A problem comes back here, with the lines that failed (nothing is imported then).
 */
?>
<div id="csv_form_wrap" data-rpos-dialog-default="submit">
<ul id="error_message_box" class="error_message_box"<?= $message === null ? ' hidden' : '' ?>>
    <?php if ($message !== null) : ?>
    <li><label class="has-error" for="file_path"><?= rpos_e($message) ?></label></li>
    <?php endif; ?>
</ul>

<form action="<?= rpos_e(rpos_url('items/import_csv_file')) ?>" id="csv_form" enctype="multipart/form-data" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e(rpos_url('items/import_csv_file')) ?>" hx-encoding="multipart/form-data" hx-target="#csv_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <fieldset id="item_basic_info">
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <div class="tw-col-12">
                <a href="<?= rpos_e(rpos_url('items/generate_csv_file')) ?>" download><?= rpos_icon('download-alt') ?><?= rpos_t('common_download_import_template') ?></a>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <div class="tw-col-12">
                <div class="fileinput fileinput-new input-group tw-input-group rpos-csv-file" data-provides="fileinput">
                    <div class="tw-input" data-trigger="fileinput"><i class="glyphicon glyphicon-file fileinput-exists"></i> <span class="fileinput-filename" data-rpos-filename></span></div>
                    <span class="tw-input-group-addon tw-input-group-addon-sm tw-btn btn-file"><span class="fileinput-new"><?= rpos_icon('file-up') ?><?= rpos_t('common_import_select_file') ?></span><span class="fileinput-exists"><?= rpos_icon('file-up') ?><?= rpos_t('common_import_change_file') ?></span><input type="file" id="file_path" name="file_path" accept=".csv,text/csv"></span>
                    <a href="#" class="tw-input-group-addon tw-input-group-addon-sm tw-btn fileinput-exists" data-dismiss="fileinput"><?= rpos_icon('remove') ?><?= rpos_t('common_import_remove_file') ?></a>
                </div>
            </div>
        </div>
    </fieldset>
</form>
</div>
