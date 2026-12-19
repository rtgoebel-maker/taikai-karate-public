<?php
/**
 * Aushang: Kampfgericht je Tatami (A4, zum Aushängen bzw. für die Besprechung der Kampfrichter).
 * Ohne Kontaktdaten und Beträge – nur Name, Verein, Lizenz.
 *
 * @var array<string, mixed> $turnier
 * @var array{obmann_wechsel: bool} $einstellungen
 * @var array{tatamis: list<array<string, mixed>>, frei: list<array<string, mixed>>} $einteilung
 */
$this->layout('druck/layout', [
    'titel' => t('Kampfgericht'),
    'turnier' => $turnier,
    'zusatz' => '<a href="' . e(url("turnier/{$turnier['id']}/kampfgericht")) . '">' . te('Zum Kampfgericht') . '</a>',
]);
$zeilen = static function (array $liste, int $soll): array {
    $z = array_map(static fn(array $k) => $k, $liste);
    for ($i = count($z); $i < $soll; $i++) {
        $z[] = null; // freie Zeile zum Nachtragen
    }
    return $z;
};
?>
<div class="blatt">
    <h1><?= te('Kampfgericht') ?> · <?= e($turnier['name']) ?></h1>
    <p><?= e(datum_de($turnier['datum'])) ?><?= $turnier['ort'] ? ' · ' . e($turnier['ort']) : '' ?><?= $einstellungen['obmann_wechsel'] ? ' · ' . te('Obmann im Wechsel') : '' ?></p>
    <?php foreach ($einteilung['tatamis'] as $t): ?>
        <h2><?= e($t['bezeichnung']) ?></h2>
        <table>
            <thead><tr><th><?= te('Funktion') ?></th><th><?= te('Name') ?></th><th><?= te('Verein') ?></th><th><?= te('Lizenz / Qualifikation') ?></th></tr></thead>
            <tbody>
            <?php foreach ($t['gruppen'] as $f => $liste): ?>
                <?php foreach ($zeilen($liste, $t['soll'][$f]) as $k): ?>
                    <tr><td><?= e(t(\Wettkampf\Kampfgericht\KampfgerichtService::FUNKTIONEN[$f])) ?></td><td><?= $k ? e($k['nachname'] . ', ' . $k['vorname']) : '' ?></td><td><?= $k ? e($k['verein']) : '' ?></td><td><?= $k ? e($k['lizenz']) : '' ?></td></tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endforeach; ?>
    <?php if ($einteilung['frei']): ?>
        <h2><?= te('Nicht eingeteilt') ?></h2>
        <p><?= e(implode(' · ', array_map(static fn(array $k) => $k['nachname'] . ', ' . $k['vorname'], $einteilung['frei']))) ?></p>
    <?php endif; ?>
</div>
