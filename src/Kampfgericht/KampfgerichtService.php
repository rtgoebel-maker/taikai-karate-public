<?php

declare(strict_types=1);

namespace Wettkampf\Kampfgericht;

use Wettkampf\Domain\FachFehler;
use Wettkampf\Kern\Db\Database;
use Wettkampf\Kern\Protokoll;
use Wettkampf\Meldung\AnmeldungService;

/**
 * Kampfgericht eines Turniers (optional): Mattenchef, Obleute und Kampfrichter je Tatami, Soll-Besetzung, Aufwandsentschädigung
 * und Quittungen für die Barauszahlung. Obmann wahlweise fest eingeteilt oder „im Wechsel“ (die Kampfrichter übernehmen ihn reihum,
 * dann gibt es keine Funktion Obmann).
 *
 * Rechte: Hauptkampfrichter und Leitung pflegen Personen und Einteilung; Sätze, Beträge, Auszahlung und Quittungen nur die
 * Leitung (Controller). Die Daten werden online gepflegt (nicht im Turnierpaket für den Hallen-Laptop) und mit der
 * Löschfrist des Turniers pseudonymisiert (Datenschutz\Pseudonymisierung).
 */
final class KampfgerichtService
{
    public const MATTENCHEF = 'mattenchef';
    public const OBMANN = 'obmann';
    public const KAMPFRICHTER = 'kampfrichter';
    /** @var array<string, string> Funktion => Bezeichnung (übersetzbar), in der Reihenfolge der Anzeige */
    public const FUNKTIONEN = [self::MATTENCHEF => 'Mattenchef', self::OBMANN => 'Obmann', self::KAMPFRICHTER => 'Kampfrichter'];

    /** Besetzung eines neu eingerichteten Kampfgerichts: 1 Mattenchef + 6 Kampfrichter, Obmann im Wechsel. */
    private const NEU = ['soll_mattenchef' => 1, 'soll_obmann' => 0, 'soll_kampfrichter' => 6, 'obmann_wechsel' => 1];

    /** Obergrenzen gegen Tippfehler (je Tatami bzw. Betrag). */
    public const MAX_SOLL = 20;
    public const MAX_CENT = 100000;

    /** Personenfelder mit Höchstlänge (Formular). */
    private const TEXTE = ['vorname' => 100, 'nachname' => 100, 'verein' => 200, 'lizenz' => 100, 'email' => 190, 'telefon' => 50, 'anschrift' => 300, 'bemerkung' => 500];

    public function __construct(private readonly Database $db) {}

    /**
     * Einstellungen; ohne eingerichtetes Kampfgericht die Standardwerte mit aktiv = false.
     *
     * @return array{aktiv: bool, obmann_wechsel: bool, soll_mattenchef: int, soll_obmann: int, soll_kampfrichter: int, satz_mattenchef_cent: int,
     *     satz_obmann_cent: int, satz_kampfrichter_cent: int, zahlstelle: string, quittung_text: string, quittung_praefix: string,
     *     quittung_zaehler: int, funktionen: array<string, string>}
     */
    public function einstellungen(int $turnierId): array
    {
        $e = $this->db->eine('SELECT * FROM kampfgericht WHERE turnier_id = ?', [$turnierId]);
        $wechsel = (int) ($e['obmann_wechsel'] ?? self::NEU['obmann_wechsel']) === 1;
        return [
            'aktiv' => $e !== null && (int) $e['aktiv'] === 1,
            'obmann_wechsel' => $wechsel,
            'soll_mattenchef' => (int) ($e['soll_mattenchef'] ?? self::NEU['soll_mattenchef']),
            'soll_obmann' => $wechsel ? 0 : (int) ($e['soll_obmann'] ?? self::NEU['soll_obmann']),
            'soll_kampfrichter' => (int) ($e['soll_kampfrichter'] ?? self::NEU['soll_kampfrichter']),
            'satz_mattenchef_cent' => (int) ($e['satz_mattenchef_cent'] ?? 0),
            'satz_obmann_cent' => (int) ($e['satz_obmann_cent'] ?? 0),
            'satz_kampfrichter_cent' => (int) ($e['satz_kampfrichter_cent'] ?? 0),
            'zahlstelle' => (string) ($e['zahlstelle'] ?? ''),
            'quittung_text' => (string) ($e['quittung_text'] ?? ''),
            'quittung_praefix' => (string) ($e['quittung_praefix'] ?? 'KR'),
            'quittung_zaehler' => (int) ($e['quittung_zaehler'] ?? 0),
            // wählbare Funktionen: im Wechsel gibt es keinen festen Obmann
            'funktionen' => $wechsel ? array_diff_key(self::FUNKTIONEN, [self::OBMANN => true]) : self::FUNKTIONEN,
        ];
    }

