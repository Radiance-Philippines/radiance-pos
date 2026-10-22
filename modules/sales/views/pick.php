<?php
/*
 * The suggestions under the Update dialog's customer / employee box (jQuery UI autocomplete there): choosing one
 * puts its name in the box and its id in the hidden field (public/js/rpos-sales-manage.js).
 */
?>
<?php if ($suggestions !== []) : ?>
    <ul class="rpos-suggest-list" role="listbox">
        <?php foreach ($suggestions as $i => $suggestion) : ?>
            <li role="option" id="<?php echo rpos_e('pick_' . $target . '_' . $i); ?>" class="rpos-suggest-item" data-value="<?php echo rpos_e($suggestion['value']); ?>" data-name="<?php echo rpos_e($suggestion['name'] ?? $suggestion['label']); ?>" aria-selected="false"><?php echo rpos_e($suggestion['label']); ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
