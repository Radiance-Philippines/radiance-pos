<?php /* A repeating row's + and − (OSPOS's add_<x> / remove_<x> glyphicons, here buttons), as Settings draws them */ ?>
<button type="button" class="add_<?= rpos_e($rpos_rows) ?> glyphicon glyphicon-plus" data-rpos-cat-add aria-label="<?= rpos_t('rpos_catalogue_add_row') ?>" title="<?= rpos_t('rpos_catalogue_add_row') ?>"></button>
<span>&nbsp;&nbsp;</span>
<button type="button" class="remove_<?= rpos_e($rpos_rows) ?> glyphicon glyphicon-minus" data-rpos-cat-remove aria-label="<?= rpos_t('rpos_catalogue_remove_row') ?>" title="<?= rpos_t('rpos_catalogue_remove_row') ?>"></button>
