<?php
/*
 * A voided sale printed again (#97): VOID across the top of the receipt or invoice, on paper too, with the void's number,
 * when and why (Sales::void_mark), and its VOID slip on screen. Nothing of the sale's own lines changes.
 */
$mark = $r['void'] ?? null;
if ($mark === null) {
    return;
}
?>
<div class="rpos-void-mark" id="rpos-void-mark" role="note">
    <div class="rpos-void-mark-title">VOID</div>
    <?php if ($mark['number'] !== null) : ?>
        <div><?php echo rpos_e($mark['number']); ?></div>
    <?php endif; ?>
    <?php if ($mark['at'] !== null) : ?>
        <div><?php echo rpos_e($mark['at']); ?></div>
    <?php endif; ?>
    <?php if ($mark['reason'] !== null) : ?>
        <div><?php echo rpos_e($mark['reason']); ?></div>
    <?php endif; ?>
    <div class="print_hide"><a href="<?php echo rpos_e($mark['slip']); ?>"><?php echo rpos_icon('print'); ?><?php echo rpos_t('rpos_void_slip_print'); ?></a></div>
</div>
