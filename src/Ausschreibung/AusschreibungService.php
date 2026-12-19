<?php

declare(strict_types=1);

namespace Wettkampf\Ausschreibung;

use Wettkampf\Datenschutz\Hinweise;
use Wettkampf\Domain\FachFehler;
use Wettkampf\Domain\Graduierung;
use Wettkampf\Kern\Db\Database;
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

    public function __construct(private readonly Database $db) {}

    /**
     * Gespeicherte Einstellungen (ohne Vorschläge). texte: nur überschriebene Abschnitte.
     *
     * @param array<string, mixed> $turnier
     * @return array{titel: ?string, untertitel: ?string, farbe_titel: string, farbe_akzent: string, logos: ?list<string>, blass: int,
     *               oeffentlich: bool, gruppen: bool, gruppen_hinweis: ?string, texte: array<string, string>, aus: list<string>}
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
            'logos' => isset($e['logos']) && is_array($e['logos']) ? array_values(array_intersect(array_keys(LogoService::ARTEN), $e['logos'])) : null,
            'blass' => max(self::BLASS_MIN, min(self::BLASS_MAX, (int) ($e['blass'] ?? self::BLASS_STANDARD))),
            'oeffentlich' => !empty($e['oeffentlich']),
            'gruppen' => !array_key_exists('gruppen', $e) || !empty($e['gruppen']),
            'gruppen_hinweis' => isset($e['gruppen_hinweis']) && is_string($e['gruppen_hinweis']) ? $e['gruppen_hinweis'] : null,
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
        ];
    }

    /**
     * Alles für die Anzeige: Titel, Farben, sichtbare Abschnitte, Gruppentabellen.
     *
     * @param array<string, mixed> $turnier
     * @return array{titel: string, untertitel: string, farbe_titel: string, farbe_akzent: string, logos: list<string>, hintergrund: bool, blass: int,
     *               abschnitte: list<array{titel: string, text: string}>, nach: list<array{titel: string, text: string}>,
     *               gruppen: bool, gruppen_hinweis: string, einzel: list<array<string, string>>, mannschaft: list<array<string, string>>, exklusiv: list<string>}
     */
    public function ansicht(array $turnier, string $anmeldeLink, string $datenschutzLink): array
    {
        $e = self::einstellungen($turnier);
        $v = $this->vorschlaege($turnier, $anmeldeLink, $datenschutzLink);
        $vorhanden = (new LogoService($this->db))->vorhandene((int) $turnier['id']);
        $text = static fn(string $k): string => trim($e['texte'][$k] ?? $v[$k]);
        $abschnitte = static function (array $liste) use ($e, $text): array {
            $a = [];
            foreach ($liste as $k => $titel) {
                if (!in_array($k, $e['aus'], true) && $text($k) !== '') {
                    $a[] = ['titel' => t($titel), 'text' => $text($k)];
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
        return [
            'titel' => trim($e['titel'] ?? $v['titel']),
            'untertitel' => trim($e['untertitel'] ?? $v['untertitel']),
            'farbe_titel' => $e['farbe_titel'],
            'farbe_akzent' => $e['farbe_akzent'],
            'logos' => array_values(array_filter($e['logos'] ?? array_keys(LogoService::ARTEN), static fn(string $art) => isset($vorhanden[$art]))),
            'hintergrund' => isset($vorhanden[LogoService::AUSSCHREIBUNG]),
            'blass' => $e['blass'],
            'abschnitte' => $abschnitte(self::ABSCHNITTE),
            'nach' => $abschnitte(self::NACH_GRUPPEN),
            'gruppen' => $e['gruppen'] && $klassen !== [],
            'gruppen_hinweis' => trim($e['gruppen_hinweis'] ?? $v['gruppen_hinweis']),
            'einzel' => $einzel,
            'mannschaft' => $mannschaft,
            'exklusiv' => self::exklusiv($klassen),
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
            'logos' => array_values(array_intersect(array_keys(LogoService::ARTEN), array_map('strval', array_filter((array) ($post['logos'] ?? []), 'is_scalar')))),
            'blass' => max(self::BLASS_MIN, min(self::BLASS_MAX, (int) text_wert($post['blass'] ?? self::BLASS_STANDARD))),
            'oeffentlich' => !empty($post['oeffentlich']),
            'gruppen' => !empty($post['gruppen']),
            'gruppen_hinweis' => $eigen('gruppen_hinweis', 500),
            'texte' => $texte,
            'aus' => $aus,
        ];
        $alle = json_decode((string) ($turnier['einstellungen'] ?? ''), true) ?: [];
        $alle['ausschreibung'] = array_filter($ausschreibung, static fn($w) => $w !== null);
        $this->db->update('turnier', ['einstellungen' => json_encode($alle, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)], ['id' => (int) $turnier['id']]);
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
        $disziplin = str_starts_with((string) $k['disziplin'], 'kata')
            ? 'Kata' . (trim((string) $k['erlaubte_kata']) !== '' ? ' (' . trim((string) $k['erlaubte_kata']) . ')' : '')
            : ($form !== '' ? $form : 'Kumite');
        return [
            'code' => (string) $k['code'],
            'geschlecht' => $geschlecht,
            'alter' => $alter,
            'graduierung' => Graduierung::bereichText($k['grad_min'] === null ? null : (int) $k['grad_min'], $k['grad_max'] === null ? null : (int) $k['grad_max']),
            'disziplin' => $disziplin,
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
