<?php
/*
 * A form's #error_message_box (jQuery validate's errorLabelContainer in RadOSPOS): one line per field that needs
 * fixing, its label pointing at the field. $errors: field => [language key, arguments]; '_' is the whole form.
 */
$rpos_shown = [];
?>
<ul id="error_message_box" class="error_message_box"<?= $errors === [] ? ' hidden' : '' ?>>
    <?php foreach ($errors as $field => $error) : ?>
    <?php $rpos_message = People_rules::message($error); if (isset($rpos_shown[$rpos_message])) { continue; } $rpos_shown[$rpos_message] = true; ?>
    <li><label class="has-error"<?= $field !== '_' ? ' for="' . rpos_e((string) $field) . '"' : '' ?>><?= rpos_e($rpos_message) ?></label></li>
    <?php endforeach; ?>
</ul>