    /** Kampfgericht für das Turnier ein- bzw. ausschalten (ausgeschaltet bleiben die Daten erhalten, nur der Menüpunkt fehlt). */
    public function aktivSetzen(int $turnierId, bool $aktiv): void
    {
        $this->zeileSicherstellen($turnierId);
        $this->db->update('kampfgericht', ['aktiv' => $aktiv ? 1 : 0], ['turnier_id' => $turnierId]);
        $this->protokoll($turnierId, 'kampfgericht', $turnierId, $aktiv ? 'eingeschaltet' : 'ausgeschaltet');
    }

    /**
     * Soll-Besetzung je Tatami (Hauptkampfrichter und Leitung).
     *
     * @param array<string, mixed> $daten soll_mattenchef, soll_obmann, soll_kampfrichter, obmann_wechsel
     */
    public function sollSpeichern(int $turnierId, array $daten): void
    {
        $wechsel = ($daten['obmann_wechsel'] ?? '') === '1';
        $werte = [
            'obmann_wechsel' => $wechsel ? 1 : 0,
            'soll_mattenchef' => self::anzahl($daten['soll_mattenchef'] ?? '', t('Mattenchefs je Tatami')),
            'soll_obmann' => $wechsel ? 0 : self::anzahl($daten['soll_obmann'] ?? '', t('Obleute je Tatami')),
            'soll_kampfrichter' => self::anzahl($daten['soll_kampfrichter'] ?? '', t('Kampfrichter je Tatami')),
        ];
        $this->zeileSicherstellen($turnierId);
        $this->db->update('kampfgericht', $werte, ['turnier_id' => $turnierId]);
        $this->protokoll($turnierId, 'kampfgericht', $turnierId, 'besetzung_geaendert', $werte);
    }

    /**
     * Sätze und Quittungsangaben (nur Leitung).
     *
     * @param array<string, mixed> $daten
     */
    public function abrechnungSpeichern(int $turnierId, array $daten): void
    {
        $praefix = trim(text_wert($daten['quittung_praefix'] ?? ''));
        if ($praefix === '' || !preg_match('/^[A-Za-z0-9-]{1,20}$/', $praefix)) {
            throw new FachFehler(t('Das Kürzel der Quittungsnummern darf nur Buchstaben, Ziffern und Bindestriche enthalten (höchstens 20 Zeichen).'));
        }
        $werte = [
            'satz_mattenchef_cent' => self::betrag($daten['satz_mattenchef'] ?? '', t('Satz Mattenchef')),
            'satz_obmann_cent' => self::betrag($daten['satz_obmann'] ?? '', t('Satz Obmann')),
            'satz_kampfrichter_cent' => self::betrag($daten['satz_kampfrichter'] ?? '', t('Satz Kampfrichter')),
            'zahlstelle' => self::text($daten['zahlstelle'] ?? '', 600),
            'quittung_text' => self::text($daten['quittung_text'] ?? '', 1000),
            'quittung_praefix' => $praefix,
        ];
        $this->zeileSicherstellen($turnierId);
        $this->db->update('kampfgericht', $werte, ['turnier_id' => $turnierId]);
        $this->protokoll($turnierId, 'kampfgericht', $turnierId, 'abrechnung_geaendert', [
            'satz_mattenchef_cent' => $werte['satz_mattenchef_cent'], 'satz_obmann_cent' => $werte['satz_obmann_cent'], 'satz_kampfrichter_cent' => $werte['satz_kampfrichter_cent'],
        ]);
    }

