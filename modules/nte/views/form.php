<?php
/*
 * The NTE form (#132, Nte::person): this person's records from the Investigation checks, each a box to tick, then the
 * notice's parts. Print / PDF opens the notice to print; Word downloads it to edit. $person, $in, $errors, $lines
 */
$rpos_err = static fn (string $field): string => isset($errors[$field]) ? '<p class="rpos-nte-error" role="alert">' . rpos_t($errors[$field]) . '</p>' : '';
$rpos_action = rpos_url('nte/make/' . (int) $person['person_id']);
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-nte.css')); ?>">
<div class="rpos-nte" data-rpos-nte>
    <header class="rpos-nte-head">
        <h1 class="rpos-nte-title"><?php echo rpos_t('rpos_nte_title'); ?></h1>
        <p class="rpos-nte-for"><?php echo rpos_t('rpos_nte_for'); ?> <strong><?php echo rpos_e($person['name']); ?></strong></p>
        <p class="rpos-nte-lead"><?php echo rpos_t('rpos_nte_lead'); ?></p>
    </header>

    <form class="rpos-nte-range" method="get" action="<?php echo rpos_e(rpos_url('nte/person/' . (int) $person['person_id'])); ?>">
        <label><span><?php echo rpos_t('rpos_investigation_range'); ?></span>
            <select name="range" class="tw-input tw-input-sm" onchange="this.form.submit()">
                <?php foreach (Nte::RANGES as $rpos_r) : if ($rpos_r === 'custom') { continue; } ?>
                <option value="<?php echo $rpos_r; ?>"<?php echo $rpos_r === $in['range'] ? ' selected' : ''; ?>><?php echo rpos_t('rpos_investigation_range_' . $rpos_r); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </form>

    <form class="rpos-nte-form" method="post" action="<?php echo rpos_e($rpos_action); ?>" data-rpos-nte-form>
        <?php echo rpos_csrf_field(); ?>
        <input type="hidden" name="range" value="<?php echo rpos_e($in['range']); ?>">
        <input type="hidden" name="from" value="<?php echo rpos_e($in['from']); ?>">
        <input type="hidden" name="to" value="<?php echo rpos_e($in['to']); ?>">

        <section class="rpos-nte-card">
            <h2><?php echo rpos_t('rpos_nte_findings'); ?></h2>
            <p class="rpos-nte-help"><?php echo rpos_t('rpos_nte_findings_help'); ?></p>
            <?php echo $rpos_err('facts'); ?>
            <?php if ($lines === []) : ?>
                <p class="rpos-nte-none"><?php echo rpos_t('rpos_nte_no_findings'); ?></p>
            <?php else : ?>
                <label class="rpos-nte-all"><input type="checkbox" data-rpos-nte-all> <span><?php echo rpos_t('rpos_nte_select_all'); ?></span></label>
            <?php endif; ?>
            <?php foreach ($lines as $rpos_check => $rpos_facts) :
                // the check's name; a check whose facts here are another side of it has its own (#198: supplier papers)
                $rpos_group = \Radiance\Lang::line('rpos_nte_group_' . $rpos_check);
                $rpos_group = $rpos_group !== 'rpos_nte_group_' . $rpos_check ? $rpos_group : \Radiance\Lang::line('rpos_investigation_' . $rpos_check); ?>
            <fieldset class="rpos-nte-group" data-rpos-nte-group>
                <legend><label><input type="checkbox" data-rpos-nte-group-all aria-label="<?php echo rpos_t('rpos_nte_select_group', $rpos_group); ?>"> <?php echo rpos_e($rpos_group); ?> <span>(<?php echo count($rpos_facts); ?>)</span></label></legend>
                <?php foreach ($rpos_facts as $rpos_f) : ?>
                <label class="rpos-nte-fact"><input type="checkbox" name="facts[]" value="<?php echo rpos_e($rpos_f['key']); ?>"<?php echo in_array($rpos_f['key'], $in['facts'], true) ? ' checked' : ''; ?>> <span><?php echo rpos_e($rpos_f['text']); ?></span></label>
                <?php endforeach; ?>
            </fieldset>
            <?php endforeach; ?>
            <label class="rpos-nte-field"><span><?php echo rpos_t('rpos_nte_extra'); ?></span><textarea name="extra" rows="3" class="tw-input"><?php echo rpos_e($in['extra']); ?></textarea></label>
        </section>

        <section class="rpos-nte-card rpos-nte-grid">
            <label class="rpos-nte-field"><span><?php echo rpos_t('rpos_nte_language'); ?></span>
                <select name="lang" class="tw-input">
                    <?php foreach (Nte_document::LANGS as $rpos_l) : ?><option value="<?php echo $rpos_l; ?>"<?php echo $rpos_l === $in['lang'] ? ' selected' : ''; ?>><?php echo rpos_t('rpos_nte_lang_' . $rpos_l); ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="rpos-nte-field"><span><?php echo rpos_t('rpos_nte_date'); ?></span><input type="date" name="notice_date" class="tw-input" value="<?php echo rpos_e($in['notice_date']); ?>"></label>
            <label class="rpos-nte-field"><span><?php echo rpos_t('rpos_nte_to_name'); ?></span><input type="text" name="to_name" maxlength="100" class="tw-input" value="<?php echo rpos_e($in['to_name'] ?? $person['name']); ?>"><small><?php echo rpos_t('rpos_nte_to_name_help'); ?></small></label>
            <label class="rpos-nte-field"><span><?php echo rpos_t('rpos_nte_position'); ?></span><input type="text" name="position" maxlength="100" class="tw-input" value="<?php echo rpos_e($in['position']); ?>"></label>
            <label class="rpos-nte-field is-wide"><span><?php echo rpos_t('rpos_nte_subject'); ?></span><input type="text" name="subject" maxlength="200" class="tw-input" value="<?php echo rpos_e($in['subject']); ?>"></label>
            <div class="rpos-nte-field is-wide">
                <label for="rpos-nte-ground"><span><?php echo rpos_t('rpos_nte_ground'); ?></span></label>
                <p class="rpos-nte-help"><?php echo rpos_t('rpos_nte_ground_help'); ?></p>
                <p class="rpos-nte-chips">
                    <?php foreach (['rules', 'a', 'b', 'c'] as $rpos_g) : ?><button type="button" class="rpos-nte-chip" data-rpos-nte-ground="<?php echo rpos_t('rpos_nte_ground_' . $rpos_g); ?>"><?php echo rpos_icon('plus'); ?><?php echo rpos_t('rpos_nte_ground_' . $rpos_g); ?></button><?php endforeach; ?>
                </p>
                <textarea id="rpos-nte-ground" name="ground" rows="3" maxlength="1000" class="tw-input"><?php echo rpos_e($in['ground']); ?></textarea>
                <?php echo $rpos_err('ground'); ?>
            </div>
            <label class="rpos-nte-field"><span><?php echo rpos_t('rpos_nte_days'); ?></span><input type="number" name="days" min="5" max="30" class="tw-input" value="<?php echo (int) $in['days']; ?>"><small><?php echo rpos_t('rpos_nte_days_help'); ?></small><?php echo $rpos_err('days'); ?></label>
            <fieldset class="rpos-nte-field is-wide">
                <legend><?php echo rpos_t('rpos_nte_hearing'); ?></legend>
                <div class="rpos-nte-row">
                    <label><span><?php echo rpos_t('rpos_nte_hearing_at'); ?></span><input type="datetime-local" name="hearing_at" class="tw-input" value="<?php echo rpos_e($in['hearing_at']); ?>"></label>
                    <label><span><?php echo rpos_t('rpos_nte_hearing_place'); ?></span><input type="text" name="hearing_place" maxlength="200" class="tw-input" value="<?php echo rpos_e($in['hearing_place']); ?>"></label>
                </div>
                <?php echo $rpos_err('hearing'); ?>
            </fieldset>
            <fieldset class="rpos-nte-field is-wide rpos-nte-suspend">
                <legend><label><input type="checkbox" name="suspend" value="1"<?php echo $in['suspend'] ? ' checked' : ''; ?> data-rpos-nte-suspend> <?php echo rpos_t('rpos_nte_suspend'); ?></label></legend>
                <p class="rpos-nte-help"><?php echo rpos_t('rpos_nte_suspend_help'); ?></p>
                <div class="rpos-nte-row" data-rpos-nte-suspend-fields<?php echo $in['suspend'] ? '' : ' hidden'; ?>>
                    <label><span><?php echo rpos_t('rpos_nte_suspend_start'); ?></span><input type="date" name="suspend_start" class="tw-input" value="<?php echo rpos_e($in['suspend_start']); ?>"></label>
                    <label><span><?php echo rpos_t('rpos_nte_suspend_days'); ?></span><input type="number" name="suspend_days" min="1" max="30" class="tw-input" value="<?php echo (int) $in['suspend_days']; ?>"></label>
                </div>
                <?php echo $rpos_err('suspend'); ?>
            </fieldset>
            <label class="rpos-nte-field"><span><?php echo rpos_t('rpos_nte_signer'); ?></span><input type="text" name="signer" maxlength="100" class="tw-input" value="<?php echo rpos_e($in['signer']); ?>"><?php echo $rpos_err('signer'); ?></label>
            <label class="rpos-nte-field"><span><?php echo rpos_t('rpos_nte_signer_position'); ?></span><input type="text" name="signer_position" maxlength="100" class="tw-input" value="<?php echo rpos_e($in['signer_position']); ?>"></label>
        </section>

        <p class="rpos-nte-actions">
            <button type="submit" name="as" value="print" class="tw-btn tw-btn-primary" data-rpos-nte-print><?php echo rpos_icon('print'); ?><?php echo rpos_t('rpos_nte_print'); ?></button>
            <button type="submit" name="as" value="word" class="tw-btn tw-btn-default" data-rpos-nte-word><?php echo rpos_icon('file-text'); ?><?php echo rpos_t('rpos_nte_word'); ?></button>
        </p>
    </form>
