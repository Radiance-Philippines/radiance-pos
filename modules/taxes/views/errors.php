<?php
/*
 * A tab's error list (jQuery validate's errorLabelContainer in OSPOS), sent back by a save to replace the empty one
 * @var string $id
 * @var list<array{row: int, field: string, key: string, args: list<string>}> $errors
 */
$rpos_messages = array_values(array_unique(array_map(static fn (array $e): string => Tax_rules::message($e), $errors)));
?>
<ul id="<?= rpos_e($id) ?>" class="error_message_box"<?= $oob ? ' hx-swap-oob="true"' : '' ?><?= $rpos_messages === [] ? ' hidden' : ' role="alert"' ?>>
    <?php foreach ($rpos_messages as $rpos_message) : ?>
    <li><label class="has-error"><?= rpos_e($rpos_message) ?></label></li>
    <?php endforeach; ?>
</ul>