    /**
     * Alle Kampfrichter des Turniers mit Tatami und Beträgen (Satz der Funktion bzw. eigener Betrag, Fahrtkosten, Summe).
     *
     * @return list<array<string, mixed>>
     */
    public function personen(int $turnierId): array
    {
        $e = $this->einstellungen($turnierId);
        $liste = [];
        foreach ($this->db->alle(
            'SELECT k.*, t.nummer AS tatami_nummer, t.bezeichnung AS tatami FROM kampfrichter k LEFT JOIN tatami t ON t.id = k.tatami_id
              WHERE k.turnier_id = ? ORDER BY CASE WHEN t.nummer IS NULL THEN 1 ELSE 0 END, t.nummer,
                    CASE k.funktion WHEN ? THEN 0 WHEN ? THEN 1 ELSE 2 END, k.nachname, k.vorname, k.id',
            [$turnierId, self::MATTENCHEF, self::OBMANN],
        ) as $k) {
            $liste[] = $k + self::betraege($k, $e);
        }
        return $liste;
    }

    /**
     * Entschädigung, Fahrtkosten und Summe einer Person.
     *
     * @param array<string, mixed> $k Zeile kampfrichter
     * @param array{satz_mattenchef_cent: int, satz_obmann_cent: int, satz_kampfrichter_cent: int} $e
     * @return array{entschaedigung_cent: int, eigener_betrag: bool, summe_cent: int}
     */
    public static function betraege(array $k, array $e): array
    {
        $eigener = $k['betrag_cent'] !== null;
        $satz = match ($k['funktion']) {
            self::MATTENCHEF => $e['satz_mattenchef_cent'],
            self::OBMANN => $e['satz_obmann_cent'],
            default => $e['satz_kampfrichter_cent'],
        };
        $entschaedigung = $eigener ? (int) $k['betrag_cent'] : $satz;
        return ['entschaedigung_cent' => $entschaedigung, 'eigener_betrag' => $eigener, 'summe_cent' => $entschaedigung + (int) $k['fahrtkosten_cent']];
    }

    /**
     * Einteilung je Tatami mit Soll/Ist je Funktion. 'gruppen' enthält die wählbaren Funktionen und zusätzlich jede, in der
     * jemand eingeteilt ist (z. B. ein Obmann nach dem Umstellen auf „im Wechsel“).
     *
     * @return array{tatamis: list<array{id: int, nummer: int, bezeichnung: string, gruppen: array<string, list<array<string, mixed>>>, soll: array<string, int>, fehlt: int, mehr: bool}>, frei: list<array<string, mixed>>}
     */
    public function einteilung(int $turnierId): array
    {
        $e = $this->einstellungen($turnierId);
        $tatamis = [];
        foreach ($this->db->alle('SELECT id, nummer, bezeichnung FROM tatami WHERE turnier_id = ? ORDER BY nummer', [$turnierId]) as $t) {
            $tatamis[(int) $t['id']] = ['id' => (int) $t['id'], 'nummer' => (int) $t['nummer'], 'bezeichnung' => (string) $t['bezeichnung'],
                'gruppen' => array_map(static fn() => [], $e['funktionen'])];
        }
        $frei = [];
        foreach ($this->personen($turnierId) as $k) {
            $tid = $k['tatami_id'] === null ? null : (int) $k['tatami_id'];
            if ($tid === null || !isset($tatamis[$tid])) {
                $frei[] = $k;
            } else {
                $tatamis[$tid]['gruppen'][(string) $k['funktion']][] = $k;
            }
        }
        $soll = [];
        foreach (array_keys(self::FUNKTIONEN) as $f) {
            $soll[$f] = $e['soll_' . $f];
        }
        foreach ($tatamis as &$t) {
            $t['gruppen'] = array_intersect_key(array_merge(self::FUNKTIONEN, $t['gruppen']), $t['gruppen']); // feste Reihenfolge
            $t['soll'] = array_intersect_key($soll, $t['gruppen']);
            $t['fehlt'] = 0;
            $t['mehr'] = false;
            foreach ($t['gruppen'] as $f => $liste) {
                $t['fehlt'] += max(0, $soll[$f] - count($liste));
                $t['mehr'] = $t['mehr'] || count($liste) > $soll[$f];
            }
        }
        unset($t);
        return ['tatamis' => array_values($tatamis), 'frei' => $frei];
    }

