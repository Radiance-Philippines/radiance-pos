<?php
/*
 * The suggestions under the item and supplier boxes (jQuery UI autocomplete in RadOSPOS): one option per match;
 * choosing one puts its value in the box and sends the box's form (public/js/rpos-receivings.js). Nothing when
 * nothing matches.
 */
?>
<?php if ($suggestions !== []) : ?>
    <ul class="rpos-suggest-list" data-term="<?php echo rpos_e($term); ?>">
        <?php foreach ($suggestions as $i => $suggestion) : ?>
            <li role="option" id="<?php echo rpos_e($target . '_option_' . $i); ?>" class="rpos-suggest-item" data-value="<?php echo rpos_e($suggestion['value']); ?>" aria-selected="false"><?php echo rpos_e($suggestion['label']); ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
