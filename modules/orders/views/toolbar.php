<?php
/*
 * The orders list's toolbar, inside the list's form (modules/table): the statuses to show (none ticked: all of them).
 * @var array<string, string> $statuses status => its name
 * @var list<string> $chosen
 */
?>
<div id="toolbar">
    <div class="tw-float-left form-inline tw-form-inline" role="toolbar">
        <?php echo Table_list::multiselect('status', 'status', $statuses, $chosen, \Radiance\Lang::line('rpos_orders_all_statuses')); ?>
    </div>
</div>
