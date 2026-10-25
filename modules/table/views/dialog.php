<?php
/*
 * The slide-over record dialog (RadOSPOS's bootstrap3-dialog with class modal-dlg: the same markup and classes, so the
 * Radiance CSS slides it in from the right, 560 px, full width on a phone), as a native <dialog> (focus stays inside,
 * Esc closes it). public/js/rpos-dialog.js opens it when a [data-rpos-dialog] link has loaded its form into
 * #rpos-dialog-message, sets the title and the footer buttons, and closes it on "rpos-dialog-close".
 * The toasts (top centre, C-091), said by Sinag in a speech bubble (#108, public/js/rpos-toast.js): one Sinag for them
 * all and the bubbles beside it, in a popover so they show above an open dialog.
 */
// its "Loading, please wait..." while a form loads (bootstrap-table's wording, as OSPOS's lists show it)
\Radiance\Lang::load('bootstrap_tables');
// and "Unexpected error" for a request that failed without saying why (it showed as "error_unknown", #108)
\Radiance\Lang::load('error');
?>
<dialog id="rpos-dialog" class="modal bootstrap-dialog modal-dlg type-primary size-normal rpos-dialog" aria-labelledby="rpos-dialog-title" data-close-label="<?= rpos_t('common_close') ?>" data-error-label="<?= rpos_t('error_unknown') ?>" data-loading-label="<?= rpos_t('tables_loading') ?>">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <div class="bootstrap-dialog-header">
                    <div class="bootstrap-dialog-close-button" style="display: block;">
                        <button type="button" class="close" aria-label="<?= rpos_t('common_close') ?>" data-rpos-dialog-close>&times;</button>
                    </div>
                    <div class="bootstrap-dialog-title" id="rpos-dialog-title" tabindex="-1" autofocus></div>
                </div>
            </div>
            <div class="modal-body">
                <div class="bootstrap-dialog-body">
                    <div class="bootstrap-dialog-message" id="rpos-dialog-message"></div>
                </div>
            </div>
            <div class="modal-footer" style="display: block;">
                <div class="bootstrap-dialog-footer">
                    <div class="bootstrap-dialog-footer-buttons" id="rpos-dialog-buttons"></div>
                </div>
            </div>
        </div>
    </div>
</dialog>
<div id="rpos-toasts" class="rpos-toasts" popover="manual" role="status" aria-live="polite" data-close-label="<?= rpos_t('common_close') ?>" data-error-label="<?= rpos_t('error_unknown') ?>">
    <div class="rpos-toast-sinag" aria-hidden="true"><?php $rpos_sinag = ['id' => 'rpos-toast-sinag', 'face' => 'success', 'size' => 68]; require dirname(__DIR__, 2) . '/templates/views/sinag.php'; ?></div>
    <div class="rpos-toast-stack"></div>
</div>
