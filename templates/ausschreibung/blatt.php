<?php
/**
 * Inhalt der Ausschreibung (Druckansicht, öffentliche Ansicht, Live-Vorschau). Die Blöcke stehen flach hintereinander;
 * ausschreibung.js verteilt sie auf A4-Seiten (Tabellen zeilenweise, Überschriften bleiben beim Folgenden). Ohne
 * JavaScript bleibt es ein durchgehendes Blatt, das der Browser beim Drucken selbst umbricht.
 * @var array{titel: string, untertitel: string, farbe_titel: string, farbe_akzent: string, schrift_titel: string, schrift_text: string,
 *            logos: list<string>, hintergrund: bool, blass: int,
 *            abschnitte: list<array{titel: string, text: string}>, nach: list<array{titel: string, text: string}>,
 *            gruppen: bool, gruppen_hinweis: string, einzel: list<array<string, string>>, mannschaft: list<array<string, string>>, exklusiv: list<string>} $a
 * @var callable(string): string $bild Adresse eines Turnierbildes
 */
use Wettkampf\Turnier\LogoService;

// Farben sind geprüft (#rrggbb), Schriften feste Werte aus AusschreibungService::SCHRIFTEN, Deckkraft eine Zahl
$stil = '--aus-titel:' . $a['farbe_titel'] . ';--aus-akzent:' . $a['farbe_akzent'] . ';--aus-blass:' . ($a['blass'] / 100)
    . ';--aus-schrift-titel:' . $a['schrift_titel'] . ';--aus-schrift-text:' . $a['schrift_text'];
$tabelle = static function (array $zeilen): string {
    $h = '<div class="aus-block"><table class="aus-gruppen"><thead><tr><th>' . te('Gruppe') . '</th><th>' . te('Geschlecht') . '</th><th>' . te('Alter') . '</th><th>'
        . te('Graduierung') . '</th><th>' . te('Disziplin') . '</th></tr></thead><tbody>';
    foreach ($zeilen as $z) {
        $h .= '<tr><td><strong>' . e($z['code']) . '</strong></td><td>' . e($z['geschlecht']) . '</td><td>' . e($z['alter']) . '</td><td>'
            . e($z['graduierung']) . '</td><td>' . e($z['disziplin']) . '</td></tr>';
    }
    return $h . '</tbody></table></div>';
};
$abschnitte = static function (array $liste): string {
    $h = '';
    foreach ($liste as $s) {
        $h .= '<div class="aus-block aus-abschnitt"><div class="aus-bez">' . e($s['titel']) . ':</div><div class="aus-text">' . e($s['text']) . '</div></div>';
    }
    return $h;
};
?>
<link rel="stylesheet" href="<?= e(asset('schriften.css')) ?>">
<script src="<?= e(asset('ausschreibung.js')) ?>" defer></script>
<div class="blatt ausschreibung<?= $a['hintergrund'] ? ' mit-hintergrund' : '' ?>" style="<?= e($stil) ?>" data-ausschreibung>
    <?php if ($a['hintergrund']): ?><img class="aus-hintergrund" src="<?= e($bild(LogoService::AUSSCHREIBUNG)) ?>" alt=""><?php endif; ?>
    <div class="aus-inhalt">
        <div class="aus-block aus-kopf">
            <?php if ($a['logos']): ?>
                <div class="aus-logos">
                    <?php foreach ($a['logos'] as $art): ?><img src="<?= e($bild($art)) ?>" alt="<?= te(LogoService::ARTEN[$art]) ?>"><?php endforeach; ?>
                </div>
            <?php endif; ?>
            <h1 class="aus-titel"><?= e($a['titel']) ?></h1>
            <?php if ($a['untertitel'] !== ''): ?><p class="aus-untertitel"><?= e($a['untertitel']) ?></p><?php endif; ?>
        </div>
        <?= $abschnitte($a['abschnitte']) ?>
        <?php if ($a['gruppen']): ?>
            <h2 class="aus-block aus-gruppen-titel" data-mit-naechstem><?= te('Gruppen') ?></h2>
            <?php if ($a['gruppen_hinweis'] !== ''): ?><p class="aus-block aus-hervor" data-mit-naechstem><?= e($a['gruppen_hinweis']) ?></p><?php endif; ?>
            <?php if ($a['einzel']): ?>
                <h3 class="aus-block aus-untertitel-gruppe" data-mit-naechstem><?= te('Einzel') ?></h3>
                <?php foreach ($a['exklusiv'] as $hinweis): ?><p class="aus-block aus-hinweis" data-mit-naechstem><?= e($hinweis) ?></p><?php endforeach; ?>
                <?= $tabelle($a['einzel']) ?>
            <?php endif; ?>
            <?php if ($a['mannschaft']): ?>
                <h3 class="aus-block aus-untertitel-gruppe" data-mit-naechstem><?= te('Mannschaft') ?></h3>
                <?= $tabelle($a['mannschaft']) ?>
            <?php endif; ?>
        <?php endif; ?>
        <?= $abschnitte($a['nach']) ?>
    </div>
</div>
