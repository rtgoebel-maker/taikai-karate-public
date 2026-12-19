<?php
/**
 * Ausschreibung bearbeiten: Abschnitte aus den Turnierangaben (automatisch) oder mit eigenem Text, ein-/ausblenden,
 * Gestaltung (Logos, Hintergrundbild, Farben), Veröffentlichung über den Anmeldelink.
 * @var array<string, mixed> $turnier
 * @var array{titel: ?string, untertitel: ?string, farbe_titel: string, farbe_akzent: string, logos: ?list<string>, blass: int,
 *            oeffentlich: bool, gruppen: bool, gruppen_hinweis: ?string, texte: array<string, string>, aus: list<string>} $e
 * @var array<string, string> $vorschlaege
 * @var array<string, array{breite: int, hoehe: int, version: string}> $logos
 * @var string $oeffentlichLink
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
?>
<div class="seitenkopf">
    <h1><?= te('Ausschreibung') ?></h1>
    <div class="knopfleiste">
        <a class="knopf primaer" href="<?= e(url("turnier/$tid/druck/ausschreibung")) ?>" target="_blank"><?= te('Drucken / als PDF ↗') ?></a>
        <a class="knopf" href="<?= e($oeffentlichLink) ?>" target="_blank"><?= $e['oeffentlich'] ? te('Öffentliche Ansicht ↗') : te('Vorschau der öffentlichen Ansicht ↗') ?></a>
    </div>
</div>
<p class="hilfe"><?= te('Die Ausschreibung entsteht aus den Turnierangaben (Name, Datum, Ort, Halle, Meldeschluss, Startgeld, Zahlungsangaben, Klassen, Datenschutz). Abschnitte mit „automatisch“ folgen späteren Änderungen von selbst; wer einen Text ändert, legt ihn fest. Leere Abschnitte erscheinen nicht.') ?></p>

<form method="post" action="<?= e(url("turnier/$tid/ausschreibung")) ?>" enctype="multipart/form-data" class="formular">
    <?= csrf_feld() ?>
    <section class="karte">
        <h2><?= te('Veröffentlichen') ?></h2>
        <label class="check"><input type="checkbox" name="oeffentlich" value="1"<?= chk($e['oeffentlich']) ?>> <?= te('Ausschreibung über den Anmeldelink öffentlich zeigen (Link auf dem Anmeldeformular)') ?></label>
        <p class="hilfe"><?= te('Adresse:') ?> <code><?= e($oeffentlichLink) ?></code></p>
    </section>

    <section class="karte">
        <h2><?= te('Titel und Gestaltung') ?></h2>
        <label><?= te('Titel') ?> <?= $stand('titel') ?> <input name="titel" maxlength="<?= A::MAX_TITEL ?>" value="<?= e($wert('titel')) ?>"></label>
        <label><?= te('Untertitel') ?> <?= $stand('untertitel') ?> <input name="untertitel" maxlength="<?= A::MAX_TITEL ?>" value="<?= e($wert('untertitel')) ?>"></label>
        <div class="zeile">
            <label><?= te('Farbe Titel') ?> <input type="color" name="farbe_titel" value="<?= e($e['farbe_titel']) ?>"></label>
            <label><?= te('Farbe Untertitel und Hervorhebungen') ?> <input type="color" name="farbe_akzent" value="<?= e($e['farbe_akzent']) ?>"></label>
        </div>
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
            <label><?= te('Deckkraft (blass = gut lesbar): {wert} %', ['wert' => $e['blass']]) ?> <input type="range" name="blass" min="<?= A::BLASS_MIN ?>" max="<?= A::BLASS_MAX ?>" step="5" value="<?= $e['blass'] ?>"></label>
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
        <label><?= te('Hervorgehobener Hinweis über den Tabellen') ?> <?= $stand('gruppen_hinweis') ?> <input name="gruppen_hinweis" maxlength="500" value="<?= e($wert('gruppen_hinweis')) ?>"></label>
        <p class="hilfe"><?= th('Die Tabellen folgen den <a href="{url}">Klassen</a> (Kürzel, Geschlecht, Alter, Graduierung, Disziplin bzw. Kata). Sich ausschließende Gruppen werden automatisch genannt.', ['url' => url("turnier/$tid/klassen")]) ?></p>
        <?php foreach (A::NACH_GRUPPEN as $k => $titel): ?>
            <?= $this->teil('ausschreibung/teil_abschnitt', ['k' => $k, 'titel' => $titel, 'an' => !in_array($k, $e['aus'], true), 'wert' => $wert($k), 'stand' => $stand($k)]) ?>
        <?php endforeach; ?>
    </section>

    <div class="knopfleiste"><button class="knopf primaer" type="submit"><?= te('Ausschreibung speichern') ?></button></div>
</form>
