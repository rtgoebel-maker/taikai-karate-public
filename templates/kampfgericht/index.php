<?php
/**
 * Kampfgericht: Einteilung je Tatami (Soll/Ist), nicht eingeteilte Kampfrichter, neue Person, Soll-Besetzung.
 * Für die Leitung zusätzlich: Einschalten, Hauptkampfrichter, Link zur Abrechnung.
 *
 * @var array<string, mixed> $turnier
 * @var array{aktiv: bool, soll_obmann: int, soll_kampfrichter: int} $einstellungen
 * @var array{tatamis: list<array<string, mixed>>, frei: list<array<string, mixed>>} $einteilung
 * @var bool $leitet
 * @var list<array<string, mixed>> $hauptkampfrichter
 * @var bool $quellen frühere Turniere zum Übernehmen vorhanden
 */
use Wettkampf\Identitaet\Konten;
use Wettkampf\Kampfgericht\KampfgerichtService;
use Wettkampf\Kern\Http\Session;

$this->layout('layout', ['titel' => t('Kampfgericht'), 'turnier' => $turnier, 'aktiv' => 'kampfgericht']);
$tid = (int) $turnier['id'];
$e = $einstellungen;
$tatamis = $einteilung['tatamis'];
$anzahl = count($einteilung['frei']) + array_sum(array_map(static fn(array $t) => count($t['obleute']) + count($t['kampfrichter']), $tatamis));
$person = function (array $k) use ($tid, $tatamis): string {
    ob_start(); ?>
    <li>
        <a href="<?= e(url("turnier/$tid/kampfgericht/person/{$k['id']}")) ?>"><strong><?= e($k['nachname']) ?>, <?= e($k['vorname']) ?></strong></a>
        <?= $k['verein'] !== '' ? '<span class="leise klein">' . e($k['verein']) . '</span>' : '' ?>
        <?= $k['lizenz'] !== '' ? '<span class="tag">' . e($k['lizenz']) . '</span>' : '' ?>
        <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/person/{$k['id']}/einteilen")) ?>" class="zeile-knopf">
            <?= csrf_feld() ?>
            <?= $this->teil('kampfgericht/teil_einsatz', ['tatamis' => $tatamis, 'tatamiId' => $k['tatami_id'] === null ? null : (int) $k['tatami_id'], 'funktion' => (string) $k['funktion'], 'auto' => true]) ?>
            <button class="knopf klein" type="submit"><?= te('Einteilen') ?></button>
        </form>
    </li>
    <?php return (string) ob_get_clean();
};
?>
<div class="titelzeile">
    <h1><?= te('Kampfgericht') ?></h1>
    <a class="knopf" href="<?= e(url("turnier/$tid/kampfgericht/aushang")) ?>"><?= te('Aushang drucken') ?></a>
    <?php if ($leitet): ?><a class="knopf" href="<?= e(url("turnier/$tid/kampfgericht/abrechnung")) ?>"><?= te('Abrechnung & Quittungen') ?></a><?php endif; ?>
</div>
<p class="leise"><?= te('Kampfrichter und Obleute je Tatami einteilen. Der Hauptkampfrichter sieht und pflegt nur diese Seite; Sätze, Auszahlung und Quittungen bearbeitet die Wettkampfleitung.') ?></p>

<?php if (!empty($turnier['fuehrung_instanz'])): ?>
    <div class="meldung meldung-hinweis"><?= te('Das Kampfgericht wird online gepflegt und nicht an den Hallen-Laptop übergeben. Änderungen bitte in der Online-Installation vornehmen.') ?></div>
<?php endif; ?>

