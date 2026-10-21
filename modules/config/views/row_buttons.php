<?php /* The + / − after a repeating row (OSPOS's add_<x> / remove_<x> glyphicons, here buttons) */ ?>
<button type="button" class="add_<?php echo rpos_e($rpos_rows ?? 'stock_location'); ?> glyphicon glyphicon-plus" data-rpos-add aria-label="<?php echo rpos_t('rpos_config_add_row'); ?>" title="<?php echo rpos_t('rpos_config_add_row'); ?>"></button>
<span>&nbsp;&nbsp;</span>
<button type="button" class="remove_<?php echo rpos_e($rpos_rows ?? 'stock_location'); ?> glyphicon glyphicon-minus" data-rpos-remove aria-label="<?php echo rpos_t('rpos_config_remove_row'); ?>" title="<?php echo rpos_t('rpos_config_remove_row'); ?>"></button>
