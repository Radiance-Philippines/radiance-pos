<?php
/*
 * An office form's #error_message_box (jQuery validate's errorLabelContainer in RadOSPOS): one line per field that
 * needs fixing, its label pointing at the field. $errors: field => [language key, arguments]; '_' is the whole form.
 * @var array<string, array{0: string, 1: list<string>}> $errors
 */
$rpos_shown = [];
?>
<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : ' role="alert"' ?>>
    <?php foreach ($errors as $rpos_field => $rpos_error) : ?>
    <?php $rpos_message = Office_rules::message($rpos_error); if (isset($rpos_shown[$rpos_message])) { continue; } $rpos_shown[$rpos_message] = true; ?>
    <li><label class="has-error"<?= $rpos_field !== '_' ? ' for="' . rpos_e((string) $rpos_field) . '"' : '' ?>><?= rpos_e($rpos_message) ?></label></li>
    <?php endforeach; ?>
</ul>