</div>
<script>
// a ground's example fills the box (added to what is there); the suspension's days show when it is ticked; a group's box
// and Select all tick or clear their findings at once (owner, 2026-10-28: "add a select all"), showing "some" (a dash)
// when only part of them is ticked
(function () {
    var form = document.querySelector('[data-rpos-nte-form]');
    if (!form) { return; }
    var all = form.querySelector('[data-rpos-nte-all]');
    var groups = Array.prototype.slice.call(form.querySelectorAll('[data-rpos-nte-group]'));
    var facts = function (root) { return Array.prototype.slice.call(root.querySelectorAll('input[name="facts[]"]')); };
    var show = function (box, list) {
        var on = list.filter(function (f) { return f.checked; }).length;
        box.checked = list.length > 0 && on === list.length;
        box.indeterminate = on > 0 && on < list.length;
    };
    var sync = function () {
        groups.forEach(function (g) { show(g.querySelector('[data-rpos-nte-group-all]'), facts(g)); });
        if (all) { show(all, facts(form)); }
    };
    form.addEventListener('change', function (e) {
        var t = e.target;
        if (t === all || (t.hasAttribute && t.hasAttribute('data-rpos-nte-group-all'))) {
            facts(t === all ? form : t.closest('[data-rpos-nte-group]')).forEach(function (f) { f.checked = t.checked; });
        }
        if (t === all || t.name === 'facts[]' || t.hasAttribute('data-rpos-nte-group-all')) { sync(); }
    });
    sync();
    var ground = form.querySelector('textarea[name="ground"]');
    form.addEventListener('click', function (e) {
        var chip = e.target.closest && e.target.closest('[data-rpos-nte-ground]');
        if (!chip || !ground) { return; }
        var text = chip.getAttribute('data-rpos-nte-ground');
        ground.value = ground.value.trim() === '' ? text : ground.value.trim() + '; ' + text;
        ground.focus();
    });
    var box = form.querySelector('[data-rpos-nte-suspend]');
    var fields = form.querySelector('[data-rpos-nte-suspend-fields]');
    if (box && fields) { box.addEventListener('change', function () { fields.hidden = !box.checked; }); }
}());
</script>
