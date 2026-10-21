<?php
/*
 * The suggestions under a register field (jQuery UI autocomplete in RadOSPOS): one option per match; choosing one
 * puts its value in the field and sends the field's form (public/js/rpos-sales.js). Nothing when nothing matches.
 */
?>
<?php if ($suggestions !== []) : ?>
    <ul class="rpos-suggest-list" data-term="<?php echo rpos_e($term); ?>">
        <?php foreach ($suggestions as $i => $suggestion) : ?>
            <li role="option" id="<?php echo rpos_e($target . '_option_' . $i); ?>" class="rpos-suggest-item" data-value="<?php echo rpos_e($suggestion['value']); ?>" aria-selected="false"><?php echo rpos_e($suggestion['label']); ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
