<?php
/* Radiance support viewing as someone (core/Support): the Academy is opened only by a person signed in as themselves */
?>
<section class="rpos-refused tw-card" role="alert">
    <div class="tw-card-body">
        <h1><?php echo rpos_t('rpos_academy_title'); ?></h1>
        <p><?php echo rpos_t('rpos_academy_viewing_as'); ?></p>
        <p><a href="<?php echo rpos_e(rpos_url('')); ?>">← <?php echo rpos_t('rpos_academy_back'); ?></a></p>
    </div>
</section>
