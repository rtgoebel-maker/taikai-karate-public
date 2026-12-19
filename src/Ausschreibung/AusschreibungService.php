<?php

declare(strict_types=1);

namespace Wettkampf\Ausschreibung;

use Wettkampf\Datenschutz\Hinweise;
use Wettkampf\Domain\FachFehler;
use Wettkampf\Domain\Graduierung;
use Wettkampf\Kern\Db\Database;
use Wettkampf\Kern\QrCode;
use Wettkampf\Kern\Sprache;
use Wettkampf\Meldung\AnmeldungService;
use Wettkampf\Meldung\RechnungService;
use Wettkampf\Turnier\LogoService;

/**
 * Ausschreibung eines Turniers: wird aus den Turnierangaben erzeugt (Name, Datum, Ort, Halle, Meldeschluss, Startgeld,
 * Bankverbindung, Klassen als Gruppentabellen, Datenschutz-Baustein). Jeder Abschnitt kann überschrieben oder ausgeblendet
 * werden; ein nicht überschriebener Abschnitt folgt weiter den Turnierangaben. Gestaltung: Logos des Turniers, eigenes
 * Hintergrundbild (blass), Titelfarben. Gespeichert in turnier.einstellungen['ausschreibung'] (reist wie die Urkunden mit
 * dem Turnierpaket); das Hintergrundbild als Turnierbild (LogoService::AUSSCHREIBUNG).
 */
final class AusschreibungService
{
    /** Abschnitte vor den Gruppentabellen, in dieser Reihenfolge */
    public const ABSCHNITTE = [
        'veranstalter' => 'Veranstalter / Ausrichter',
        'halle' => 'Halle',
        'beginn' => 'Beginn',
        'startberechtigt' => 'Startberechtigt',
        'modus' => 'Modus',
        'startgebuehr' => 'Startgebühr',
        'meldung' => 'Meldung',
        'meldeschluss' => 'Meldeschluss',
        'preise' => 'Preise',
        'haftung' => 'Haftung',
    ];
    /** Abschnitte nach den Gruppentabellen */
    public const NACH_GRUPPEN = [
        'hinweise' => 'Hinweise',
        'datenschutz' => 'Datenschutz',
    ];
    public const MAX_TEXT = 3000;
    public const MAX_TITEL = 200;
    public const FARBE_TITEL = '#1d3c8f';
    public const FARBE_AKZENT = '#c62828';
    /** Deckkraft des Hintergrundbildes in Prozent (blass, damit der Text lesbar bleibt) */
    public const BLASS_MIN = 5;
    public const BLASS_MAX = 60;
    public const BLASS_STANDARD = 20;
    /**
     * Wählbare Schriften: gängige, frei lizenzierte Schriften (SIL Open Font License bzw. Apache 2.0, Dateien und Lizenzen unter
     * public/assets/schriften, eingebunden über schriften.css) – vom eigenen Server, keine fremden Schriftdienste.
     * Schlüssel => [Anzeigename, CSS-Schriftliste]. Nur diese festen Werte gelangen ins style-Attribut.
     */
    public const SCHRIFTEN = [
        'standard' => ['Standard (Arial/Helvetica)', 'Arial, Helvetica, sans-serif'],
        'open-sans' => ['Open Sans', "'Open Sans', Arial, sans-serif"],
        'roboto' => ['Roboto', "'Roboto', Arial, sans-serif"],
        'lato' => ['Lato', "'Lato', Arial, sans-serif"],
        'source-sans-3' => ['Source Sans 3', "'Source Sans 3', Arial, sans-serif"],
        'montserrat' => ['Montserrat', "'Montserrat', Arial, sans-serif"],
        'oswald' => ['Oswald (schmal, für Titel)', "'Oswald', 'Arial Narrow', sans-serif"],
        'merriweather' => ['Merriweather (Serifen)', "'Merriweather', Georgia, serif"],
        'roboto-slab' => ['Roboto Slab (Serifen)', "'Roboto Slab', Georgia, serif"],
    ];
    /** Gestaltungsvarianten (gleicher Inhalt, andere Anordnung): Schlüssel => [Name, Beschreibung] */
    public const LAYOUTS = [
        'klassisch' => ['Klassisch', 'Wie die übliche Vereinsausschreibung: Logos und Titel mittig, Angaben zweispaltig, schlichte Tabellen.'],
        'modern' => ['Modern', 'Farbiges Titelband über die ganze Breite, Angaben mit Trennlinien, Tabellen mit farbiger Kopfzeile.'],
        'kompakt' => ['Kompakt', 'Titel links mit Linie, kleinere Schrift und engere Abstände – passt auf weniger Seiten.'],
    ];
    /**
     * Wo ein Logo steht (je Logo wählbar, Größe = Höhe in mm, Breite folgt dem Seitenverhältnis). „im Text“: das Logo
     * steht am Rand, die Angaben fließen daneben weiter. Kopf- und Fußzeile wiederholen sich auf jeder Seite.
     */
    public const LOGO_POSITIONEN = [
        'kopf-links' => 'oben links (über dem Titel)',
        'kopf-mitte' => 'oben Mitte (über dem Titel)',
        'kopf-rechts' => 'oben rechts (über dem Titel)',
        'titel-links' => 'neben dem Titel links',
        'titel-rechts' => 'neben dem Titel rechts',
        'text-links' => 'im Text links (Text fließt daneben)',
        'text-rechts' => 'im Text rechts (Text fließt daneben)',
        'kopfzeile-links' => 'Kopfzeile links (jede Seite)',
        'kopfzeile-rechts' => 'Kopfzeile rechts (jede Seite)',
        'fusszeile-links' => 'Fußzeile links (jede Seite)',
        'fusszeile-mitte' => 'Fußzeile Mitte (jede Seite)',
        'fusszeile-rechts' => 'Fußzeile rechts (jede Seite)',
        'aus' => 'nicht zeigen',
    ];
    public const LOGO_GROESSE_MIN = 8;
    public const LOGO_GROESSE_MAX = 60;
    public const LOGO_GROESSE = 24;
    /** Kopfzeile: auf welchen Seiten (die erste Seite trägt ohnehin den Titel) */
    public const KOPFZEILEN = [
        'ab2' => 'ab Seite 2',
        'alle' => 'auf allen Seiten',
        'aus' => 'keine Kopfzeile',
    ];
    /** Wo der QR-Code zum Anmeldelink steht */
    public const QR_POSITIONEN = [
        'meldung' => 'beim Abschnitt „Meldung“',
        'kopf' => 'oben bei den Logos',
        'aus' => 'kein QR-Code',
    ];

