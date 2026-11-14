<?php
/*
 * A return's receipt names the receipt it returns and why (#350; Returns::mark): "Return for POS 40658" and the reason,
 * on the paper too. A device's return that sent neither says so. Nothing else of the receipt changes.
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
    <div id="rpos-return-reason"><?php echo rpos_e(\Radiance\Lang::line('rpos_return_mark_reason', $return_mark['reason'])); ?></div>
</div>
