<?php
/*
 * "Customer Import from CSV": the template to download, the file to
 * send. Without a file the dialog says so ("Full path to CSV file required"); the result is a toast.
 */
?>
<div id="csv_form_wrap" data-rpos-dialog-default="submit">
<?= $this->error_box($errors) ?>

<form action="<?= rpos_e(rpos_url('customers/do_csv_import')) ?>" id="csv_form" enctype="multipart/form-data" method="post" accept-charset="utf-8" novalidate
    hx-post="<?= rpos_e(rpos_url('customers/do_csv_import')) ?>" hx-encoding="multipart/form-data" hx-target="#csv_form_wrap" hx-swap="outerHTML" hx-sync="this:drop" hx-indicator="#rpos-dialog" data-rpos-dialog-form>
    <?= rpos_csrf_field() ?>
    <fieldset id="item_basic_info">
        <div class="form-group tw-form-group form-group-sm tw-form-group-sm">
            <div class="tw-col-12">
                <a href="<?= rpos_e(rpos_url('customers/csv')) ?>" download><?= rpos_icon('download-alt') ?><?= rpos_t('common_download_import_template') ?></a>
            </div>
        </div>

        <div class="form-group tw-form-group form-group-sm tw-form-group-sm<?= isset($errors['file_path']) ? ' has-error' : '' ?>">
            <div class="tw-col-12">
                <div class="fileinput fileinput-new input-group tw-input-group rpos-csv-file" data-provides="fileinput">
                    <div class="tw-input" data-trigger="fileinput"><i class="glyphicon glyphicon-file fileinput-exists"></i> <span class="fileinput-filename" data-rpos-filename></span></div>
                    <span class="tw-input-group-addon tw-input-group-addon-sm tw-btn btn-file"><span class="fileinput-new"><?= rpos_icon('file-up') ?><?= rpos_t('common_import_select_file') ?></span><span class="fileinput-exists"><?= rpos_icon('file-up') ?><?= rpos_t('common_import_change_file') ?></span><input type="file" id="file_path" name="file_path" aria-label="<?= rpos_t('common_import_select_file') ?>" accept=".csv,text/csv"></span>
                    <a href="#" class="tw-input-group-addon tw-input-group-addon-sm tw-btn fileinput-exists" data-dismiss="fileinput"><?= rpos_icon('remove') ?><?= rpos_t('common_import_remove_file') ?></a>
                </div>
            </div>
        </div>
    </fieldset>
</form>
</div>