    public function __construct(private readonly Database $db) {}

    /**
     * Gespeicherte Einstellungen (ohne Vorschläge). texte: nur überschriebene Abschnitte.
     *
     * @param array<string, mixed> $turnier
     * @return array{titel: ?string, untertitel: ?string, farbe_titel: string, farbe_akzent: string, schrift_titel: string, schrift_text: string,
     *               layout: string, qr: string, logo_layout: array<string, array{pos: string, groesse: int}>, blass: int, oeffentlich: bool,
     *               gruppen: bool, gruppen_hinweis: ?string, kata_legende: bool, kopfzeile: string, kopfzeile_text: ?string, fusszeile: bool,
     *               fusszeile_text: ?string, seitenzahl: bool, texte: array<string, string>, aus: list<string>}
     */
    public static function einstellungen(array $turnier): array
    {
        $e = (json_decode((string) ($turnier['einstellungen'] ?? ''), true) ?: [])['ausschreibung'] ?? [];
        $e = is_array($e) ? $e : [];
        $texte = [];
        foreach ((array) ($e['texte'] ?? []) as $k => $v) {
            if (isset(self::alleAbschnitte()[$k]) && is_string($v)) {
                $texte[(string) $k] = $v;
            }
        }
        return [
            'titel' => isset($e['titel']) && is_string($e['titel']) ? $e['titel'] : null,
            'untertitel' => isset($e['untertitel']) && is_string($e['untertitel']) ? $e['untertitel'] : null,
            'farbe_titel' => self::farbe($e['farbe_titel'] ?? null) ?? self::FARBE_TITEL,
            'farbe_akzent' => self::farbe($e['farbe_akzent'] ?? null) ?? self::FARBE_AKZENT,
            'schrift_titel' => self::schrift($e['schrift_titel'] ?? null),
            'schrift_text' => self::schrift($e['schrift_text'] ?? null),
            'layout' => self::auswahl($e['layout'] ?? null, self::LAYOUTS),
            'qr' => self::auswahl($e['qr'] ?? null, self::QR_POSITIONEN),
            'logo_layout' => self::logoLayout($e['logo_layout'] ?? null, $e['logos'] ?? null),
            'blass' => max(self::BLASS_MIN, min(self::BLASS_MAX, (int) ($e['blass'] ?? self::BLASS_STANDARD))),
            'oeffentlich' => !empty($e['oeffentlich']),
            'gruppen' => !array_key_exists('gruppen', $e) || !empty($e['gruppen']),
            'gruppen_hinweis' => isset($e['gruppen_hinweis']) && is_string($e['gruppen_hinweis']) ? $e['gruppen_hinweis'] : null,
            'kata_legende' => !array_key_exists('kata_legende', $e) || !empty($e['kata_legende']),
            'kopfzeile' => self::auswahl($e['kopfzeile'] ?? null, self::KOPFZEILEN),
            'kopfzeile_text' => isset($e['kopfzeile_text']) && is_string($e['kopfzeile_text']) ? $e['kopfzeile_text'] : null,
            'fusszeile' => !array_key_exists('fusszeile', $e) || !empty($e['fusszeile']),
            'fusszeile_text' => isset($e['fusszeile_text']) && is_string($e['fusszeile_text']) ? $e['fusszeile_text'] : null,
            'seitenzahl' => !array_key_exists('seitenzahl', $e) || !empty($e['seitenzahl']),
            'texte' => $texte,
            'aus' => array_values(array_intersect(array_keys(self::alleAbschnitte()), (array) ($e['aus'] ?? []))),
        ];
    }

