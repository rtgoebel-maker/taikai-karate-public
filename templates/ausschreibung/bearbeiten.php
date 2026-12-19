<?php
/**
 * Ausschreibung bearbeiten: Abschnitte aus den Turnierangaben (automatisch) oder mit eigenem Text, ein-/ausblenden,
 * Gestaltung (Logos, Hintergrundbild, Farben), Veröffentlichung über den Anmeldelink.
 * @var array<string, mixed> $turnier
 * @var array{titel: ?string, untertitel: ?string, farbe_titel: string, farbe_akzent: string, schrift_titel: string, schrift_text: string, layout: string, qr: string, logos: ?list<string>, blass: int,
 *            oeffentlich: bool, gruppen: bool, gruppen_hinweis: ?string, kata_legende: bool, texte: array<string, string>, aus: list<string>} $e
 * @var array<string, string> $vorschlaege
 * @var array<string, array{breite: int, hoehe: int, version: string}> $logos
 * @var string $oeffentlichLink
 * @var bool $qrMoeglich Anmeldelink ist eine vollständige Adresse (öffentliche Adresse eingerichtet)
 */
use Wettkampf\Ausschreibung\AusschreibungService as A;
use Wettkampf\Turnier\LogoService;

$this->layout('layout', ['titel' => t('Ausschreibung'), 'turnier' => $turnier, 'aktiv' => 'druck']);
$tid = (int) $turnier['id'];
$eigen = static fn(string $k): bool => in_array($k, ['titel', 'untertitel', 'gruppen_hinweis'], true) ? $e[$k] !== null : isset($e['texte'][$k]);
$wert = static fn(string $k): string => in_array($k, ['titel', 'untertitel', 'gruppen_hinweis'], true) ? ($e[$k] ?? $vorschlaege[$k]) : ($e['texte'][$k] ?? $vorschlaege[$k]);
$stand = static function (string $k) use ($eigen): string {
    if (!$eigen($k)) {
        return '<span class="tag ok">' . te('automatisch aus den Turnierangaben') . '</span>';
    }
    return '<span class="tag info">' . te('eigener Text') . '</span> <label class="check klein"><input type="checkbox" name="zuruecksetzen[]" value="' . e($k) . '"> '
        . te('zurück auf automatisch') . '</label>';
};
$logoArten = array_intersect_key(LogoService::ARTEN, $logos);
$vorschau = url("turnier/$tid/ausschreibung/vorschau");
$schriftAuswahl = static function (string $name, string $wahl): string {
    $h = '<select name="' . e($name) . '">';
    foreach (A::SCHRIFTEN as $k => [$text]) {
        $h .= '<option value="' . e($k) . '"' . sel($k, $wahl) . '>' . e(t($text)) . '</option>';
    }
    return $h . '</select>';
};
?>
<div class="seitenkopf">
    <h1><?= te('Ausschreibung') ?></h1>
    <div class="knopfleiste">
        <a class="knopf primaer" href="<?= e(url("turnier/$tid/druck/ausschreibung")) ?>" target="_blank"><?= te('Drucken / als PDF ↗') ?></a>
        <a class="knopf" href="<?= e($oeffentlichLink) ?>" target="_blank"><?= $e['oeffentlich'] ? te('Öffentliche Ansicht ↗') : te('Vorschau der öffentlichen Ansicht ↗') ?></a>
    </div>
</div>
<p class="hilfe"><?= te('Die Ausschreibung entsteht aus den Turnierangaben (Name, Datum, Ort, Halle, Meldeschluss, Startgeld, Zahlungsangaben, Klassen, Datenschutz). Abschnitte mit „automatisch“ folgen späteren Änderungen von selbst; wer einen Text ändert, legt ihn fest. Leere Abschnitte erscheinen nicht.') ?></p>

