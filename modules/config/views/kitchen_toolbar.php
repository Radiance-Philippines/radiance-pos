<?php
/*
 * The routing list's toolbar: the "no station" filter (a field of the list's form, so it goes with every request and a change
 * reloads the rows). $unrouted_only
 */
?>
<div id="toolbar" class="rpos-kitchen-toolbar">
    <label class="rpos-kitchen-filter" for="rpos-kitchen-unrouted-only">
        <input type="checkbox" id="rpos-kitchen-unrouted-only" name="unrouted" value="1"<?php echo !empty($unrouted_only) ? ' checked' : ''; ?>>
        <?php echo rpos_icon('eye-off'); ?><span><?php echo rpos_t('rpos_kitchen_filter_unrouted'); ?></span>
    </label>
</div>
