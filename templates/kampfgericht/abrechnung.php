<?php
/**
 * Abrechnung des Kampfgerichts (nur Leitung): Sätze je Funktion, eigener Betrag und Fahrtkosten je Person, Auszahlung, Quittungen.
 *
 * @var array<string, mixed> $turnier
 * @var array{satz_mattenchef_cent: int, satz_obmann_cent: int, obmann_wechsel: bool, satz_kampfrichter_cent: int, zahlstelle: string, quittung_text: string, quittung_praefix: string} $einstellungen
 * @var list<array<string, mixed>> $personen
 * @var array{gesamt: int, ausgezahlt: int, offen: int, anzahl: int, anzahl_ausgezahlt: int} $summen
 */
use Wettkampf\Kampfgericht\KampfgerichtService;
use Wettkampf\Kern\Sprache;

$this->layout('layout', ['titel' => t('Abrechnung Kampfgericht'), 'turnier' => $turnier, 'aktiv' => 'kampfgericht']);
$tid = (int) $turnier['id'];
$e = $einstellungen;
$euro = static fn(int $cent): string => Sprache::euro($cent);
$eingabe = static fn(int $cent): string => $cent === 0 ? '' : number_format($cent / 100, 2, ',', '');
?>
<p class="obertitel"><a href="<?= e(url("turnier/$tid/kampfgericht")) ?>"><?= te('Kampfgericht') ?></a></p>
<div class="titelzeile">
    <h1><?= te('Abrechnung Kampfgericht') ?></h1>
    <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/quittungen")) ?>" class="inline">
        <?= csrf_feld() ?>
        <button class="knopf" type="submit"><?= te('Alle Quittungen drucken') ?></button>
    </form>
</div>
<p class="leise"><?= te('Aufwandsentschädigung bar gegen Quittung: Quittung drucken, bei der Auszahlung unterschreiben lassen und hier als ausgezahlt vermerken. Die unterschriebenen Quittungen sind die Belege für die Buchhaltung.') ?></p>

<form method="post" action="<?= e(url("turnier/$tid/kampfgericht/abrechnung")) ?>" class="karte formular">
    <?= csrf_feld() ?>
    <h2><?= te('Sätze und Quittung') ?></h2>
    <div class="zeile">
        <label><?= te('Satz Mattenchef (€)') ?> <input name="satz_mattenchef" inputmode="decimal" maxlength="10" value="<?= e($eingabe($e['satz_mattenchef_cent'])) ?>" placeholder="0,00"></label>
        <?php if (!$e['obmann_wechsel'] || $e['satz_obmann_cent'] > 0): ?>
            <label><?= te('Satz Obmann (€)') ?> <input name="satz_obmann" inputmode="decimal" maxlength="10" value="<?= e($eingabe($e['satz_obmann_cent'])) ?>" placeholder="0,00"></label>
        <?php else: ?>
            <input type="hidden" name="satz_obmann" value="">
        <?php endif; ?>
        <label><?= te('Satz Kampfrichter (€)') ?> <input name="satz_kampfrichter" inputmode="decimal" maxlength="10" value="<?= e($eingabe($e['satz_kampfrichter_cent'])) ?>" placeholder="0,00"></label>
        <label><?= te('Kürzel der Quittungsnummern') ?> <input name="quittung_praefix" required maxlength="20" pattern="[A-Za-z0-9-]{1,20}" value="<?= e($e['quittung_praefix']) ?>"></label>
    </div>
    <label><?= te('Zahlstelle (Verein bzw. Ausrichter mit Anschrift)') ?> <textarea name="zahlstelle" rows="3" maxlength="600"><?= e($e['zahlstelle']) ?></textarea></label>
    <label><?= te('Hinweis auf der Quittung') ?> <span class="hilfe"><?= te('optional') ?></span>
        <textarea name="quittung_text" rows="3" maxlength="1000" placeholder="<?= te('z. B. Die Aufwandsentschädigung ist im Rahmen der Ehrenamtspauschale (§ 3 Nr. 26a EStG) steuerfrei; ich bestätige, dass ich sie im laufenden Jahr nicht anderweitig ausgeschöpft habe.') ?>"><?= e($e['quittung_text']) ?></textarea></label>
    <p class="hilfe"><?= te('Ob und wie die Entschädigung steuerfrei ist, klärt der Verein mit seiner Steuerberatung – die Software übernimmt nur den Text.') ?></p>
    <div><button class="knopf primaer" type="submit"><?= te('Speichern') ?></button></div>