    /** @return array<string, mixed> Kampfrichter des Turniers */
    public function person(int $turnierId, int $id): array
    {
        return $this->db->eine('SELECT * FROM kampfrichter WHERE id = ? AND turnier_id = ?', [$id, $turnierId])
            ?? throw new FachFehler(t('Kampfrichter nicht gefunden.'));
    }

    /**
     * Person anlegen bzw. ändern (Hauptkampfrichter und Leitung). Einsatz „tatami-ID:funktion“ oder leer (nicht eingeteilt).
     *
     * @param array<string, mixed> $daten
     */
    public function speichern(int $turnierId, array $daten, ?int $id = null): int
    {
        if ($id !== null) {
            $this->person($turnierId, $id); // fremde ID: „nicht gefunden“ vor jeder Prüfung der Eingaben
        }
        $felder = [];
        foreach (self::TEXTE as $feld => $max) {
            $felder[$feld] = self::text($daten[$feld] ?? '', $max);
        }
        if ($felder['vorname'] === '' || $felder['nachname'] === '') {
            throw new FachFehler(t('Bitte Vor- und Nachnamen angeben.'));
        }
        if ($felder['email'] !== '' && filter_var($felder['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new FachFehler(t('Die E-Mail-Adresse ist ungültig.'));
        }
        foreach (['email', 'telefon', 'anschrift', 'bemerkung'] as $optional) {
            $felder[$optional] = $felder[$optional] === '' ? null : $felder[$optional];
        }
        $felder += $this->einsatz($turnierId, text_wert($daten['einsatz'] ?? ''));

        if ($id === null) {
            $id = $this->db->insert('kampfrichter', $felder + ['turnier_id' => $turnierId, 'erstellt_am' => date('Y-m-d H:i:s')]);
            $this->protokoll($turnierId, 'kampfrichter', $id, 'angelegt', ['funktion' => $felder['funktion'], 'tatami_id' => $felder['tatami_id']]);
        } else {
            $this->db->update('kampfrichter', $felder, ['id' => $id]);
            $this->protokoll($turnierId, 'kampfrichter', $id, 'geaendert', ['funktion' => $felder['funktion'], 'tatami_id' => $felder['tatami_id']]);
        }
        $this->zeileSicherstellen($turnierId);
        return $id;
    }

    /** Nur den Einsatz (Tatami und Funktion) ändern – Einteilung auf der Übersicht. */
    public function einteilen(int $turnierId, int $id, string $einsatz): void
    {
        $this->person($turnierId, $id);
        $felder = $this->einsatz($turnierId, $einsatz);
        $this->db->update('kampfrichter', $felder, ['id' => $id]);
        $this->protokoll($turnierId, 'kampfrichter', $id, 'eingeteilt', $felder);
    }

    public function loeschen(int $turnierId, int $id): void
    {
        $k = $this->person($turnierId, $id);
        if ($k['ausgezahlt_am'] !== null) {
            throw new FachFehler(t('Die Entschädigung ist schon ausgezahlt (Quittung) – erst die Auszahlung zurücknehmen.'));
        }
        $this->db->delete('kampfrichter', ['id' => $id]);
        $this->protokoll($turnierId, 'kampfrichter', $id, 'geloescht');
    }

    /**
     * Eigenen Betrag (leer = Satz der Funktion) und Fahrtkosten setzen (nur Leitung, nicht nach der Auszahlung).
     *
     * @param array<string, mixed> $daten
     */
    public function betragSpeichern(int $turnierId, int $id, array $daten): void
    {
        $k = $this->person($turnierId, $id);
        if ($k['ausgezahlt_am'] !== null) {
            throw new FachFehler(t('Die Entschädigung ist schon ausgezahlt (Quittung) – erst die Auszahlung zurücknehmen.'));
        }
        $roh = trim(text_wert($daten['betrag'] ?? ''));
        $werte = [
            'betrag_cent' => $roh === '' ? null : self::betrag($roh, t('Entschädigung')),
            'fahrtkosten_cent' => self::betrag($daten['fahrtkosten'] ?? '', t('Fahrtkosten')),
        ];
        $this->db->update('kampfrichter', $werte, ['id' => $id]);
        $this->protokoll($turnierId, 'kampfrichter', $id, 'betrag_geaendert', $werte);
    }

    /**
     * Quittungsnummern für alle vergeben, die etwas bekommen und noch keine Nummer haben (lückenlos fortlaufend je Turnier).
     *
     * @param list<int>|null $nur nur diese Personen (null = alle)
     * @return int Anzahl neu vergebener Nummern
     */
    public function quittungsnummernVergeben(int $turnierId, ?array $nur = null): int
    {
        return $this->db->transaktion(function () use ($turnierId, $nur): int {
            $e = $this->einstellungen($turnierId);
            $zaehler = $e['quittung_zaehler'];
            $neu = 0;
            foreach ($this->personen($turnierId) as $k) {
                if ($k['quittung_nr'] !== null || $k['summe_cent'] <= 0 || ($nur !== null && !in_array((int) $k['id'], $nur, true))) {
                    continue;
                }
                $zaehler++;
                $this->db->update('kampfrichter', ['quittung_nr' => sprintf('%s-%03d', $e['quittung_praefix'], $zaehler)], ['id' => $k['id']]);
                $neu++;
            }
            if ($neu > 0) {
                $this->zeileSicherstellen($turnierId);
                $this->db->update('kampfgericht', ['quittung_zaehler' => $zaehler], ['turnier_id' => $turnierId]);
            }
            return $neu;
        });
    }

    /** Auszahlung vermerken bzw. zurücknehmen (nur Leitung). Beim Vermerken bekommt die Person ihre Quittungsnummer. */
    public function auszahlungSetzen(int $turnierId, int $id, bool $ausgezahlt, string $von): void
    {
        $k = $this->person($turnierId, $id);
        if ($ausgezahlt) {
            if ($k['ausgezahlt_am'] !== null) {
                return;
            }
            $this->quittungsnummernVergeben($turnierId, [$id]);
            if ($this->db->wert('SELECT quittung_nr FROM kampfrichter WHERE id = ?', [$id]) === null) {
                throw new FachFehler(t('Für diese Person ist kein Betrag hinterlegt – bitte erst einen Satz bzw. Betrag eintragen.'));
            }
            $this->db->update('kampfrichter', ['ausgezahlt_am' => date('Y-m-d H:i:s'), 'ausgezahlt_von' => mb_substr($von, 0, 100)], ['id' => $id]);
        } else {
            $this->db->update('kampfrichter', ['ausgezahlt_am' => null, 'ausgezahlt_von' => null], ['id' => $id]);
        }
        $this->protokoll($turnierId, 'kampfrichter', $id, $ausgezahlt ? 'ausgezahlt' : 'auszahlung_zurueckgenommen', [
            'summe_cent' => self::betraege($k, $this->einstellungen($turnierId))['summe_cent'],
        ]);
    }

    /**
     * Summen der Abrechnung.
     *
     * @param list<array<string, mixed>> $personen aus personen()
     * @return array{gesamt: int, ausgezahlt: int, offen: int, anzahl: int, anzahl_ausgezahlt: int}
     */
    public static function summen(array $personen): array
    {
        $s = ['gesamt' => 0, 'ausgezahlt' => 0, 'offen' => 0, 'anzahl' => count($personen), 'anzahl_ausgezahlt' => 0];
        foreach ($personen as $k) {
            $s['gesamt'] += (int) $k['summe_cent'];
            if ($k['ausgezahlt_am'] !== null) {
                $s['ausgezahlt'] += (int) $k['summe_cent'];
                $s['anzahl_ausgezahlt']++;
            } else {
                $s['offen'] += (int) $k['summe_cent'];
            }
        }
        return $s;
    }

    /**
     * Frühere Turniere, aus denen Kampfrichter übernommen werden können: mit Kampfrichtern, noch nicht pseudonymisiert und
     * nur solche, deren Kampfgericht das Konto sehen darf (Datenschutz: keine fremden Kontaktdaten).
     *
     * @param callable(int): bool $darf
     * @return list<array{id: int, name: string, datum: string, anzahl: int}>
     */
    public function quellen(int $turnierId, callable $darf): array
    {
        $liste = [];
        foreach ($this->db->alle(
            'SELECT t.id, t.name, t.datum, t.einstellungen, COUNT(k.id) AS anzahl FROM turnier t JOIN kampfrichter k ON k.turnier_id = t.id
              WHERE t.id <> ? GROUP BY t.id, t.name, t.datum, t.einstellungen ORDER BY t.datum DESC, t.id DESC',
            [$turnierId],
        ) as $t) {
            $ds = (json_decode((string) ($t['einstellungen'] ?? ''), true) ?: [])['datenschutz'] ?? [];
            if (!empty($ds['pseudonymisiert_am']) || !$darf((int) $t['id'])) {
                continue;
            }
            $liste[] = ['id' => (int) $t['id'], 'name' => (string) $t['name'], 'datum' => (string) $t['datum'], 'anzahl' => (int) $t['anzahl']];
        }
        return $liste;
    }

    /**
     * Personen aus einem früheren Turnier übernehmen (Stammdaten und Funktion, ohne Tatami, Beträge und Auszahlung).
     * Wer schon da ist (gleicher Vor- und Nachname), wird übersprungen.
     *
     * @param list<int> $ids Kampfrichter-IDs des Quellturniers
     * @return int Anzahl übernommener Personen
     */
    public function uebernehmen(int $turnierId, int $quelleId, array $ids): int
    {
        $vorhanden = [];
        foreach ($this->db->alle('SELECT vorname, nachname FROM kampfrichter WHERE turnier_id = ?', [$turnierId]) as $k) {
            $vorhanden[self::schluessel($k)] = true;
        }
        return $this->db->transaktion(function () use ($turnierId, $quelleId, $ids, $vorhanden): int {
            $neu = 0;
            foreach ($this->db->alle('SELECT * FROM kampfrichter WHERE turnier_id = ? ORDER BY nachname, vorname', [$quelleId]) as $k) {
                if (!in_array((int) $k['id'], $ids, true) || isset($vorhanden[self::schluessel($k)])) {
                    continue;
                }
                $vorhanden[self::schluessel($k)] = true;
                $this->db->insert('kampfrichter', [
                    'turnier_id' => $turnierId, 'tatami_id' => null, 'funktion' => $k['funktion'],
                    'vorname' => $k['vorname'], 'nachname' => $k['nachname'], 'verein' => $k['verein'], 'lizenz' => $k['lizenz'],
                    'email' => $k['email'], 'telefon' => $k['telefon'], 'anschrift' => $k['anschrift'], 'bemerkung' => null,
                    'erstellt_am' => date('Y-m-d H:i:s'),
                ]);
                $neu++;
            }
            if ($neu > 0) {
                $this->zeileSicherstellen($turnierId);
                $this->protokoll($turnierId, 'kampfgericht', $turnierId, 'uebernommen', ['quelle' => $quelleId, 'anzahl' => $neu]);
            }
            return $neu;
        });
    }

    /** @return list<array<string, mixed>> Personen eines Quellturniers zur Auswahl */
    public function quellPersonen(int $quelleId): array
    {
        return $this->db->alle('SELECT id, vorname, nachname, verein, lizenz, funktion FROM kampfrichter WHERE turnier_id = ? ORDER BY nachname, vorname', [$quelleId]);
    }

    /** @return array{tatami_id: int|null, funktion: string} */
    private function einsatz(int $turnierId, string $einsatz): array
    {
        $funktionen = implode('|', array_keys(self::FUNKTIONEN));
        if ($einsatz === '') {
            return ['tatami_id' => null, 'funktion' => self::KAMPFRICHTER];
        }
        if (preg_match('/^frei:(' . $funktionen . ')$/', $einsatz, $m)) {
            return ['tatami_id' => null, 'funktion' => $m[1]];
        }
        if (!preg_match('/^(\d+):(' . $funktionen . ')$/', $einsatz, $m)) {
            throw new FachFehler(t('Ungültige Einteilung.'));
        }
        // Tatami muss zum Turnier gehören (OWASP A01: keine fremden IDs)
        if ($this->db->wert('SELECT id FROM tatami WHERE id = ? AND turnier_id = ?', [(int) $m[1], $turnierId]) === null) {
            throw new FachFehler(t('Diese Tatami gehört nicht zum Turnier.'));
        }
        return ['tatami_id' => (int) $m[1], 'funktion' => $m[2]];
    }

    /**
     * Verlaufseintrag ohne Revision des Turniers: Das Kampfgericht betrifft weder Tablets noch Statusseite noch Hallen-Laptop.
     *
     * @param array<array-key, mixed>|null $daten
     */
    private function protokoll(int $turnierId, string $entitaet, int $id, string $aktion, ?array $daten = null): void
    {
        (new Protokoll($this->db))->eintragen($turnierId, $entitaet, $id, $aktion, $daten, false);
    }

    private function zeileSicherstellen(int $turnierId): void
    {
        if ($this->db->wert('SELECT turnier_id FROM kampfgericht WHERE turnier_id = ?', [$turnierId]) === null) {
            $this->db->insert('kampfgericht', ['turnier_id' => $turnierId, 'aktiv' => 1] + self::NEU);
        }
    }

    /** @param array<string, mixed> $k */
    private static function schluessel(array $k): string
    {
        return mb_strtolower(trim((string) $k['vorname']) . '|' . trim((string) $k['nachname']));
    }

    private static function text(mixed $wert, int $max): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/u', '', text_wert($wert)) ?? ''), 0, $max);
    }

    private static function anzahl(mixed $wert, string $feld): int
    {
        $text = trim(text_wert($wert));
        if (!ctype_digit($text) || (int) $text > self::MAX_SOLL) {
            throw new FachFehler(t('{feld}: bitte eine Zahl von 0 bis {max} angeben.', ['feld' => $feld, 'max' => self::MAX_SOLL]));
        }
        return (int) $text;
    }

    private static function betrag(mixed $wert, string $feld): int
    {
        $text = trim(text_wert($wert));
        if ($text === '') {
            return 0;
        }
        if (!preg_match('/^\d{1,4}([.,]\d{1,2})?\s*€?$/u', $text)) {
            throw new FachFehler(t('{feld}: bitte einen Betrag in Euro angeben, z. B. 25 oder 25,50.', ['feld' => $feld]));
        }
        $cent = AnmeldungService::cent($text);
        if ($cent < 0 || $cent > self::MAX_CENT) {
            throw new FachFehler(t('{feld}: bitte einen Betrag in Euro angeben, z. B. 25 oder 25,50.', ['feld' => $feld]));
        }
        return $cent;
    }
}
