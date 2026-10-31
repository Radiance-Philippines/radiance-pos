<?php
/*
 * Radiance support: view the shop as one of its employees (#130, Sso::view_as), in the slide-over or a page ($page): the
 * shop's employees (not super), each one's "Tingnan" a POST that starts the view-only session. $people: id => name,
 * username.
 */
?>
<div class="rpos-viewas<?php echo !empty($page) ? ' is-page' : ''; ?>" data-rpos-viewas>
    <?php if (!empty($page)) : ?>
        <h1 class="rpos-viewas-title"><?php echo rpos_t('rpos_support_view_as'); ?></h1>
    <?php endif; ?>
    <p class="rpos-viewas-lead"><?php echo rpos_t('rpos_support_view_as_lead'); ?></p>
    <?php if ($people === []) : ?>
        <p class="rpos-viewas-none"><?php echo rpos_t('rpos_support_view_as_none'); ?></p>
    <?php else : ?>
    <ul class="rpos-viewas-list">
        <?php foreach ($people as $rpos_id => $rpos_person) : ?>
        <li>
            <form method="post" action="<?php echo rpos_e(rpos_url('sso/view_as/' . $rpos_id)); ?>" hx-post="<?php echo rpos_e(rpos_url('sso/view_as/' . $rpos_id)); ?>" hx-swap="none">
                <input type="hidden" name="csrf_token" value="<?php echo rpos_e(rpos_csrf_token()); ?>">
                <span class="rpos-viewas-who"><strong><?php echo rpos_e($rpos_person['name'] !== '' ? $rpos_person['name'] : $rpos_person['username']); ?></strong><span><?php echo rpos_e($rpos_person['username']); ?></span></span>
                <button type="submit" class="tw-btn tw-btn-default" data-rpos-viewas-open="<?php echo (int) $rpos_id; ?>"><?php echo rpos_icon('eye-open'); ?><?php echo rpos_t('rpos_support_view_as_open'); ?></button>
            </form>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</div>
<style>
#ospos .rpos-viewas.is-page { max-width: 640px; margin: 8px auto 32px; padding: 0 15px; }
#ospos .rpos-viewas-title { margin: 8px 0 6px; font-size: 22px; font-weight: 700; color: var(--r-ink); }
#ospos .rpos-viewas-lead { margin: 0 0 12px; font-size: 14px; line-height: 1.5; color: var(--r-muted); }
#ospos .rpos-viewas-list { margin: 0; padding: 0; list-style: none; border: 1px solid var(--r-line); border-radius: var(--r-radius-lg); }
#ospos .rpos-viewas-list li + li { border-top: 1px solid var(--r-line); }
#ospos .rpos-viewas-list form { display: flex; align-items: center; gap: 12px; margin: 0; padding: 8px 12px; }
#ospos .rpos-viewas-who { display: grid; flex: 1 1 auto; min-width: 0; }
#ospos .rpos-viewas-who strong { overflow: hidden; color: var(--r-ink); text-overflow: ellipsis; white-space: nowrap; }
#ospos .rpos-viewas-who span { font-size: 12px; color: var(--r-soft); }
#ospos .rpos-viewas-list .tw-btn { flex: none; min-height: 36px; }
@media screen and (max-width: 767px), screen and (pointer: coarse) { #ospos .rpos-viewas-list .tw-btn { min-height: 44px; } }
</style>
