<?php /* The Kitchen screen for a person without the "kitchen" grant: the shop's layout, the plain refusal */ ?>
<div class="tw-col-12">
    <p class="rpos-no-access" role="alert"><?php echo rpos_e(\Radiance\Refusal::no_permission(\Radiance\Lang::line('module_kitchen'))); ?></p>
</div>
