<?php
/*
 * The employee form's Google sign-in (core/GoogleLinks; radiance-pos-apps docs/GOOGLE-SIGNIN.md §3.4): a Google chip with
 * the account masked (ma•••@gmail.com: the full email is the person's alone, §7), how and when it was linked, its last
 * use, and Unlink (employees/google_unlink/<id>, asked first: their Google sign-ins end; for a lost phone, the device
 * too). Without a link, that each person links their own in Profile. Inside the employee form: its button sends none of
 * the form's fields (hx-params="none").
 * @var int $person_id
 * @var array{email: string, via: string, linked_at: string, last_used_at: ?string}|null $link
 */
$rpos_when = static function (?string $at): string {
    $d = is_string($at) ? DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $at) : false;

    return $d === false ? '' : $d->format(\Radiance\AppConfig::get('dateformat', 'm/d/Y'));
};
?>
<div class="tw-form-group rpos-employee-google" id="rpos-employee-google" data-rpos-employee-google>
    <span class="tw-form-label tw-col-3"><?= rpos_t('rpos_google_employee_title') ?></span>
    <div class="tw-col-8">
        <?php if ($link === null) : ?>
        <p class="tw-m-0 tw-text-sm tw-text-slate-600" data-rpos-employee-google-none><?= rpos_t('rpos_google_employee_none') ?></p>
        <?php else : ?>
        <p class="tw-m-0" data-rpos-employee-google-linked>
            <span class="tw-badge tw-badge-info" data-rpos-google-chip>Google</span>
            <?= rpos_t('rpos_google_employee_linked', \Radiance\Google::mask($link['email']), \Radiance\Lang::line('rpos_google_via_' . $link['via'])) ?>
            <small class="tw-block tw-text-slate-600"><?= rpos_t('rpos_google_linked_on', $rpos_when($link['linked_at'])) ?> · <?= $link['last_used_at'] !== null ? rpos_t('rpos_google_used_on', $rpos_when($link['last_used_at'])) : rpos_t('rpos_google_never_used') ?></small>
        </p>
        <button type="button" class="tw-btn tw-btn-default tw-btn-sm tw-mt-2" hx-post="<?= rpos_e(rpos_url('employees/google_unlink/' . (int) $person_id)) ?>" hx-params="none"
                hx-target="#rpos-employee-google" hx-swap="outerHTML" hx-confirm="<?= rpos_t('rpos_google_employee_unlink_confirm') ?>" data-rpos-employee-google-unlink><?= rpos_t('rpos_google_unlink') ?></button>
        <?php endif; ?>
    </div>
</div>
