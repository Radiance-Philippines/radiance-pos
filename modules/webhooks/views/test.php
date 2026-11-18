<?php
/*
 * Office > Webhooks (#382): the answer of "Test the mapping": what the form's mapping finds in the sample, and what the action
 * would do with it. Nothing is written. $state (ok | failed | nothing | not_data | big | incomplete), $from (sample | last), $result,
 * $found (field => value or null), $errors.
 */
$from = $from ?? 'sample';
?>
<div class="rpos-wh-testbox is-<?php echo rpos_e($state); ?>" data-rpos-wh-test-state="<?php echo rpos_e($state); ?>" role="status">
<?php if ($state === 'ok' || $state === 'failed') : ?>
    <p><b><?php echo rpos_icon($state === 'ok' ? 'circle-check' : 'circle-alert'); ?><?php echo rpos_t($state === 'ok' ? 'rpos_hooks_test_ok' : 'rpos_hooks_test_failed'); ?></b>
        <small><?php echo rpos_t($from === 'last' ? 'rpos_hooks_test_on_last' : 'rpos_hooks_test_on_sample'); ?></small></p>
    <p><?php echo rpos_e($result); ?></p>
    <?php if (!empty($found)) : ?>
    <table class="rpos-wh-table">
        <tbody>
            <?php foreach ($found as $rpos_field => $rpos_value) : ?>
            <tr><th scope="row"><?php echo rpos_e((string) $rpos_field); ?></th><td><?php echo $rpos_value === null ? '<em>' . rpos_t('rpos_hooks_test_missing') . '</em>' : '<code>' . rpos_e($rpos_value) . '</code>'; ?></td></tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
<?php elseif ($state === 'incomplete') : ?>
    <p><?php echo rpos_icon('circle-alert'); ?><?php echo rpos_t('rpos_hooks_test_incomplete'); ?></p>
<?php elseif ($state === 'nothing') : ?>
    <p><?php echo rpos_icon('circle-help'); ?><?php echo rpos_t('rpos_hooks_test_nothing'); ?></p>
<?php elseif ($state === 'big') : ?>
    <p><?php echo rpos_icon('circle-alert'); ?><?php echo rpos_t('rpos_hooks_test_big'); ?></p>
<?php else : ?>
    <p><?php echo rpos_icon('circle-alert'); ?><?php echo rpos_t('rpos_hooks_test_not_data'); ?></p>
<?php endif; ?>
</div>
