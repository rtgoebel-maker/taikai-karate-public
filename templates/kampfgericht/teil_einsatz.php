<?php
/**
 * Auswahl „Einsatz“ (Tatami und Funktion bzw. nicht eingeteilt) für Formulare des Kampfgerichts.
 * @var list<array{id: int, bezeichnung: string}> $tatamis
 * @var int|null $tatamiId aktuelle Tatami
 * @var string $funktion aktuelle Funktion
 * @var bool $auto Auswahl schickt das Formular sofort ab
 * @var array<string, string> $funktionen wählbare Funktionen (KampfgerichtService::einstellungen()['funktionen'])
 */
use Wettkampf\Kampfgericht\KampfgerichtService;

// aktuelle Funktion bleibt wählbar, auch wenn sie nicht mehr angeboten wird (z. B. Obmann nach Umstellen auf „im Wechsel“)
$funktionen = array_intersect_key(KampfgerichtService::FUNKTIONEN, $funktionen + [$funktion => true]);
$wert = $tatamiId === null ? 'frei:' . $funktion : $tatamiId . ':' . $funktion;
?>
<select name="einsatz"<?= !empty($auto) ? ' data-auto-absenden aria-label="' . te('Einsatz') . '"' : '' ?>>
    <optgroup label="<?= te('Nicht eingeteilt') ?>">
        <?php foreach ($funktionen as $f => $text): ?>
            <option value="<?= e('frei:' . $f) ?>"<?= sel($wert, 'frei:' . $f) ?>><?= te('Nicht eingeteilt') ?> · <?= e(t($text)) ?></option>
        <?php endforeach; ?>
    </optgroup>
    <?php foreach ($tatamis as $t): ?>
        <optgroup label="<?= e($t['bezeichnung']) ?>">
            <?php foreach ($funktionen as $f => $text): ?>
                <option value="<?= e($t['id'] . ':' . $f) ?>"<?= sel($wert, $t['id'] . ':' . $f) ?>><?= e($t['bezeichnung']) ?> · <?= e(t($text)) ?></option>
            <?php endforeach; ?>
        </optgroup>
    <?php endforeach; ?>
</select>
