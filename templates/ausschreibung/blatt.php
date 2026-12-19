<?php
/**
 * Inhalt der Ausschreibung (Druckansicht, öffentliche Ansicht, Live-Vorschau). Die Blöcke stehen flach hintereinander;
 * ausschreibung.js verteilt sie auf A4-Seiten (Tabellen zeilenweise, Überschriften bleiben beim Folgenden). Ohne
 * JavaScript bleibt es ein durchgehendes Blatt, das der Browser beim Drucken selbst umbricht.
 * Adressen in den Texten (Anmeldelink, Datenschutz) sind klickbar – auch im gespeicherten PDF.
 * @var array{titel: string, untertitel: string, farbe_titel: string, farbe_akzent: string, schrift_titel: string, schrift_text: string,
 *            layout: string, qr: string, qr_svg: string, anmeldelink: string, logos: list<string>, hintergrund: bool, blass: int,
 *            abschnitte: list<array{schluessel: string, titel: string, text: string}>, nach: list<array{schluessel: string, titel: string, text: string}>,
 *            gruppen: bool, gruppen_hinweis: string, einzel: list<array<string, string>>, mannschaft: list<array<string, string>>, exklusiv: list<string>,
 *            kata_listen: list<string>} $a
 * @var callable(string): string $bild Adresse eines Turnierbildes
 */
use Wettkampf\Turnier\LogoService;

// Farben sind geprüft (#rrggbb), Schriften feste Werte aus AusschreibungService::SCHRIFTEN, Deckkraft eine Zahl
$stil = '--aus-titel:' . $a['farbe_titel'] . ';--aus-akzent:' . $a['farbe_akzent'] . ';--aus-blass:' . ($a['blass'] / 100)
    . ';--aus-schrift-titel:' . $a['schrift_titel'] . ';--aus-schrift-text:' . $a['schrift_text'];
$tabelle = static function (array $zeilen): string {
    // feste Spaltenbreiten: geteilte Tabellen und Einzel/Mannschaft stehen bündig untereinander
    $h = '<div class="aus-block"><table class="aus-gruppen"><colgroup><col class="aus-sp-gruppe"><col class="aus-sp-geschlecht"><col class="aus-sp-alter">'
        . '<col class="aus-sp-grad"><col class="aus-sp-disziplin"></colgroup><thead><tr><th>' . te('Gruppe') . '</th><th>' . te('Geschlecht') . '</th><th>' . te('Alter') . '</th><th>'
        . te('Graduierung') . '</th><th>' . te('Disziplin') . '</th></tr></thead><tbody>';
    foreach ($zeilen as $z) {
        $h .= '<tr><td><strong>' . e($z['code']) . '</strong></td><td>' . e($z['geschlecht']) . '</td><td>' . e($z['alter']) . '</td><td>'
            . e($z['graduierung']) . '</td><td>' . e($z['disziplin']) . '</td></tr>';
    }
    return $h . '</tbody></table></div>';
};
// Nur http(s)-Adressen werden zu Links (kein javascript: o. Ä.); Text und Adresse werden escaped, Satzzeichen am Ende bleiben Text
$verlinkt = static function (string $text): string {
    $teile = preg_split('~(https?://[^\s<>"\']+)~i', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    $h = '';
    foreach ($teile as $i => $teil) {
        if ($i % 2 === 0) {
            $h .= e($teil);
            continue;
        }
        $adresse = rtrim($teil, '.,;:!?)');
        $h .= '<a href="' . e($adresse) . '">' . e($adresse) . '</a>' . e(substr($teil, strlen($adresse)));
    }
    return $h;
};
// QR-Code: SVG aus Kern\QrCode (nur Pfade der Bibliothek, Inhalt steckt im Muster), auf dem eigenen Server erzeugt
$qr = static fn(): string => '<a class="aus-qr" href="' . e($a['anmeldelink']) . '">' . $a['qr_svg'] . '<span>' . te('Zur Anmeldung') . '</span></a>';
$abschnitte = static function (array $liste) use ($verlinkt, $qr, $a): string {
    $h = '';
    foreach ($liste as $s) {
        $mitQr = $s['schluessel'] === 'meldung' && $a['qr'] === 'meldung';
        $h .= '<div class="aus-block aus-abschnitt aus-' . e($s['schluessel']) . ($mitQr ? ' aus-mit-qr' : '') . '"><div class="aus-bez">' . e($s['titel']) . ':</div><div class="aus-text">'
            . $verlinkt($s['text']) . '</div>' . ($mitQr ? $qr() : '') . '</div>';
    }
    return $h;
};
?>
<link rel="stylesheet" href="<?= e(asset('schriften.css')) ?>">
<script src="<?= e(asset('ausschreibung.js')) ?>" defer></script>
<div class="blatt ausschreibung aus-layout-<?= e($a['layout']) ?><?= $a['hintergrund'] ? ' mit-hintergrund' : '' ?>" style="<?= e($stil) ?>" data-ausschreibung>
    <?php if ($a['hintergrund']): ?><img class="aus-hintergrund" src="<?= e($bild(LogoService::AUSSCHREIBUNG)) ?>" alt=""><?php endif; ?>
    <div class="aus-inhalt">
        <div class="aus-block aus-kopf">
            <?php if ($a['logos'] || $a['qr'] === 'kopf'): ?>
                <div class="aus-logos">
                    <?php foreach ($a['logos'] as $art): ?><img src="<?= e($bild($art)) ?>" alt="<?= te(LogoService::ARTEN[$art]) ?>"><?php endforeach; ?>
                    <?= $a['qr'] === 'kopf' ? $qr() : '' ?>
                </div>
            <?php endif; ?>
            <div class="aus-titelband">
                <h1 class="aus-titel"><?= e($a['titel']) ?></h1>
                <?php if ($a['untertitel'] !== ''): ?><p class="aus-untertitel"><?= e($a['untertitel']) ?></p><?php endif; ?>
            </div>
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
            <?php if ($a['kata_listen']): ?>
                <div class="aus-block aus-kata-legende">
                    <div class="aus-kata-titel"><?= te('Kata-Listen') ?></div>
                    <?php foreach ($a['kata_listen'] as $i => $liste): ?>
                        <div class="aus-kata-liste"><strong><?= te('Liste {n}', ['n' => $i + 1]) ?>:</strong> <span><?= e($liste) ?></span></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <?= $abschnitte($a['nach']) ?>
    </div>
</div>