    /** @return array<string, string> alle Abschnitte Schlüssel => Überschrift */
    public static function alleAbschnitte(): array
    {
        return self::ABSCHNITTE + self::NACH_GRUPPEN;
    }

    /**
     * Vorschläge aus den Turnierangaben – so erscheint ein nicht überschriebener Abschnitt.
     *
     * @param array<string, mixed> $turnier
     * @return array<string, string> Abschnitt (sowie 'titel', 'untertitel', 'gruppen_hinweis') => Text
     */
    public function vorschlaege(array $turnier, string $anmeldeLink, string $datenschutzLink): array
    {
        $anmeldung = (new AnmeldungService($this->db))->einstellungen($turnier);
        $rechnung = (new RechnungService($this->db))->einstellungen($turnier);
        $klassen = $this->klassen((int) $turnier['id']);
        $min = $turnier['min_graduierung'] === null ? null : (int) $turnier['min_graduierung'];

        $preise = [];
        foreach (['preis_kata' => t('Kata Einzel'), 'preis_kumite' => t('Kumite Einzel'), 'preis_kata_team' => t('Kata-Team'), 'preis_kumite_team' => t('Kumite-Team')] as $feld => $text) {
            if ($anmeldung[$feld] > 0) {
                $preise[] = $text . ': ' . Sprache::euro($anmeldung[$feld]);
            }
        }
        if ($preise !== []) {
            $preise[] = t('je Person bzw. Mannschaft und Disziplin');
        }
        $meldung = [t('Online über den Anmeldelink:'), $anmeldeLink];
        if (trim($rechnung['bank']) !== '' && $preise !== []) {
            $meldung[] = '';
            $meldung[] = t('Startgebühr bitte überweisen an:');
            $meldung[] = trim($rechnung['bank']);
        }
        if ($anmeldung['zahlung_vor_freigabe'] && $preise !== []) {
            $meldung[] = '';
            $meldung[] = t('Die Meldung wird erst nach Eingang der Startgebühr bestätigt.');
        }
        $hinweise = [];
        if (trim($anmeldung['hinweis']) !== '') {
            $hinweise[] = trim($anmeldung['hinweis']);
        }
        $hinweise[] = t('Der Ausrichter behält sich vor, Gruppen bei zu geringer Meldung zusammenzulegen.');
        // Datenschutz-Baustein ohne die erste Zeile (Überschrift steht schon am Abschnitt)
        $datenschutz = explode("\n", (new Hinweise($this->db))->ausschreibung($turnier, $datenschutzLink));
        array_shift($datenschutz);
        $ort = trim((string) ($turnier['ort'] ?? ''));
        $gespeichert = self::einstellungen($turnier);
        $absender = explode("\n", trim($rechnung['absender']));

        return [
            'titel' => (string) $turnier['name'],
            'untertitel' => $ort !== ''
                ? t('am {datum} in {ort}', ['datum' => datum_de((string) $turnier['datum']), 'ort' => $ort])
                : t('am {datum}', ['datum' => datum_de((string) $turnier['datum'])]),
            'veranstalter' => trim($rechnung['absender']),
            'halle' => implode("\n", array_filter([trim((string) ($turnier['halle'] ?? '')), $ort], static fn(string $z) => $z !== '')),
            'beginn' => '',
            'startberechtigt' => $min === null ? '' : t('Karateka {bereich}', ['bereich' => Graduierung::bereichText($min, null)]),
            'modus' => $this->modusText($klassen),
            'startgebuehr' => implode("\n", $preise),
            'meldung' => implode("\n", $meldung),
            'meldeschluss' => $turnier['meldeschluss'] ? datum_de((string) $turnier['meldeschluss']) : '',
            'preise' => t('Medaillen und Urkunden'),
            'haftung' => t('Der Veranstalter und der Ausrichter lehnen eine Haftung jeder Art ab.'),
            'hinweise' => implode("\n\n", $hinweise),
            'datenschutz' => implode("\n", $datenschutz),
            'gruppen_hinweis' => $min === null ? '' : t('Es werden nur Meldungen {bereich} angenommen.', ['bereich' => Graduierung::bereichText($min, null)]),
            'kopfzeile_text' => trim($gespeichert['titel'] ?? (string) $turnier['name']) . ' · ' . datum_de((string) $turnier['datum']),
            'fusszeile_text' => trim($absender[0]),
        ];
    }

