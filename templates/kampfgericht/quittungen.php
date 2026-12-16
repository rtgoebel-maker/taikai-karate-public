<?php
/**
 * Quittungen über die Aufwandsentschädigung (A4, je Person ein Blatt; Unterschrift der empfangenden Person bei Barauszahlung).
 *
 * @var array<string, mixed> $turnier
 * @var array{zahlstelle: string, quittung_text: string} $einstellungen
 * @var list<array<string, mixed>> $personen nur mit Quittungsnummer
 */
use Wettkampf\Kampfgericht\KampfgerichtService;
use Wettkampf\Kern\Sprache;
use Wettkampf\Meldung\RechnungService;

$this->layout('druck/layout', [
    'titel' => count($personen) === 1 ? t('Quittung {nr}', ['nr' => (string) $personen[0]['quittung_nr']]) : t('Quittungen Kampfgericht'),
    'turnier' => $turnier,
    'zusatz' => '<a href="' . e(url("turnier/{$turnier['id']}/kampfgericht/abrechnung")) . '">' . te('Zur Abrechnung') . '</a>',
]);
$e = $einstellungen;
$euro = static fn(int $cent): string => Sprache::euro($cent);
?>
<?php if (!$personen): ?>
    <div class="blatt"><p><?= te('Keine Quittungen – für niemanden ist ein Betrag hinterlegt.') ?></p></div>
<?php endif; ?>
<?php foreach ($personen as $k): ?>
    <?php $worte = sprache() === 'de' ? RechnungService::inWorten((int) $k['summe_cent']) : ''; ?>
    <div class="blatt rechnung quittung">
        <div class="r-kopf">
            <div class="r-absender"><?= nl2br(e($e['zahlstelle'] !== '' ? $e['zahlstelle'] : t('Zahlstelle bitte unter Abrechnung eintragen'))) ?></div>
        </div>
        <h1 class="r-titel"><?= te('Quittung über eine Aufwandsentschädigung') ?></h1>
        <table class="r-daten q-daten">
            <tr><th><?= te('Quittungs-Nr.') ?></th><td><?= e((string) $k['quittung_nr']) ?></td></tr>
            <tr><th><?= te('Veranstaltung') ?></th><td><?= e($turnier['name']) ?>, <?= e(datum_de($turnier['datum'])) ?><?= $turnier['ort'] ? ', ' . e($turnier['ort']) : '' ?></td></tr>
            <tr><th><?= te('Tätigkeit') ?></th><td><?= e(t(KampfgerichtService::FUNKTIONEN[$k['funktion']] ?? 'Kampfrichter')) ?><?= $k['tatami'] !== null ? ' · ' . e($k['tatami']) : '' ?></td></tr>
        </table>

        <table class="q-felder">
            <tr><th><?= te('Empfänger') ?></th><td><strong><?= e($k['vorname'] . ' ' . $k['nachname']) ?></strong><?= $k['verein'] !== '' ? ' · ' . e($k['verein']) : '' ?></td></tr>
            <tr><th><?= te('Anschrift') ?></th><td><?= $k['anschrift'] !== null && $k['anschrift'] !== '' ? e($k['anschrift']) : '<span class="q-linie"></span>' ?></td></tr>
        </table>
        <table>
            <thead><tr><th><?= te('Posten') ?></th><th class="rechts"><?= te('Betrag') ?></th></tr></thead>
            <tbody>
                <tr><td><?= te('Aufwandsentschädigung als {funktion}', ['funktion' => t(KampfgerichtService::FUNKTIONEN[$k['funktion']] ?? 'Kampfrichter')]) ?></td><td class="rechts zahl"><?= e($euro((int) $k['entschaedigung_cent'])) ?></td></tr>
                <?php if ((int) $k['fahrtkosten_cent'] > 0): ?>
                    <tr><td><?= te('Fahrtkosten') ?></td><td class="rechts zahl"><?= e($euro((int) $k['fahrtkosten_cent'])) ?></td></tr>
                <?php endif; ?>
            </tbody>
            <tfoot><tr><th><?= te('Summe') ?></th><th class="rechts zahl"><?= e($euro((int) $k['summe_cent'])) ?></th></tr></tfoot>
        </table>
        <div class="q-betrag">
            <div><span class="klein"><?= te('Betrag') ?></span><strong><?= e($euro((int) $k['summe_cent'])) ?></strong></div>
            <?php if ($worte !== ''): ?><div class="q-worte"><?= te('in Worten: {worte}', ['worte' => $worte]) ?></div><?php endif; ?>
        </div>
        <p><?= te('Den oben genannten Betrag habe ich bar erhalten.') ?></p>
        <?php if ($e['quittung_text'] !== ''): ?><p><?= nl2br(e($e['quittung_text'])) ?></p><?php endif; ?>

        <div class="q-unterschrift">
            <div><span class="q-linie"></span><span class="klein"><?= te('Ort, Datum') ?></span></div>
            <div><span class="q-linie"></span><span class="klein"><?= te('Unterschrift Empfänger') ?></span></div>
        </div>
        <div class="q-unterschrift">
            <div></div>
            <div><span class="q-linie"></span><span class="klein"><?= te('Ausgezahlt – Unterschrift (Kassenwart bzw. Wettkampfleitung)') ?></span></div>
        </div>
    </div>
<?php endforeach; ?>