<?php if ($leitet && !$e['aktiv']): ?>
    <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/einschalten")) ?>" class="karte formular">
        <?= csrf_feld() ?>
        <input type="hidden" name="aktiv" value="1">
        <h2><?= te('Kampfgericht einrichten (optional)') ?></h2>
        <p><?= te('Plant Kampfrichter und Obleute je Tatami, gibt dem Hauptkampfrichter einen eigenen Zugang und rechnet die Aufwandsentschädigung mit Quittung ab. Danach erscheint „Kampfgericht“ im Menü des Turniers.') ?></p>
        <div><button class="knopf primaer" type="submit"><?= te('Kampfgericht einrichten') ?></button></div>
    </form>
<?php endif; ?>

<p>
    <strong><?= te('Soll je Tatami: {obmann} Obmann + {kampfrichter} Kampfrichter', ['obmann' => $e['soll_obmann'], 'kampfrichter' => $e['soll_kampfrichter']]) ?></strong>
    · <?= te('{n} Personen erfasst', ['n' => $anzahl]) ?>
</p>

<div class="raster">
    <?php foreach ($tatamis as $t): ?>
        <div class="karte tatami-karte">
            <h2><?= e($t['bezeichnung']) ?>
                <?php $fehlt = max(0, $t['fehlt_obmann']) + max(0, $t['fehlt_kampfrichter']); ?>
                <?php if ($fehlt > 0): ?><span class="tag warn"><?= te('{n} fehlen', ['n' => $fehlt]) ?></span>
                <?php elseif ($t['fehlt_obmann'] < 0 || $t['fehlt_kampfrichter'] < 0): ?><span class="tag info"><?= te('mehr als Soll') ?></span>
                <?php else: ?><span class="tag ok"><?= te('vollständig') ?></span><?php endif; ?>
            </h2>
            <h3><?= te('Obmann') ?> <span class="leise klein"><?= count($t['obleute']) ?>/<?= $e['soll_obmann'] ?></span></h3>
            <ul class="hinweisliste">
                <?php foreach ($t['obleute'] as $k): ?><?= $person($k) ?><?php endforeach; ?>
                <?php if (!$t['obleute']): ?><li class="leise"><?= te('noch niemand') ?></li><?php endif; ?>
            </ul>
            <h3><?= te('Kampfrichter') ?> <span class="leise klein"><?= count($t['kampfrichter']) ?>/<?= $e['soll_kampfrichter'] ?></span></h3>
            <ul class="hinweisliste">
                <?php foreach ($t['kampfrichter'] as $k): ?><?= $person($k) ?><?php endforeach; ?>
                <?php if (!$t['kampfrichter']): ?><li class="leise"><?= te('noch niemand') ?></li><?php endif; ?>
            </ul>
        </div>
    <?php endforeach; ?>
    <div class="karte">
        <h2><?= te('Nicht eingeteilt') ?> <span class="leise klein"><?= count($einteilung['frei']) ?></span></h2>
        <ul class="hinweisliste">
            <?php foreach ($einteilung['frei'] as $k): ?><?= $person($k) ?><?php endforeach; ?>
            <?php if (!$einteilung['frei']): ?><li class="leise"><?= te('Alle sind eingeteilt.') ?></li><?php endif; ?>
        </ul>
    </div>
</div>

