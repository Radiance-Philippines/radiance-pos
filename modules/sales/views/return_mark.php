<?php
/*
 * A return's receipt names the receipt it returns and why (#350; Returns::mark): "Return for POS 40658" and the reason,
 * on the paper too. The reason is printed as the VOID slip prints its own (views/void_slip.php): its label, then the
 * reason with its words ("Reason | Exchange for another item: words"), so there is one colon, never two. A device's return
 * that sent neither says so. Nothing else of the receipt changes.
 */
$return_mark = $r['return_mark'] ?? null;
if ($return_mark === null) {
    return;
}
?>
<div class="rpos-return-mark" id="rpos-return-mark">
    <?php if ($return_mark['for'] !== null) : ?>
        <div id="rpos-return-for"><?php echo rpos_e(\Radiance\Lang::line('rpos_return_mark_for', $return_mark['for'])); ?></div>
    <?php endif; ?>
    <dl class="rpos-return-mark-lines">
        <div><dt><?php echo rpos_t('rpos_return_reason_label'); ?></dt><dd id="rpos-return-mark-reason"><?php echo rpos_e($return_mark['reason']); ?></dd></div>
    </dl>
</div>