<form method="post" action="<?= e(url("turnier/$tid/ausschreibung")) ?>" enctype="multipart/form-data" class="formular aus-gestalten" data-aus-vorschau="<?= e($vorschau) ?>">
    <?= csrf_feld() ?>
    <div class="aus-einstellungen">
    <section class="karte">
        <h2><?= te('Veröffentlichen') ?></h2>
        <label class="check"><input type="checkbox" name="oeffentlich" value="1"<?= chk($e['oeffentlich']) ?>> <?= te('Ausschreibung über den Anmeldelink öffentlich zeigen (Link auf dem Anmeldeformular)') ?></label>
        <p class="hilfe"><?= te('Adresse:') ?> <code><?= e($oeffentlichLink) ?></code></p>
    </section>

    <section class="karte">
        <h2><?= te('Titel und Gestaltung') ?></h2>
        <fieldset class="aus-varianten">
            <legend><?= te('Variante') ?></legend>
            <?php foreach (A::LAYOUTS as $k => [$name, $text]): ?>
                <label class="check"><input type="radio" name="layout" value="<?= e($k) ?>"<?= chk($e['layout'] === $k) ?>> <strong><?= te($name) ?></strong> – <span class="hilfe"><?= te($text) ?></span></label>
            <?php endforeach; ?>
        </fieldset>
        <label><?= te('QR-Code zur Anmeldung') ?>
            <select name="qr">
                <?php foreach (A::QR_POSITIONEN as $k => $text): ?><option value="<?= e($k) ?>"<?= sel($k, $e['qr']) ?>><?= te($text) ?></option><?php endforeach; ?>
            </select>
        </label>
        <?php if (!$qrMoeglich): ?>
            <p class="hilfe"><?= te('Der QR-Code erscheint, sobald die öffentliche Adresse eingerichtet ist (System → E-Mail-Versand) – ohne sie wäre der Anmeldelink unvollständig.') ?></p>
        <?php else: ?>
            <p class="hilfe"><?= te('Der QR-Code führt direkt zur Anmeldung; der Anmeldelink im Text ist auch im PDF anklickbar.') ?></p>
        <?php endif; ?>
        <label><?= te('Titel') ?> <?= $stand('titel') ?> <input name="titel" maxlength="<?= A::MAX_TITEL ?>" value="<?= e($wert('titel')) ?>"></label>
        <label><?= te('Untertitel') ?> <?= $stand('untertitel') ?> <input name="untertitel" maxlength="<?= A::MAX_TITEL ?>" value="<?= e($wert('untertitel')) ?>"></label>
        <div class="zeile">
            <label><?= te('Farbe Titel') ?> <input type="color" name="farbe_titel" value="<?= e($e['farbe_titel']) ?>"></label>
            <label><?= te('Farbe Untertitel und Hervorhebungen') ?> <input type="color" name="farbe_akzent" value="<?= e($e['farbe_akzent']) ?>"></label>
        </div>
        <div class="zeile">
            <label><?= te('Schrift Titel') ?> <?= $schriftAuswahl('schrift_titel', $e['schrift_titel']) ?></label>
            <label><?= te('Schrift Text') ?> <?= $schriftAuswahl('schrift_text', $e['schrift_text']) ?></label>
        </div>
        <p class="hilfe"><?= te('Gängige, frei lizenzierte Schriften (SIL Open Font License bzw. Apache 2.0), vom eigenen Server geladen.') ?></p>
        <fieldset>
            <legend><?= te('Logos oben') ?></legend>
            <?php foreach ($logoArten as $art => $name): ?>
                <label class="check"><input type="checkbox" name="logos[]" value="<?= e($art) ?>"<?= chk($e['logos'] === null || in_array($art, $e['logos'], true)) ?>> <?= te($name) ?></label>
            <?php endforeach; ?>
            <p class="hilfe"><?= th('Logos werden unter <a href="{url}">Urkunden gestalten</a> hochgeladen und hier mitverwendet.', ['url' => url("turnier/$tid/druck/urkunden/gestalten")]) ?></p>
        </fieldset>
        <fieldset>
            <legend><?= te('Hintergrundbild') ?></legend>
            <?php if (isset($logos[LogoService::AUSSCHREIBUNG])): ?>
                <p><img src="<?= e(url("turnier/$tid/logo/" . LogoService::AUSSCHREIBUNG, ['v' => $logos[LogoService::AUSSCHREIBUNG]['version']])) ?>" alt="" style="max-height:120px;opacity:<?= $e['blass'] / 100 ?>;border:1px solid #ccc"></p>
                <label class="check"><input type="checkbox" name="hintergrund_entfernen" value="1"> <?= te('Hintergrundbild entfernen') ?></label>
            <?php endif; ?>
            <label><?= te('Bild hochladen (PNG, JPG, WebP; max. {mb} MB)', ['mb' => intdiv(LogoService::MAX_BYTES_HINTERGRUND, 1024 * 1024)]) ?> <input type="file" name="hintergrund" accept="image/png,image/jpeg,image/webp,image/gif"></label>
            <label><span><?= str_replace('{wert}', '<b id="aus-blass-wert">' . $e['blass'] . '</b>', te('Deckkraft (blass = gut lesbar): {wert} %')) ?></span> <input type="range" name="blass" min="<?= A::BLASS_MIN ?>" max="<?= A::BLASS_MAX ?>" step="5" value="<?= $e['blass'] ?>" data-anzeige="aus-blass-wert"></label>
            <p class="hilfe"><?= te('Ein neues Bild erscheint in der Vorschau nach dem Speichern.') ?></p>
        </fieldset>
    </section>

    <section class="karte">
        <h2><?= te('Abschnitte') ?></h2>
        <?php foreach (A::ABSCHNITTE as $k => $titel): ?>
            <?= $this->teil('ausschreibung/teil_abschnitt', ['k' => $k, 'titel' => $titel, 'an' => !in_array($k, $e['aus'], true), 'wert' => $wert($k), 'stand' => $stand($k)]) ?>
        <?php endforeach; ?>
    </section>

    <section class="karte">
        <h2><?= te('Gruppen') ?></h2>
        <label class="check"><input type="checkbox" name="gruppen" value="1"<?= chk($e['gruppen']) ?>> <?= te('Gruppentabellen aus den Klassen zeigen (Einzel und Mannschaft)') ?></label>
        <label class="check"><input type="checkbox" name="kata_legende" value="1"<?= chk($e['kata_legende']) ?>> <?= te('Kata-Listen als Legende unter den Tabellen (in der Zeile nur „Kata (Liste 1)“ – spart Platz)') ?></label>
        <label><?= te('Hervorgehobener Hinweis über den Tabellen') ?> <?= $stand('gruppen_hinweis') ?> <input name="gruppen_hinweis" maxlength="500" value="<?= e($wert('gruppen_hinweis')) ?>"></label>
        <p class="hilfe"><?= th('Die Tabellen folgen den <a href="{url}">Klassen</a> (Kürzel, Geschlecht, Alter, Graduierung, Disziplin bzw. Kata). Sich ausschließende Gruppen werden automatisch genannt.', ['url' => url("turnier/$tid/klassen")]) ?></p>
        <?php foreach (A::NACH_GRUPPEN as $k => $titel): ?>
            <?= $this->teil('ausschreibung/teil_abschnitt', ['k' => $k, 'titel' => $titel, 'an' => !in_array($k, $e['aus'], true), 'wert' => $wert($k), 'stand' => $stand($k)]) ?>
        <?php endforeach; ?>
    </section>

    </div>

    <aside class="aus-vorschau-spalte">
        <div class="karte">
            <h2><?= te('Vorschau') ?></h2>
            <p class="hilfe"><?= te('A4-Seiten wie im Druck – folgt den Eingaben sofort, gespeichert wird erst mit dem Knopf.') ?></p>
            <iframe class="aus-vorschau-bild" name="aus-vorschau" title="<?= te('Vorschau der Ausschreibung') ?>" src="<?= e($vorschau) ?>"></iframe>
            <div class="knopf-stapel">
                <button class="knopf primaer" type="submit"><?= te('Ausschreibung speichern') ?></button>
                <a class="knopf" href="<?= e(url("turnier/$tid/druck/ausschreibung")) ?>" target="_blank"><?= te('Drucken / als PDF ↗') ?></a>
            </div>
        </div>
    </aside>
</form>
<script src="<?= e(asset('ausschreibung.js')) ?>" defer></script>
