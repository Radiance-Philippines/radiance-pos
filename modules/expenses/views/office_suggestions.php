<?php
/*
 * The suggestions under an office form's look-up box (the Customer of a gift card, the Supplier of an expense; jQuery UI
 * autocomplete in RadOSPOS, the same classes so the Radiance CSS draws it): choosing one puts its label in the box and
 * its id in the hidden field (public/js/rpos-office.js). Nothing when nothing matches.
 * @var list<array{value: int, label: string}> $suggestions
 * @var string $for the box's id
 */
?>
<?php if ($suggestions !== []) : ?>
<ul class="ui-menu ui-widget ui-widget-content ui-autocomplete ui-front" role="listbox" data-for="<?= rpos_e($for) ?>">
    <?php foreach ($suggestions as $rpos_i => $rpos_s) : ?>
    <li class="ui-menu-item" role="option" id="<?= rpos_e($for . '_option_' . $rpos_i) ?>" aria-selected="false" data-value="<?= (int) $rpos_s['value'] ?>" data-label="<?= rpos_e($rpos_s['label']) ?>"><div class="ui-menu-item-wrapper"><?= rpos_e($rpos_s['label']) ?></div></li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>