    /**
     * Alles für die Anzeige: Titel, Farben, sichtbare Abschnitte, Gruppentabellen, QR-Code zum Anmeldelink.
     * Der QR-Code braucht eine vollständige Adresse (öffentliche Adresse in der Konfiguration); mit einem relativen Link entfällt er.
     *
     * @param array<string, mixed> $turnier
     * @return array{titel: string, untertitel: string, farbe_titel: string, farbe_akzent: string, schrift_titel: string, schrift_text: string,
     *               layout: string, qr: string, qr_svg: string, anmeldelink: string, logos: array<string, list<array{art: string, groesse: int}>>,
     *               hintergrund: bool, blass: int, kopfzeile: string, kopfzeile_text: string, fusszeile_text: string, seitenzahl: bool,
     *               abschnitte: list<array{schluessel: string, titel: string, text: string}>, nach: list<array{schluessel: string, titel: string, text: string}>,
     *               gruppen: bool, gruppen_hinweis: string, einzel: list<array<string, string>>, mannschaft: list<array<string, string>>, exklusiv: list<string>,
     *               kata_listen: list<string>}
     */
    public function ansicht(array $turnier, string $anmeldeLink, string $datenschutzLink, bool $ohneHintergrund = false): array
    {
        $e = self::einstellungen($turnier);
        $v = $this->vorschlaege($turnier, $anmeldeLink, $datenschutzLink);
        $vorhanden = (new LogoService($this->db))->vorhandene((int) $turnier['id']);
        $text = static fn(string $k): string => trim($e['texte'][$k] ?? $v[$k]);
        $abschnitte = static function (array $liste) use ($e, $text): array {
            $a = [];
            foreach ($liste as $k => $titel) {
                if (!in_array($k, $e['aus'], true) && $text($k) !== '') {
                    $a[] = ['schluessel' => $k, 'titel' => t($titel), 'text' => $text($k)];
                }
            }
            return $a;
        };
        $klassen = $this->klassen((int) $turnier['id']);
        $einzel = $mannschaft = [];
        foreach ($klassen as $k) {
            $zeile = self::zeile($k);
            if (str_ends_with((string) $k['disziplin'], '_team')) {
                $mannschaft[] = $zeile;
            } else {
                $einzel[] = $zeile;
            }
        }
        // Kata-Listen als Legende: jede Liste einmal unter den Tabellen, in der Zeile nur „Kata (Liste n)“
        $kataListen = [];
        if ($e['kata_legende']) {
            $nummern = static function (array $zeilen) use (&$kataListen): array {
                foreach ($zeilen as $i => $z) {
                    if ($z['kata'] !== '') {
                        $n = array_search($z['kata'], $kataListen, true);
                        if ($n === false) {
                            $kataListen[] = $z['kata'];
                            $n = count($kataListen) - 1;
                        }
                        $zeilen[$i]['disziplin'] = t('Kata (Liste {n})', ['n' => $n + 1]);
                    }
                }
                return $zeilen;
            };
            $einzel = $nummern($einzel);
            $mannschaft = $nummern($mannschaft);
        }
        $abschnitteVor = $abschnitte(self::ABSCHNITTE);
        // Logos je Platz (nur hochgeladene); Logos in der Kopfzeile zeigen sie auch, wenn „keine Kopfzeile“ gewählt ist
        $logos = [];
        foreach ($e['logo_layout'] as $art => $l) {
            if ($l['pos'] !== 'aus' && isset($vorhanden[$art])) {
                $logos[$l['pos']][] = ['art' => $art, 'groesse' => $l['groesse']];
            }
        }
        $kopfzeile = $e['kopfzeile'] === 'aus' && (isset($logos['kopfzeile-links']) || isset($logos['kopfzeile-rechts'])) ? 'alle' : $e['kopfzeile'];
        $qr = self::istAbsolut($anmeldeLink) ? $e['qr'] : 'aus';
        // Abschnitt „Meldung“ ausgeblendet oder leer: QR-Code oben zeigen
        if ($qr === 'meldung' && !in_array('meldung', array_column($abschnitteVor, 'schluessel'), true)) {
            $qr = 'kopf';
        }
        return [
            'titel' => trim($e['titel'] ?? $v['titel']),
            'untertitel' => trim($e['untertitel'] ?? $v['untertitel']),
            'farbe_titel' => $e['farbe_titel'],
            'farbe_akzent' => $e['farbe_akzent'],
            'schrift_titel' => self::SCHRIFTEN[$e['schrift_titel']][1],
            'schrift_text' => self::SCHRIFTEN[$e['schrift_text']][1],
            'layout' => $e['layout'],
            'qr' => $qr,
            'qr_svg' => $qr === 'aus' ? '' : QrCode::svg($anmeldeLink),
            'anmeldelink' => $anmeldeLink,
            'logos' => $logos,
            'kopfzeile' => $kopfzeile,
            'kopfzeile_text' => $e['kopfzeile'] === 'aus' ? '' : trim($e['kopfzeile_text'] ?? $v['kopfzeile_text']),
            'fusszeile_text' => $e['fusszeile'] ? trim($e['fusszeile_text'] ?? $v['fusszeile_text']) : '',
            'seitenzahl' => $e['seitenzahl'],
            'hintergrund' => !$ohneHintergrund && isset($vorhanden[LogoService::AUSSCHREIBUNG]),
            'blass' => $e['blass'],
            'abschnitte' => $abschnitteVor,
            'nach' => $abschnitte(self::NACH_GRUPPEN),
            'gruppen' => $e['gruppen'] && $klassen !== [],
            'gruppen_hinweis' => trim($e['gruppen_hinweis'] ?? $v['gruppen_hinweis']),
            'einzel' => $einzel,
            'mannschaft' => $mannschaft,
            'exklusiv' => self::exklusiv($klassen),
            'kata_listen' => $kataListen,
        ];
    }