<div class="zwei-spalten">
    <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/person")) ?>" class="karte formular">
        <?= csrf_feld() ?>
        <h2><?= te('Kampfrichter hinzufügen') ?></h2>
        <?= $this->teil('kampfgericht/teil_person', ['person' => [], 'tatamis' => $tatamis]) ?>
        <div class="knopfleiste">
            <button class="knopf primaer" type="submit"><?= te('Hinzufügen') ?></button>
            <?php if ($quellen): ?><a class="knopf" href="<?= e(url("turnier/$tid/kampfgericht/uebernehmen")) ?>"><?= te('Aus früherem Turnier übernehmen …') ?></a><?php endif; ?>
        </div>
    </form>
    <div>
        <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/soll")) ?>" class="karte formular">
            <?= csrf_feld() ?>
            <h2><?= te('Besetzung je Tatami') ?></h2>
            <p class="hilfe"><?= te('Üblich sind ein Obmann und fünf Kampfrichter je Tatami; bei kleinen Turnieren z. B. ein Obmann und drei Kampfrichter.') ?></p>
            <div class="zeile">
                <label><?= te('Obleute je Tatami') ?> <input type="number" name="soll_obmann" min="0" max="<?= KampfgerichtService::MAX_SOLL ?>" value="<?= $e['soll_obmann'] ?>" required></label>
                <label><?= te('Kampfrichter je Tatami') ?> <input type="number" name="soll_kampfrichter" min="0" max="<?= KampfgerichtService::MAX_SOLL ?>" value="<?= $e['soll_kampfrichter'] ?>" required></label>
            </div>
            <div><button class="knopf" type="submit"><?= te('Besetzung speichern') ?></button></div>
        </form>

        <?php if ($leitet && !Session::istDemo()): ?>
            <div class="karte formular">
                <h2><?= te('Hauptkampfrichter') ?></h2>
                <p class="hilfe"><?= te('Ein eigenes Konto, das nur diese Seite sieht: Kampfrichter pflegen und einteilen. Keine Teilnehmer, Ergebnisse oder Abrechnung.') ?></p>
                <ul class="hinweisliste">
                    <?php foreach ($hauptkampfrichter as $h): ?>
                        <li><?= e(trim($h['vorname'] . ' ' . $h['nachname']) ?: $h['name']) ?> <span class="leise klein"><?= e($h['email']) ?></span>
                            <?= $h['aktiv'] ? '' : '<span class="tag">' . te('deaktiviert') . '</span>' ?>
                            <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/hauptkampfrichter/{$h['id']}/entfernen")) ?>" class="inline" data-bestaetigen="<?= te('Rolle Hauptkampfrichter entziehen?') ?>">
                                <?= csrf_feld() ?>
                                <button class="knopf klein" type="submit"><?= te('Entziehen') ?></button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                    <?php if (!$hauptkampfrichter): ?><li class="leise"><?= te('Noch kein Hauptkampfrichter ernannt.') ?></li><?php endif; ?>
                </ul>
                <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/hauptkampfrichter")) ?>" class="formular">
                    <?= csrf_feld() ?>
                    <label><?= te('E-Mail eines bestehenden Kontos') ?> <span class="zeile-knopf"><input type="email" name="email" required maxlength="190" autocomplete="off"><button class="knopf" type="submit"><?= te('Ernennen') ?></button></span></label>
                </form>
                <details>
                    <summary><?= te('Neues Konto anlegen und ernennen') ?></summary>
                    <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/hauptkampfrichter")) ?>" class="formular">
                        <?= csrf_feld() ?>
                        <input type="hidden" name="neu" value="1">
                        <div class="zeile">
                            <label><?= te('Vorname') ?> <input name="vorname" required maxlength="100"></label>
                            <label><?= te('Nachname') ?> <input name="nachname" required maxlength="100"></label>
                        </div>
                        <label><?= te('E-Mail (Benutzername)') ?> <input type="email" name="email" required maxlength="190" autocomplete="off"></label>
                        <label><?= te('Passwort (mind. {n} Zeichen)', ['n' => Konten::MIN_PASSWORT]) ?> <input type="password" name="passwort" minlength="<?= Konten::MIN_PASSWORT ?>" required autocomplete="new-password"></label>
                        <div><button class="knopf" type="submit"><?= te('Anlegen und ernennen') ?></button></div>
                    </form>
                </details>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($leitet && $e['aktiv']): ?>
    <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/einschalten")) ?>" class="inline" data-bestaetigen="<?= te('Kampfgericht im Menü ausblenden? Die Angaben bleiben erhalten.') ?>">
        <?= csrf_feld() ?>
        <input type="hidden" name="aktiv" value="0">
        <button class="link klein" type="submit"><?= te('Kampfgericht im Menü ausblenden') ?></button>
    </form>
<?php endif; ?>
