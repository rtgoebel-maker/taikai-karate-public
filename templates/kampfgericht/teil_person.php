<?php
/**
 * Formularfelder einer Person des Kampfgerichts (anlegen und bearbeiten).
 * @var array<string, mixed> $person leer = neu
 * @var list<array{id: int, bezeichnung: string}> $tatamis
 * @var array<string, string> $funktionen
 */
$p = $person;
$w = static fn(string $feld): string => e((string) ($p[$feld] ?? ''));
?>
<div class="zeile">
    <label><?= te('Vorname') ?> <input name="vorname" required maxlength="100" value="<?= $w('vorname') ?>"></label>
    <label><?= te('Nachname') ?> <input name="nachname" required maxlength="100" value="<?= $w('nachname') ?>"></label>
</div>
<div class="zeile">
    <label><?= te('Verein') ?> <span class="hilfe"><?= te('optional') ?></span> <input name="verein" maxlength="200" value="<?= $w('verein') ?>"></label>
    <label><?= te('Lizenz / Qualifikation') ?> <span class="hilfe"><?= te('optional') ?></span> <input name="lizenz" maxlength="100" value="<?= $w('lizenz') ?>" placeholder="<?= te('z. B. Kumite-Kampfrichter A') ?>"></label>
</div>
<label><?= te('Einsatz') ?>
    <?= $this->teil('kampfgericht/teil_einsatz', ['tatamis' => $tatamis, 'tatamiId' => isset($p['tatami_id']) ? (int) $p['tatami_id'] : null, 'funktion' => (string) ($p['funktion'] ?? 'kampfrichter'), 'funktionen' => $funktionen, 'auto' => false]) ?>
</label>
<details<?= ($p['email'] ?? null) || ($p['telefon'] ?? null) || ($p['anschrift'] ?? null) || ($p['bemerkung'] ?? null) ? ' open' : '' ?>>
    <summary><?= te('Kontakt und Anschrift (optional)') ?></summary>
    <div class="formular">
        <div class="zeile">
            <label><?= te('E-Mail') ?> <input type="email" name="email" maxlength="190" value="<?= $w('email') ?>" autocomplete="off"></label>
            <label><?= te('Telefon') ?> <input type="tel" name="telefon" maxlength="50" value="<?= $w('telefon') ?>" autocomplete="off"></label>
        </div>
        <label><?= te('Anschrift (für die Quittung)') ?> <input name="anschrift" maxlength="300" value="<?= $w('anschrift') ?>" autocomplete="off"></label>
        <label><?= te('Bemerkung') ?> <input name="bemerkung" maxlength="500" value="<?= $w('bemerkung') ?>"></label>
        <p class="hilfe"><?= te('Nur angeben, was für Einteilung und Abrechnung nötig ist. Die Angaben werden mit der Löschfrist des Turniers pseudonymisiert.') ?></p>
    </div>
</details>
