<?php
/*
 * The free training (#104, modules/training): what Radiance offers, then the open request and where it is (waiting for
 * Radiance, or scheduled with the day Radiance comes), or the form: when (up to three dates, morning / afternoon / any
 * time), where (the branch, the address), who and what (how many, which lessons), who to call, notes. Every field says
 * what it is for (#89). The earlier requests under it. Settings' own rows and floating labels (rpos-config.css,
 * rpos-float.js); rpos-training.css for the rest.
 * $open (core/Training, or null), $earlier, $branches (location_id => name), $post / $errors (the form sent back),
 * $done (sent | cancelled | null), $defaults (address, contact_name, contact_phone), $min / $max (the dates allowed)
 */
use RposConfig\Form;

require_once dirname(__DIR__, 2) . '/config/lib/Form.php';

$rpos_has = $post !== [];
$rpos_value = static fn (string $k): string => $rpos_has ? (is_string($post[$k] ?? null) ? $post[$k] : '') : (string) ($defaults[$k] ?? '');
$rpos_error = static fn (string $k): string => isset($errors[$k]) ? '<p class="rpos-training-error" id="' . rpos_e($k) . '_error" role="alert">' . rpos_t($errors[$k]) . '</p>' : '';
$rpos_status = static fn (string $s): string => '<span class="rpos-training-badge is-' . rpos_e($s) . '">' . rpos_t('rpos_training_status_' . $s) . '</span>';
$rpos_times = ['any' => \Radiance\Lang::line('rpos_training_time_any'), 'morning' => \Radiance\Lang::line('rpos_training_time_morning'), 'afternoon' => \Radiance\Lang::line('rpos_training_time_afternoon')];
$rpos_when = static fn (array $d): string => Training::when((string) $d['date']) . ' · ' . ($rpos_times[$d['time']] ?? '');
$rpos_requested = static function (array $r): string {
    $at = DateTimeImmutable::createFromFormat(DATE_ATOM, (string) ($r['requested_at'] ?? ''));

    return rpos_t('rpos_training_requested_on', $at !== false ? Training::when($at->format('Y-m-d')) : '', (string) ($r['requested_by']['name'] ?? ''));
};
$rpos_details = static function (array $r) use ($rpos_when): string {
    $tracks = implode(', ', array_map(static fn (string $t): string => \Radiance\Lang::line('rpos_training_track_' . $t), (array) $r['tracks']));
    $html = '<dl class="rpos-training-details">';
    $html .= '<dt>' . rpos_t('rpos_training_dates') . '</dt><dd><ul>' . implode('', array_map(static fn (array $d): string => '<li>' . rpos_e($rpos_when($d)) . '</li>', (array) $r['dates'])) . '</ul></dd>';
    $html .= '<dt>' . rpos_t('rpos_training_branch') . '</dt><dd>' . rpos_e((string) $r['branch']) . '<br><span class="rpos-training-muted">' . nl2br(rpos_e((string) $r['address'])) . '</span></dd>';
    $html .= '<dt>' . rpos_t('rpos_training_who') . '</dt><dd>' . rpos_t('rpos_training_participants_n', (string) $r['participants']) . ' · ' . rpos_e($tracks) . '</dd>';
    $html .= '<dt>' . rpos_t('rpos_training_contact') . '</dt><dd>' . rpos_e((string) $r['contact_name']) . ' · <a href="tel:' . rpos_e(preg_replace('/[^0-9+]/', '', (string) $r['contact_phone']) ?? '') . '">' . rpos_e((string) $r['contact_phone']) . '</a></dd>';
    if ((string) ($r['notes'] ?? '') !== '') {
        $html .= '<dt>' . rpos_t('rpos_training_notes') . '</dt><dd>' . nl2br(rpos_e((string) $r['notes'])) . '</dd>';
    }

    return $html . '</dl>';
};
?>
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-config.css')); ?>">
<link rel="stylesheet" href="<?php echo rpos_e(rpos_asset('css/rpos-training.css')); ?>">
<script src="<?php echo rpos_asset('js/rpos-float.js'); ?>" defer></script>
<script src="<?php echo rpos_asset('js/rpos-training.js'); ?>" defer></script>
<div class="rpos-training rpos-config">
    <header class="rpos-training-head">
        <?php echo rpos_module_icon('training', ''); ?>
        <div>
            <p class="rpos-training-kicker"><?php echo rpos_t('rpos_training_kicker'); ?></p>
            <h1 class="rpos-training-title"><?php echo rpos_t('rpos_training_title'); ?></h1>
            <p class="rpos-training-lead"><?php echo rpos_t('rpos_training_lead'); ?></p>
        </div>
    </header>

    <?php if ($done === 'sent') : ?>
        <p class="rpos-note rpos-note-ok" role="status" data-rpos-training-sent><?php echo rpos_t('rpos_training_sent'); ?></p>
    <?php elseif ($done === 'cancelled') : ?>
        <p class="rpos-note" role="status"><?php echo rpos_t('rpos_training_cancelled'); ?></p>
    <?php endif; ?>
    <?php if (isset($errors['_'])) : ?>
        <p class="rpos-note rpos-note-danger" role="alert"><?php echo rpos_t($errors['_']); ?></p>
    <?php endif; ?>

    <?php if ($open !== null) : ?>
    <section class="rpos-training-card rpos-training-open is-<?php echo rpos_e($open['status']); ?>" aria-labelledby="rpos-training-yours" data-rpos-training-open="<?php echo rpos_e($open['id']); ?>">
        <div class="rpos-training-card-head">
            <h2 id="rpos-training-yours"><?php echo rpos_t('rpos_training_yours'); ?></h2>
            <?php echo $rpos_status($open['status']); ?>
        </div>
        <p class="rpos-training-state">
            <?php if ($open['status'] === 'scheduled') : ?>
                <?php echo rpos_t('rpos_training_status_scheduled_text', Training::when(substr((string) $open['at'], 0, 10), substr((string) $open['at'], 11, 5))); ?>
            <?php else : ?>
                <?php echo rpos_t('rpos_training_status_new_text', (string) $open['contact_name']); ?>
            <?php endif; ?>
        </p>
        <?php if ($open['note'] !== '') : ?>
            <p class="rpos-training-from"><?php echo rpos_t('rpos_training_note_from', $open['note']); ?></p>
        <?php endif; ?>
        <?php echo $rpos_details($open); ?>
        <p class="rpos-training-muted"><?php echo $rpos_requested($open); ?></p>
        <?php if ($open['status'] === 'new') : ?>
        <form method="post" action="<?php echo rpos_e(rpos_url('training/cancel/' . $open['id'])); ?>" class="rpos-training-actions" data-rpos-training-confirm="<?php echo rpos_t('rpos_training_cancel_confirm'); ?>">
            <?php echo rpos_csrf_field(); ?>
            <button type="submit" class="tw-btn tw-btn-default"><?php echo rpos_icon('remove'); ?><?php echo rpos_t('rpos_training_cancel'); ?></button>
        </form>
        <?php endif; ?>
    </section>
    <?php else : ?>
    <form method="post" action="<?php echo rpos_e(rpos_url('training/request')); ?>" id="training_form" class="rpos-training-card" accept-charset="utf-8" novalidate>
        <?php echo rpos_csrf_field(); ?>
        <?php
        $rpos_dates = is_array($post['dates'] ?? null) ? array_values($post['dates']) : [];
        $rows = '';
        for ($i = 0; $i < \Radiance\Training::MAX_DATES; $i++) {
            $d = is_array($rpos_dates[$i] ?? null) ? $rpos_dates[$i] : [];
            $id = 'dates_' . $i;
            // a date and its time of day side by side (their own layout, not a floating-label row)
            $rows .= '<div class="rpos-training-slot' . (isset($errors[$id]) ? ' has-error' : '') . '">'
                . '<label class="rpos-training-slot-label' . ($i === 0 ? ' required' : '') . '" for="' . $id . '_date">' . rpos_t('rpos_training_date_n', (string) ($i + 1)) . '</label>'
                . '<div class="rpos-training-slot-fields">'
                . Form::input('dates[' . $i . '][date]', is_string($d['date'] ?? null) ? $d['date'] : '', ['type' => 'date', 'id' => $id . '_date', 'min' => $min, 'max' => $max, 'class' => 'tw-input', 'aria-describedby' => 'dates_help' . (isset($errors[$id]) ? ' ' . $id . '_error' : '')])
                . Form::select('dates[' . $i . '][time]', $rpos_times, is_string($d['time'] ?? null) ? $d['time'] : 'any', ['id' => $id . '_time', 'class' => 'tw-input', 'aria-label' => \Radiance\Lang::line('rpos_training_time')])
                . '</div>' . $rpos_error($id) . '</div>';
        }
        $rows .= '<p class="rpos-help" id="dates_help">' . rpos_t('rpos_training_help_dates') . '</p>';
        echo Form::section('training_when', 'rpos_training_when', 'rpos_training_when_intro', $rows);

        $branch = $rpos_has ? (string) ($post['location_id'] ?? '') : (string) array_key_first($branches);
        echo Form::section('training_where', 'rpos_training_where', 'rpos_training_where_intro',
            Form::select_row('rpos_training_branch', 'location_id', $branches, $branch, 'tw-col-4', [], 'rpos_training_help_branch', $rpos_error('location_id'))
            . Form::textarea_row('rpos_training_address', 'address', $rpos_value('address'), 'tw-col-6', true, ['rows' => '2', 'maxlength' => '300', 'autocomplete' => 'street-address'], 'rpos_training_help_address', $rpos_error('address')));

        $tracks = $rpos_has ? (is_array($post['tracks'] ?? null) ? $post['tracks'] : []) : \Radiance\Training::TRACKS;
        $boxes = '';
        foreach (\Radiance\Training::TRACKS as $t) {
            $boxes .= '<label class="rpos-training-track" for="track_' . $t . '"><input type="checkbox" name="tracks[]" value="' . $t . '" id="track_' . $t . '"' . (in_array($t, $tracks, true) ? ' checked' : '') . ' aria-describedby="track_' . $t . '_help">'
                . '<span><strong>' . rpos_t('rpos_training_track_' . $t) . '</strong><span id="track_' . $t . '_help">' . rpos_t('rpos_training_track_' . $t . '_help') . '</span></span></label>';
        }
        echo Form::section('training_who', 'rpos_training_who', 'rpos_training_who_intro',
            Form::text_row('rpos_training_participants', 'participants', $rpos_value('participants'), 'tw-col-2', true, ['type' => 'number', 'min' => '1', 'max' => (string) \Radiance\Training::MAX_PARTICIPANTS, 'step' => '1', 'inputmode' => 'numeric'], null, null, 'rpos_training_help_participants', $rpos_error('participants'))
            . '<div class="rpos-training-tracks" role="group" aria-labelledby="tracks_label"><span class="rpos-training-slot-label required" id="tracks_label">' . rpos_t('rpos_training_tracks') . '</span><div class="rpos-training-track-list">' . $boxes . '</div>' . $rpos_error('tracks') . '</div>');

        echo Form::section('training_contact', 'rpos_training_contact', 'rpos_training_contact_intro',
            Form::text_row('rpos_training_contact_name', 'contact_name', $rpos_value('contact_name'), 'tw-col-4', true, ['maxlength' => '80', 'autocomplete' => 'name'], null, null, 'rpos_training_help_contact_name', $rpos_error('contact_name'))
            . Form::text_row('rpos_training_contact_phone', 'contact_phone', $rpos_value('contact_phone'), 'tw-col-4', true, ['type' => 'tel', 'maxlength' => '60', 'autocomplete' => 'tel', 'inputmode' => 'tel'], null, null, 'rpos_training_help_contact_phone', $rpos_error('contact_phone'))
            . Form::textarea_row('rpos_training_notes', 'notes', $rpos_value('notes'), 'tw-col-6', false, ['rows' => '3', 'maxlength' => '1000'], 'rpos_training_help_notes', $rpos_error('notes')));
        ?>
        <div class="rpos-training-actions">
            <button type="submit" class="tw-btn tw-btn-primary"><?php echo rpos_icon('send'); ?><?php echo rpos_t('rpos_training_send'); ?></button>
        </div>
    </form>
    <?php endif; ?>

    <?php if ($earlier !== []) : ?>
    <section class="rpos-training-earlier" aria-labelledby="rpos-training-earlier">
        <h2 id="rpos-training-earlier"><?php echo rpos_t('rpos_training_earlier'); ?></h2>
        <ul>
            <?php foreach ($earlier as $rpos_r) : ?>
            <li>
                <?php echo $rpos_status($rpos_r['status']); ?>
                <span><?php echo $rpos_requested($rpos_r); ?><?php if ($rpos_r['status'] === 'done' && $rpos_r['at'] !== null) : ?> · <?php echo rpos_e(Training::when(substr((string) $rpos_r['at'], 0, 10))); ?><?php endif; ?></span>
            </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
</div>