</form>

<p><strong><?= te('Gesamt {summe}', ['summe' => $euro($summen['gesamt'])]) ?></strong>
    · <?= te('ausgezahlt {summe} ({n} Personen)', ['summe' => $euro($summen['ausgezahlt']), 'n' => $summen['anzahl_ausgezahlt']]) ?>
    · <?= te('offen {summe}', ['summe' => $euro($summen['offen'])]) ?></p>

<div class="tabelle-scroll">
<table class="tabelle">
    <thead><tr>
        <th><?= te('Name') ?></th><th><?= te('Einsatz') ?></th>
        <th><?= te('Entschädigung / Fahrtkosten (€)') ?></th>
        <th class="rechts"><?= te('Summe') ?></th><th><?= te('Quittung') ?></th><th><?= te('Auszahlung') ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($personen as $k): $pid = (int) $k['id']; $bezahlt = $k['ausgezahlt_am'] !== null; ?>
        <tr>
            <td><strong><?= e($k['nachname'] . ', ' . $k['vorname']) ?></strong><?= $k['verein'] !== '' ? '<br><span class="leise klein">' . e($k['verein']) . '</span>' : '' ?></td>
            <td><?= $k['tatami'] !== null ? e($k['tatami']) . ' · ' : '' ?><?= e(t(KampfgerichtService::FUNKTIONEN[$k['funktion']] ?? 'Kampfrichter')) ?></td>
            <td>
                <?php if ($bezahlt): ?>
                    <?= e($euro((int) $k['entschaedigung_cent'])) ?><?= (int) $k['fahrtkosten_cent'] > 0 ? ' + ' . e($euro((int) $k['fahrtkosten_cent'])) : '' ?>
                <?php else: ?>
                    <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/person/$pid/betrag")) ?>" class="zeile-knopf">
                        <?= csrf_feld() ?>
                        <input name="betrag" inputmode="decimal" maxlength="10" size="6" value="<?= $k['eigener_betrag'] ? e($eingabe((int) $k['betrag_cent'])) : '' ?>" placeholder="<?= e($eingabe((int) $k['entschaedigung_cent']) ?: '0,00') ?>" aria-label="<?= te('Eigener Betrag (leer = Satz)') ?>" title="<?= te('Eigener Betrag (leer = Satz)') ?>">
                        <input name="fahrtkosten" inputmode="decimal" maxlength="10" size="6" value="<?= e($eingabe((int) $k['fahrtkosten_cent'])) ?>" placeholder="<?= te('Fahrt') ?>" aria-label="<?= te('Fahrtkosten') ?>" title="<?= te('Fahrtkosten') ?>">
                        <button class="knopf klein" type="submit"><?= te('OK') ?></button>
                    </form>
                <?php endif; ?>
            </td>
            <td class="rechts zahl"><?= e($euro((int) $k['summe_cent'])) ?></td>
            <td>
                <?php if ((int) $k['summe_cent'] > 0): ?>
                    <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/quittungen")) ?>" class="inline">
                        <?= csrf_feld() ?>
                        <input type="hidden" name="person" value="<?= $pid ?>">
                        <button class="knopf klein" type="submit"><?= $k['quittung_nr'] !== null ? e((string) $k['quittung_nr']) : te('Quittung') ?></button>
                    </form>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($bezahlt): ?>
                    <span class="tag ok"><?= te('ausgezahlt') ?></span> <span class="klein"><?= e(datum_de(substr((string) $k['ausgezahlt_am'], 0, 10))) ?></span>
                    <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/person/$pid/auszahlung")) ?>" class="inline" data-bestaetigen="<?= te('Auszahlung zurücknehmen?') ?>">
                        <?= csrf_feld() ?><input type="hidden" name="ausgezahlt" value="0">
                        <button class="link klein" type="submit"><?= te('zurücknehmen') ?></button>
                    </form>
                <?php elseif ((int) $k['summe_cent'] > 0): ?>
                    <form method="post" action="<?= e(url("turnier/$tid/kampfgericht/person/$pid/auszahlung")) ?>" class="inline">
                        <?= csrf_feld() ?><input type="hidden" name="ausgezahlt" value="1">
                        <button class="knopf klein" type="submit"><?= te('Ausgezahlt') ?></button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$personen): ?><tr><td colspan="6" class="leise"><?= te('Noch keine Kampfrichter erfasst.') ?></td></tr><?php endif; ?>
    </tbody>
</table>
</div>
