<?php
/**
 * Kampfrichter bearbeiten (Hauptkampfrichter und Leitung).
 * @var array<string, mixed> $turnier
 * @var array<string, mixed> $person
 * @var list<array{id: int, bezeichnung: string}> $tatamis
 * @var array<string, string> $funktionen
 */
$this->layout('layout', ['titel' => t('Kampfrichter bearbeiten'), 'turnier' => $turnier, 'aktiv' => 'kampfgericht']);
$tid = (int) $turnier['id'];
$pid = (int) $person['id'];
?>
<p class="obertitel"><a href="<?= e(url("turnier/$tid/kampfgericht")) ?>"><?= te('Kampfgericht') ?></a></p>
<h1><?= e($person['vorname'] . ' ' . $person['nachname']) ?></h1>
<form method="post" action="<?= e(url("turnier/$tid/kampfgericht/person/$pid")) ?>" class="karte formular">
    <?= csrf_feld() ?>
    <?= $this->teil('kampfgericht/teil_person', ['person' => $person, 'tatamis' => $tatamis, 'funktionen' => $funktionen]) ?>
    <div class="knopfleiste">
        <button class="knopf primaer" type="submit"><?= te('Speichern') ?></button>
        <a class="knopf" href="<?= e(url("turnier/$tid/kampfgericht")) ?>"><?= te('Abbrechen') ?></a>
    </div>
</form>
<?php if ($person['ausgezahlt_am'] === null): ?>
    <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/person/$pid/loeschen")) ?>" class="karte formular" data-bestaetigen="<?= te('Kampfrichter entfernen?') ?>">
        <?= csrf_feld() ?>
        <div><button class="knopf gefahr" type="submit"><?= te('Kampfrichter entfernen') ?></button></div>
    </form>
<?php else: ?>
    <p class="leise"><?= te('Die Entschädigung ist ausgezahlt (Quittung {nr}) – entfernen erst nach Zurücknehmen der Auszahlung.', ['nr' => (string) $person['quittung_nr']]) ?></p>
<?php endif; ?>