    /**
     * Speichert die Angaben aus dem Formular. Ein Text, der dem Vorschlag entspricht, wird nicht gespeichert (der Abschnitt
     * folgt dann weiter den Turnierangaben); 'zuruecksetzen[]' verwirft eine Überschreibung.
     *
     * @param array<string, mixed> $turnier
     * @param array<string, mixed> $post
     */
    public function speichern(array $turnier, array $post, string $anmeldeLink, string $datenschutzLink): void
    {
        $this->db->update('turnier', ['einstellungen' => $this->mitEingabe($turnier, $post, $anmeldeLink, $datenschutzLink)['einstellungen']], ['id' => (int) $turnier['id']]);
    }

    /**
     * Das Turnier mit den Angaben aus dem Formular, ohne zu speichern (Live-Vorschau beim Bearbeiten).
     *
     * @param array<string, mixed> $turnier
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function mitEingabe(array $turnier, array $post, string $anmeldeLink, string $datenschutzLink): array
    {
        $v = $this->vorschlaege($turnier, $anmeldeLink, $datenschutzLink);
        $zurueck = array_map('strval', array_filter((array) ($post['zuruecksetzen'] ?? []), 'is_scalar'));
        $eingabe = (array) ($post['text'] ?? []);
        $texte = [];
        foreach (array_keys(self::alleAbschnitte()) as $k) {
            if (in_array($k, $zurueck, true) || !isset($eingabe[$k])) {
                continue;
            }
            $wert = self::normalisieren(text_wert($eingabe[$k]));
            if (mb_strlen($wert) > self::MAX_TEXT) {
                throw new FachFehler(t('{abschnitt}: Text ist zu lang (höchstens {n} Zeichen).', ['abschnitt' => t(self::alleAbschnitte()[$k]), 'n' => self::MAX_TEXT]));
            }
            if ($wert !== self::normalisieren($v[$k])) {
                $texte[$k] = $wert;
            }
        }
        $eigen = static function (string $feld, int $max) use ($post, $v, $zurueck): ?string {
            $wert = self::normalisieren(text_wert($post[$feld] ?? ''));
            if (in_array($feld, $zurueck, true) || $wert === self::normalisieren($v[$feld])) {
                return null;
            }
            return mb_substr($wert, 0, $max);
        };
        $farbeTitel = self::farbe($post['farbe_titel'] ?? null);
        $farbeAkzent = self::farbe($post['farbe_akzent'] ?? null);
        if ($farbeTitel === null || $farbeAkzent === null) {
            throw new FachFehler(t('Bitte gültige Farben wählen.'));
        }
        $aus = array_values(array_diff(array_keys(self::alleAbschnitte()), array_map('strval', array_filter((array) ($post['an'] ?? []), 'is_scalar'))));
        $ausschreibung = [
            'titel' => $eigen('titel', self::MAX_TITEL),
            'untertitel' => $eigen('untertitel', self::MAX_TITEL),
            'farbe_titel' => $farbeTitel,
            'farbe_akzent' => $farbeAkzent,
            'schrift_titel' => self::schrift($post['schrift_titel'] ?? null),
            'schrift_text' => self::schrift($post['schrift_text'] ?? null),
            'layout' => self::auswahl($post['layout'] ?? null, self::LAYOUTS),
            'qr' => self::auswahl($post['qr'] ?? null, self::QR_POSITIONEN),
            'logo_layout' => self::logoLayout($post['logo'] ?? null, null),
            'blass' => max(self::BLASS_MIN, min(self::BLASS_MAX, (int) text_wert($post['blass'] ?? self::BLASS_STANDARD))),
            'oeffentlich' => !empty($post['oeffentlich']),
            'gruppen' => !empty($post['gruppen']),
            'gruppen_hinweis' => $eigen('gruppen_hinweis', 500),
            'kata_legende' => !empty($post['kata_legende']),
            'kopfzeile' => self::auswahl($post['kopfzeile'] ?? null, self::KOPFZEILEN),
            'kopfzeile_text' => $eigen('kopfzeile_text', self::MAX_TITEL),
            'fusszeile' => !empty($post['fusszeile']),
            'fusszeile_text' => $eigen('fusszeile_text', self::MAX_TITEL),
            'seitenzahl' => !empty($post['seitenzahl']),
            'texte' => $texte,
            'aus' => $aus,
        ];
        $alle = json_decode((string) ($turnier['einstellungen'] ?? ''), true) ?: [];
        $alle['ausschreibung'] = array_filter($ausschreibung, static fn($w) => $w !== null);
        $turnier['einstellungen'] = json_encode($alle, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        return $turnier;
    }

    /** Schlüssel einer wählbaren Schrift, sonst 'standard'. */
    public static function schrift(mixed $wert): string
    {
        $w = text_wert($wert);
        return isset(self::SCHRIFTEN[$w]) ? $w : 'standard';
    }

