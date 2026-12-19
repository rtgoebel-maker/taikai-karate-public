<?php
/**
 * Ein Abschnitt der Ausschreibung im Formular: zeigen ja/nein, Text (automatisch oder eigener).
 * @var string $k
 * @var string $titel
 * @var bool $an
 * @var string $wert
 * @var string $stand HTML (bereits maskiert)
 */
use Wettkampf\Ausschreibung\AusschreibungService as A;

$zeilen = max(2, min(12, substr_count($wert, "\n") + 2));
?>
<div class="aus-feld">
    <label class="check"><input type="checkbox" name="an[]" value="<?= e($k) ?>"<?= chk($an) ?>> <strong><?= te($titel) ?></strong></label> <?= $stand ?>
    <textarea name="text[<?= e($k) ?>]" rows="<?= $zeilen ?>" maxlength="<?= A::MAX_TEXT ?>" aria-label="<?= te($titel) ?>"><?= e($wert) ?></textarea>
</div>
