<?php
/*
 * The suggestions under a kit form field (jQuery UI autocomplete in RadOSPOS, the same classes so the Radiance CSS
 * draws it): one option per match; public/js/rpos-catalogue.js puts the chosen one in the form. Nothing when nothing
 * matches.
 * @var list<array{value: int, label: string}> $suggestions
 * @var string $for the field's id
 */
?>
<?php if ($suggestions !== []) : ?>
<ul class="ui-menu ui-widget ui-widget-content ui-autocomplete ui-front rpos-kit-suggest-list" role="listbox" data-for="<?= rpos_e($for) ?>">
    <?php foreach ($suggestions as $rpos_i => $rpos_s) : ?>
    <li class="ui-menu-item" role="option" id="<?= rpos_e($for . '_option_' . $rpos_i) ?>" aria-selected="false" data-value="<?= (int) $rpos_s['value'] ?>" data-label="<?= rpos_e($rpos_s['label']) ?>"><div class="ui-menu-item-wrapper"><?= rpos_e($rpos_s['label']) ?></div></li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>
