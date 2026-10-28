<?php /* OSPOS's no_access page (views/no_access.php), in the Radiance layout, for an employee without the "office" grant */ ?>
<div class="tw-col-12">
    <p class="rpos-no-access" role="alert"><?php echo rpos_e(\Radiance\Refusal::no_permission(\Radiance\Lang::line('module_office'))); ?></p>
</div>