    /**
     * Schlüssel aus einer festen Liste, sonst der erste (Standard).
     *
     * @param array<string, mixed> $liste
     */
    public static function auswahl(mixed $wert, array $liste): string
    {
        $w = text_wert($wert);
        return isset($liste[$w]) ? $w : (string) array_key_first($liste);
    }

    /**
     * Lage und Größe je Logo, geprüft und mit dem Standard ergänzt (alle oben Mitte, 24 mm). Ältere Einstellungen mit einer
     * reinen Auswahl ('logos' => [...]): nicht gewählte Logos werden nicht gezeigt.
     *
     * @return array<string, array{pos: string, groesse: int}>
     */
    public static function logoLayout(mixed $werte, mixed $alteAuswahl): array
    {
        $werte = is_array($werte) ? $werte : null;
        $layout = [];
        foreach (array_keys(LogoService::ARTEN) as $art) {
            $w = is_array($werte[$art] ?? null) ? $werte[$art] : [];
            $pos = is_string($w['pos'] ?? null) && isset(self::LOGO_POSITIONEN[$w['pos']]) ? $w['pos'] : 'kopf-mitte';
            if ($werte === null && is_array($alteAuswahl) && !in_array($art, $alteAuswahl, true)) {
                $pos = 'aus';
            }
            $groesse = is_numeric($w['groesse'] ?? null) ? (int) $w['groesse'] : self::LOGO_GROESSE;
            $layout[$art] = ['pos' => $pos, 'groesse' => max(self::LOGO_GROESSE_MIN, min(self::LOGO_GROESSE_MAX, $groesse))];
        }
        return $layout;
    }

