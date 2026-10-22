<?php
/*
 * A dropdown's values (views/attributes/form.php #definition_list_group): each with its trash. On a new definition
 * each value also goes with the form (definition_values[]) until Submit; on a saved one the + and the trash save at
 * once (attributes/save_attribute_value, delete_attribute_value) and the answer is this list again.
 * @var int $definition_id
 * @var array<int|string, string> $values
 * @var array{key: string, args: list<string>}|null $error a value that was refused
 * @var bool $is_new
 */
?>
<ul id="definition_list_group" class="tw-listgroup" data-rpos-attribute-values<?= $error !== null ? ' data-error="' . rpos_e(Attribute_rules::message($error)) . '"' : '' ?>>
    <?php foreach ($values as $rpos_value) : ?>
    <li class="tw-listgroup-item"><?= rpos_e($rpos_value) ?><?php if ($is_new) : ?><input type="hidden" name="definition_values[]" value="<?= rpos_e($rpos_value) ?>"><?php endif; ?><a href="#" role="button" data-rpos-attribute-remove data-value="<?= rpos_e($rpos_value) ?>" aria-label="<?= rpos_t('common_delete') ?>"><span class="glyphicon glyphicon-trash tw-float-right"></span></a></li>
    <?php endforeach; ?>
</ul>
