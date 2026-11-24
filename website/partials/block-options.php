<?php
/**
 * The block options as form controls, shared by the Blocks workbench and the playground.
 * `set` tells block_state() that the form was sent, so an unchecked box means off.
 *
 * @var array<string, bool|string> $state
 */
?>
<input type="hidden" name="set" value="1">
<div class="bar">
<?php foreach (BLOCK_FLAGS as $flag => $label): ?>
  <label class="check"><input type="checkbox" name="<?= e($flag) ?>" value="1"<?= $state[$flag] === true ? ' checked' : '' ?>> <?= e($label) ?></label>
<?php endforeach ?>
</div>
<div class="bar">
<?php foreach (BLOCK_TEXTS as $text => $label): ?>
  <label><?= e($label) ?> <input type="text" name="<?= e($text) ?>" value="<?= e((string) $state[$text]) ?>" maxlength="120" spellcheck="false" autocomplete="off"></label>
<?php endforeach ?>
</div>