    /** Vollständige http(s)-Adresse (nur dann taugt sie für einen QR-Code auf Papier). */
    public static function istAbsolut(string $link): bool
    {
        return preg_match('#^https?://[^/\s]+#i', $link) === 1;
    }

    /** Hex-Farbe #rrggbb (klein), sonst null – wird ungeprüft in style-Attribute geschrieben, daher streng. */
    public static function farbe(mixed $wert): ?string
    {
        $w = strtolower(trim(text_wert($wert)));
        return preg_match('/^#[0-9a-f]{6}$/', $w) ? $w : null;
    }

    private static function normalisieren(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    /** @return list<array<string, mixed>> */
    private function klassen(int $turnierId): array
    {
        return $this->db->alle(
            'SELECT code, disziplin, kumite_form, geschlecht, alter_min, alter_max, grad_min, grad_max, erlaubte_kata, exklusiv_gruppe,
                    modus, wertung, wertung_finale
               FROM klasse WHERE turnier_id = ? ORDER BY sortierung, code, id',
            [$turnierId],
        );
    }

    /**
     * Zeile der Gruppentabelle.
     *
     * @param array<string, mixed> $k
     * @return array<string, string>
     */
    private static function zeile(array $k): array
    {
        $von = $k['alter_min'] === null ? null : (int) $k['alter_min'];
        $bis = $k['alter_max'] === null ? null : (int) $k['alter_max'];
        $erwachsen = $von !== null ? $von >= 18 : $bis === null;
        $geschlecht = match ((string) $k['geschlecht']) {
            'w' => $erwachsen ? t('Damen') : t('Mädchen'),
            'm' => $erwachsen ? t('Herren') : t('Jungen'),
            default => t('gemischt'),
        };
        $alter = match (true) {
            $von === null && $bis === null => t('alle'),
            $bis === null => t('ab {von} Jahre', ['von' => $von]),
            $von === null => t('bis {bis} Jahre', ['bis' => $bis]),
            $von === $bis => t('{von} Jahre', ['von' => $von]),
            default => t('{von} – {bis} Jahre', ['von' => $von, 'bis' => $bis]),
        };
        $form = kumite_form_text($k['kumite_form'] === null ? null : (string) $k['kumite_form']);
        $kata = str_starts_with((string) $k['disziplin'], 'kata') ? trim((string) $k['erlaubte_kata']) : '';
        $disziplin = str_starts_with((string) $k['disziplin'], 'kata')
            ? 'Kata' . ($kata !== '' ? " ($kata)" : '')
            : ($form !== '' ? $form : 'Kumite');
        return [
            'code' => (string) $k['code'],
            'geschlecht' => $geschlecht,
            'alter' => $alter,
            'graduierung' => Graduierung::bereichText($k['grad_min'] === null ? null : (int) $k['grad_min'], $k['grad_max'] === null ? null : (int) $k['grad_max']),
            'disziplin' => $disziplin,
            'kata' => $kata,
        ];
    }

    /**
     * Hinweise zu sich ausschließenden Gruppen (exklusiv_gruppe), z. B. „Je Teilnehmer nur eine Meldung in D2A oder D2B.“
     *
     * @param list<array<string, mixed>> $klassen
     * @return list<string>
     */
    private static function exklusiv(array $klassen): array
    {
        $gruppen = [];
        foreach ($klassen as $k) {
            $g = trim((string) ($k['exklusiv_gruppe'] ?? ''));
            if ($g !== '') {
                $gruppen[$g][] = (string) $k['code'];
            }
        }
        $hinweise = [];
        foreach ($gruppen as $codes) {
            if (count($codes) > 1) {
                $hinweise[] = t('Je Teilnehmer nur eine Meldung in {gruppen}.', ['gruppen' => implode(' ' . t('oder') . ' ', $codes)]);
            }
        }
        return $hinweise;
    }

    /**
     * Modus je Disziplin aus den Klassen, z. B. „Kata Einzel: Punkte-Vorrunde – Wertung: Punkte, Finale: Flaggen“.
     *
     * @param list<array<string, mixed>> $klassen
     */
    private function modusText(array $klassen): string
    {
        $modi = ['auto' => t('K.-o.'), 'pools' => t('Pools + Finalrunde'), 'punkte' => t('Punkte-Vorrunde'), 'jgj' => t('Jeder gegen jeden')];
        $zeilen = [];
        foreach ($klassen as $k) {
            $d = (string) $k['disziplin'];
            $art = $d === 'kumite' && $k['kumite_form'] !== null ? kumite_form_text((string) $k['kumite_form']) : disziplin_text($d);
            $text = ($modi[(string) $k['modus']] ?? (string) $k['modus']) . ' – ' . t('Wertung: {wertung}', ['wertung' => wertung_text((string) $k['wertung'])]);
            if ($k['wertung_finale'] !== null && $k['wertung_finale'] !== '' && $k['wertung_finale'] !== $k['wertung']) {
                $text .= ', ' . t('Finale: {wertung}', ['wertung' => wertung_text((string) $k['wertung_finale'])]);
            }
            $zeilen[$art][$text] = true;
        }
        $aus = [];
        foreach ($zeilen as $art => $texte) {
            $aus[] = $art . ': ' . implode('; ', array_keys($texte));
        }
        return implode("\n", $aus);
    }
}
