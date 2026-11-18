<?php
/*
 * Manage areas (#392, T2), in the slide-over: each active area with its tables, rename (the field and Save), earlier and
 * later in the order, Archive; an Add area row; the archived ones with Restore. Every button posts and the dialog is
 * drawn again (Config::mesa_manage_answer), the strip behind it out of band. An area that still has active tables, or the
 * last one, is not archived: the answer says why. Nothing is deleted.
 * @var list<array{area_id: int, name: string, sort: int, deleted: int, tables: int}> $areas
 * @var list<array{area_id: int, name: string, sort: int, deleted: int, tables: int}> $archived
 * @var string $message a refusal's words ('' for none)
 * @var int $edited the area whose rename was refused (0: the Add row), with $typed what was typed
 * @var string $typed
 */
use RposConfig\Form;
use RposConfig\Mesa;

$rpos_post = static fn (string $action, int $id, string $vals = ''): string => ' hx-post="' . rpos_e(rpos_url('config/' . $action . '/' . $id)) . '"' . ($vals !== '' ? ' hx-vals=\'' . $vals . '\'' : '')
    . ' hx-target="#rpos-mesa-manage" hx-swap="outerHTML" hx-sync="#rpos-mesa-manage:queue last"';
$rpos_count = count($areas);
?>
<div id="rpos-mesa-manage" class="rpos-mesa-manage">
    <p class="rpos-mesa-help"><?php echo rpos_t('rpos_mesa_areas_lead'); ?></p>
    <ul class="error_message_box" id="error_message_box"<?php echo $message !== '' ? ' role="alert"' : ' hidden'; ?>>
        <?php if ($message !== '') : ?><li><label class="has-error"><?php echo rpos_e($message); ?></label></li><?php endif; ?>
    </ul>
    <ul class="rpos-mesa-area-list" role="list">
        <?php foreach ($areas as $rpos_i => $rpos_a) : ?>
            <?php $rpos_id = $rpos_a['area_id']; $rpos_value = $edited === $rpos_id && $typed !== '' ? $typed : $rpos_a['name']; ?>
            <li class="rpos-mesa-area-row<?php echo $edited === $rpos_id && $message !== '' ? ' has-error' : ''; ?>">
                <form class="rpos-mesa-area-edit" action="<?php echo rpos_e(rpos_url('config/save_mesa_area/' . $rpos_id)); ?>" method="post" accept-charset="utf-8" autocomplete="off"
                      hx-post="<?php echo rpos_e(rpos_url('config/save_mesa_area/' . $rpos_id)); ?>" hx-target="#rpos-mesa-manage" hx-swap="outerHTML" hx-sync="#rpos-mesa-manage:queue last">
                    <?php echo rpos_csrf_field(); ?>
                    <input type="hidden" name="from" value="manage">
                    <label class="sr-only" for="mesa-area-<?php echo $rpos_id; ?>"><?php echo rpos_t('rpos_mesa_area_name'); ?></label>
                    <?php echo Form::input('name', $rpos_value, ['id' => 'mesa-area-' . $rpos_id, 'maxlength' => (string) Mesa::NAME_MAX, 'required' => true]); ?>
                    <span class="rpos-mesa-area-count"><?php echo rpos_t('rpos_mesa_area_tables', (string) $rpos_a['tables']); ?></span>
                    <span class="rpos-mesa-area-buttons">
                        <button type="submit" class="tw-btn tw-btn-primary tw-btn-xs"><?php echo rpos_icon('save'); ?><?php echo rpos_t('rpos_mesa_rename'); ?></button>
                        <button type="button" class="tw-btn tw-btn-default tw-btn-xs"<?php echo $rpos_post('move_mesa_area', $rpos_id, '{"by": "-1"}'); ?><?php echo $rpos_i === 0 ? ' disabled' : ''; ?>><?php echo rpos_icon('arrow-up'); ?><?php echo rpos_t('rpos_mesa_earlier'); ?></button>
                        <button type="button" class="tw-btn tw-btn-default tw-btn-xs"<?php echo $rpos_post('move_mesa_area', $rpos_id, '{"by": "1"}'); ?><?php echo $rpos_i === $rpos_count - 1 ? ' disabled' : ''; ?>><?php echo rpos_icon('arrow-down'); ?><?php echo rpos_t('rpos_mesa_later'); ?></button>
                        <button type="button" class="tw-btn tw-btn-default tw-btn-xs"<?php echo $rpos_post('archive_mesa_area', $rpos_id); ?> hx-confirm="<?php echo rpos_e(\Radiance\Lang::line('rpos_mesa_area_archive_confirm', $rpos_a['name'])); ?>"><?php echo rpos_icon('archive'); ?><?php echo rpos_t('rpos_mesa_archive'); ?></button>
                    </span>
                </form>
            </li>
        <?php endforeach; ?>
    </ul>
    <form class="rpos-mesa-area-add" action="<?php echo rpos_e(rpos_url('config/save_mesa_area/0')); ?>" method="post" accept-charset="utf-8" autocomplete="off"
          hx-post="<?php echo rpos_e(rpos_url('config/save_mesa_area/0')); ?>" hx-target="#rpos-mesa-manage" hx-swap="outerHTML" hx-sync="#rpos-mesa-manage:queue last">
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="from" value="manage">
        <label class="sr-only" for="mesa-area-new"><?php echo rpos_t('rpos_mesa_area_name'); ?></label>
        <?php echo Form::input('name', $edited === 0 ? $typed : '', ['id' => 'mesa-area-new', 'maxlength' => (string) Mesa::NAME_MAX, 'placeholder' => \Radiance\Lang::line('rpos_mesa_area_new_placeholder'), 'required' => true]); ?>
        <button type="submit" class="tw-btn tw-btn-primary tw-btn-xs"><?php echo rpos_icon('folder-plus'); ?><?php echo rpos_t('rpos_mesa_area_add'); ?></button>
    </form>
    <?php if ($archived !== []) : ?>
        <details class="rpos-mesa-archived">
            <summary><?php echo rpos_t('rpos_mesa_areas_archived', (string) count($archived)); ?></summary>
            <ul role="list">
                <?php foreach ($archived as $rpos_a) : ?>
                    <li><span><?php echo rpos_e($rpos_a['name']); ?></span>
                        <button type="button" class="tw-btn tw-btn-default tw-btn-xs"<?php echo $rpos_post('restore_mesa_area', $rpos_a['area_id']); ?>><?php echo rpos_icon('archive-restore'); ?><?php echo rpos_t('rpos_table_restore'); ?></button>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
</div>
