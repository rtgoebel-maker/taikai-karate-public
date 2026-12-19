<?php
/**
 * Inhalt der Ausschreibung (Druckansicht und öffentliche Ansicht).
 * @var array{titel: string, untertitel: string, farbe_titel: string, farbe_akzent: string, logos: list<string>, hintergrund: bool, blass: int,
 *            abschnitte: list<array{titel: string, text: string}>, nach: list<array{titel: string, text: string}>,
 *            gruppen: bool, gruppen_hinweis: string, einzel: list<array<string, string>>, mannschaft: list<array<string, string>>, exklusiv: list<string>} $a
 * @var callable(string): string $bild Adresse eines Turnierbildes
 */
use Wettkampf\Turnier\LogoService;

// Farben sind geprüft (#rrggbb), Deckkraft eine Zahl – sicher im style-Attribut
$stil = '--aus-titel:' . $a['farbe_titel'] . ';--aus-akzent:' . $a['farbe_akzent'] . ';--aus-blass:' . ($a['blass'] / 100);
$tabelle = static function (array $zeilen): string {
    $h = '<table class="aus-gruppen"><thead><tr><th>' . te('Gruppe') . '</th><th>' . te('Geschlecht') . '</th><th>' . te('Alter') . '</th><th>'
        . te('Graduierung') . '</th><th>' . te('Disziplin') . '</th></tr></thead><tbody>';
    foreach ($zeilen as $z) {
        $h .= '<tr><td><strong>' . e($z['code']) . '</strong></td><td>' . e($z['geschlecht']) . '</td><td>' . e($z['alter']) . '</td><td>'
            . e($z['graduierung']) . '</td><td>' . e($z['disziplin']) . '</td></tr>';
    }
    return $h . '</tbody></table>';
};
$abschnitte = static function (array $liste): string {
    $h = '<dl class="aus-abschnitte">';
    foreach ($liste as $s) {
        $h .= '<dt>' . e($s['titel']) . ':</dt><dd>' . e($s['text']) . '</dd>';
    }
    return $h . '</dl>';
};
?>
<div class="blatt ausschreibung<?= $a['hintergrund'] ? ' mit-hintergrund' : '' ?>" style="<?= e($stil) ?>">
    <?php if ($a['hintergrund']): ?><img class="aus-hintergrund" src="<?= e($bild(LogoService::AUSSCHREIBUNG)) ?>" alt=""><?php endif; ?>
    <div class="aus-inhalt">
        <?php if ($a['logos']): ?>
            <div class="aus-logos">
                <?php foreach ($a['logos'] as $art): ?><img src="<?= e($bild($art)) ?>" alt="<?= te(LogoService::ARTEN[$art]) ?>"><?php endforeach; ?>
            </div>
        <?php endif; ?>
        <h1 class="aus-titel"><?= e($a['titel']) ?></h1>
        <?php if ($a['untertitel'] !== ''): ?><p class="aus-untertitel"><?= e($a['untertitel']) ?></p><?php endif; ?>

        <?= $abschnitte($a['abschnitte']) ?>

        <?php if ($a['gruppen']): ?>
            <section class="aus-gruppenteil">
                <h2><?= te('Gruppen') ?></h2>
                <?php if ($a['gruppen_hinweis'] !== ''): ?><p class="aus-hervor"><?= e($a['gruppen_hinweis']) ?></p><?php endif; ?>
                <?php if ($a['einzel']): ?>
                    <h3><?= te('Einzel') ?></h3>
                    <?php foreach ($a['exklusiv'] as $hinweis): ?><p class="aus-hinweis"><?= e($hinweis) ?></p><?php endforeach; ?>
                    <?= $tabelle($a['einzel']) ?>
                <?php endif; ?>
                <?php if ($a['mannschaft']): ?>
                    <h3><?= te('Mannschaft') ?></h3>
                    <?= $tabelle($a['mannschaft']) ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($a['nach']): ?><?= $abschnitte($a['nach']) ?><?php endif; ?>
    </div>
</div>
