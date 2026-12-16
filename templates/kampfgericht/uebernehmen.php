<?php
/**
 * Kampfrichter aus einem früheren (noch nicht pseudonymisierten) Turnier übernehmen.
 * @var array<string, mixed> $turnier
 * @var list<array{id: int, name: string, datum: string, anzahl: int}> $quellen
 * @var array{id: int, name: string, datum: string, anzahl: int}|null $quelle
 * @var list<array<string, mixed>> $personen
 */
use Wettkampf\Kampfgericht\KampfgerichtService;

$this->layout('layout', ['titel' => t('Kampfrichter übernehmen'), 'turnier' => $turnier, 'aktiv' => 'kampfgericht']);
$tid = (int) $turnier['id'];
?>
<p class="obertitel"><a href="<?= e(url("turnier/$tid/kampfgericht")) ?>"><?= te('Kampfgericht') ?></a></p>
<h1><?= te('Kampfrichter übernehmen') ?></h1>
<p class="leise"><?= te('Übernommen werden Name, Verein, Lizenz, Funktion und Kontaktangaben – ohne Tatami, Beträge und Auszahlung. Wer schon eingetragen ist (gleicher Name), wird übersprungen.') ?></p>
<?php if (!$quellen): ?>
    <p><?= te('Es gibt kein früheres Turnier mit Kampfrichtern, auf das dieses Konto Zugriff hat.') ?></p>
<?php else: ?>
    <form method="get" action="<?= e(url("turnier/$tid/kampfgericht/uebernehmen")) ?>" class="karte formular">
        <label><?= te('Turnier') ?>
            <select name="quelle" data-auto-absenden>
                <option value=""><?= te('– bitte wählen –') ?></option>
                <?php foreach ($quellen as $q): ?>
                    <option value="<?= $q['id'] ?>"<?= sel($quelle['id'] ?? null, $q['id']) ?>><?= e($q['name']) ?> · <?= e(datum_de($q['datum'])) ?> (<?= $q['anzahl'] ?>)</option>
                <?php endforeach; ?>
            </select>
        </label>
        <div><button class="knopf" type="submit"><?= te('Anzeigen') ?></button></div>
    </form>
<?php endif; ?>
<?php if ($quelle !== null): ?>
    <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/uebernehmen")) ?>" class="karte formular">
        <?= csrf_feld() ?>
        <input type="hidden" name="quelle" value="<?= $quelle['id'] ?>">
        <h2><?= e($quelle['name']) ?></h2>
        <?php foreach ($personen as $k): ?>
            <label class="check"><input type="checkbox" name="personen[]" value="<?= (int) $k['id'] ?>" checked>
                <?= e($k['nachname'] . ', ' . $k['vorname']) ?>
                <span class="leise klein"><?= e(t(KampfgerichtService::FUNKTIONEN[$k['funktion']] ?? 'Kampfrichter')) ?><?= $k['verein'] !== '' ? ' · ' . e($k['verein']) : '' ?><?= $k['lizenz'] !== '' ? ' · ' . e($k['lizenz']) : '' ?></span>
            </label>
        <?php endforeach; ?>
        <div><button class="knopf primaer" type="submit"><?= te('Ausgewählte übernehmen') ?></button></div>
    </form>
<?php endif; ?>
