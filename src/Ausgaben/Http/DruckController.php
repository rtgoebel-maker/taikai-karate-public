<?php

declare(strict_types=1);

namespace Wettkampf\Ausgaben\Http;

use Wettkampf\Ausgaben\Teilnehmerurkunden;
use Wettkampf\Ausgaben\UrkundenLayout;
use Wettkampf\Domain\FachFehler;
use Wettkampf\Durchfuehrung\KlassenAnsicht;
use Wettkampf\Turnier\LogoService;
use Wettkampf\Kern\Http\NichtGefunden;
use Wettkampf\Kern\Http\Request;
use Wettkampf\Kern\Http\Response;
use Wettkampf\Kern\Http\Controller;

/**
 * Druckausgaben (A4, Print-CSS): Bäume, Kampflisten, Ergebnis- und Siegerlisten.
 */
final class DruckController extends Controller
{
    public function center(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $tatamis = $this->db->alle(
            'SELECT t.*, (SELECT COUNT(*) FROM phase p WHERE p.tatami_id = t.id) AS phasen FROM tatami t WHERE t.turnier_id = ? ORDER BY t.nummer',
            [$id],
        );
        $klassen = $this->db->alle(
            "SELECT id, code, bezeichnung, status FROM klasse WHERE turnier_id = ? AND status NOT IN ('offen', 'zusammengelegt') ORDER BY sortierung, code",
            [$id],
        );
        $vereine = $this->db->alle(
            'SELECT DISTINCT v.id, v.name FROM teilnahme t JOIN athlet a ON a.id = t.athlet_id JOIN verein v ON v.id = a.verein_id WHERE t.turnier_id = ? ORDER BY v.name',
            [$id],
        );
        return $this->seite('druck/center', compact('turnier', 'tatamis', 'klassen', 'vereine') + ['aktiv' => 'druck']);
    }

    /** Urkunden gestalten: Texte, Logos (Lage, Größe), Unterschriften, Hintergrund – mit mitlaufender Vorschau. */
    public function urkundenGestalten(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        return $this->seite('druck/urkunden_gestalten', [
            'turnier' => $turnier,
            'urkunde' => $this->urkundenEinstellungen($turnier),
            'logos' => (new LogoService($this->db))->vorhandene($id),
            'bestaetigt' => (int) $this->db->wert("SELECT COUNT(*) FROM klasse WHERE turnier_id = ? AND status = 'bestaetigt'", [$id]),
            'aktiv' => 'druck',
        ]);
    }

    /** Turnierbaum / Pool-Listen einer Klasse. */
    public function klasse(Request $request, int $id, int $klasseid): Response
    {
        $turnier = $this->turnier($id);
        $ansicht = (new KlassenAnsicht($this->db))->laden($klasseid);
        if ((int) $ansicht['klasse']['turnier_id'] !== $id) {
            throw new NichtGefunden(t('Klasse nicht gefunden.'));
        }
        return $this->druck('druck/baeume', t('Turnierbaum {code}', ['code' => $ansicht['klasse']['code']]), $turnier, ['klassen' => [$ansicht]]);
    }

    /** Bäume aller (oder ausgewählter) ausgeloster Klassen. */
    public function baeume(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $ids = array_map('intval', (array) $request->get('klassen', []));
        if ($ids === []) {
            $ids = array_map('intval', $this->db->spalte(
                "SELECT id FROM klasse WHERE turnier_id = ? AND status NOT IN ('offen', 'zusammengelegt') ORDER BY sortierung, code",
                [$id],
            ));
        }
        $ansicht = new KlassenAnsicht($this->db);
        $klassen = [];
        foreach ($ids as $kid) {
            $k = $ansicht->laden($kid);
            if ((int) $k['klasse']['turnier_id'] === $id) {
                $klassen[] = $k;
            }
        }
        return $this->druck('druck/baeume', t('Turnierbäume'), $turnier, ['klassen' => $klassen]);
    }

    /**
     * Notfall-Satz: je ausgeloster Klasse Turnierbaum/Pool-Liste und Kampfliste aller
     * Kämpfe, mit Feld für die Tatami (von Hand) – Backup bei Technikausfall.
     */
    public function notfall(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $saetze = [];
        foreach ($this->ausgewaehlteKlassen($request, $id) as $k) {
            $bloecke = [];
            foreach ($k['phasen'] as $phase) {
                $phase['begegnungen'] = array_values(array_filter($phase['begegnungen'], static fn($b) => $b['status'] !== 'freilos'));
                $bloecke[] = ['klasse' => $k['klasse'], 'phase' => $phase];
            }
            $saetze[] = ['k' => $k, 'bloecke' => $bloecke];
        }
        return $this->druck('druck/notfall', t('Notfall-Satz ({n} Klassen)', ['n' => count($saetze)]), $turnier, ['saetze' => $saetze]);
    }

    /** Aushang: Bäume und Pool-Listen groß, je Klasse ein Blatt – ersetzt die Statusseite. */
    public function aushang(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $format = $request->get('format') === 'a3' ? 'a3' : 'a4';
        return $this->druck('druck/baeume', t('Aushang'), $turnier, ['klassen' => $this->ausgewaehlteKlassen($request, $id), 'aushang' => $format]);
    }

    /** @return list<array<string, mixed>> Lesemodelle der gewählten (sonst aller ausgelosten) Klassen */
    private function ausgewaehlteKlassen(Request $request, int $id): array
    {
        $ids = array_map('intval', (array) $request->get('klassen', []));
        if ($ids === []) {
            $ids = array_map('intval', $this->db->spalte(
                "SELECT id FROM klasse WHERE turnier_id = ? AND status NOT IN ('offen', 'zusammengelegt') ORDER BY sortierung, code",
                [$id],
            ));
        }
        $ansicht = new KlassenAnsicht($this->db);
        $klassen = [];
        foreach ($ids as $kid) {
            $k = $ansicht->laden($kid);
            if ((int) $k['klasse']['turnier_id'] === $id && $k['klasse']['status'] !== 'offen') {
                $klassen[] = $k;
            }
        }
        return $klassen;
    }

    /** Kampfliste für die Tischbesatzung einer Tatami. */
    public function kampfliste(Request $request, int $id, int $tatamiid): Response
    {
        $turnier = $this->turnier($id);
        $tatami = $this->datensatz('tatami', $tatamiid, $id);
        $nurOffen = $request->get('offen') === '1';
        $ansicht = new KlassenAnsicht($this->db);
        $cache = [];
        $bloecke = [];
        foreach ($this->db->alle('SELECT * FROM phase WHERE tatami_id = ? ORDER BY reihenfolge, id', [$tatamiid]) as $p) {
            $kid = (int) $p['klasse_id'];
            $cache[$kid] ??= $ansicht->laden($kid);
            foreach ($cache[$kid]['phasen'] as $phase) {
                if ((int) $phase['id'] !== (int) $p['id']) {
                    continue;
                }
                $phase['begegnungen'] = array_values(array_filter(
                    $phase['begegnungen'],
                    static fn($b) => $b['status'] !== 'freilos' && (!$nurOffen || $b['status'] !== 'beendet'),
                ));
                $phase['auftritte'] = array_values(array_filter(
                    $phase['auftritte'],
                    static fn($a) => !$nurOffen || $a['status'] !== 'beendet',
                ));
                if ($phase['begegnungen'] || $phase['auftritte'] || $phase['status'] === 'wartet') {
                    $bloecke[] = ['klasse' => $cache[$kid]['klasse'], 'phase' => $phase];
                }
            }
        }
        return $this->druck('druck/kampfliste', t('Kampfliste {tatami}', ['tatami' => $tatami['bezeichnung']]), $turnier, ['tatami' => $tatami, 'bloecke' => $bloecke]);
    }

    public function ergebnisse(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $ansicht = new KlassenAnsicht($this->db);
        $klassen = array_map(
            static fn($kid) => $ansicht->laden((int) $kid),
            $this->db->spalte("SELECT id FROM klasse WHERE turnier_id = ? AND status IN ('laeuft', 'beendet', 'bestaetigt') ORDER BY sortierung, code", [$id]),
        );
        return $this->druck('druck/ergebnisse', t('Ergebnisliste'), $turnier, ['klassen' => $klassen]);
    }

    public function siegerliste(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $alle = $request->get('alle') === '1';
        $ansicht = new KlassenAnsicht($this->db);
        $klassen = [];
        foreach ($this->db->alle(
            "SELECT * FROM klasse WHERE turnier_id = ? AND status IN ('beendet', 'bestaetigt') ORDER BY sortierung, code",
            [$id],
        ) as $k) {
            if (!$alle && $k['status'] !== 'bestaetigt') {
                continue;
            }
            $k['platzierungen'] = array_map(
                static fn($p) => $p + $ansicht->person((int) $p['start_id']),
                $this->db->alle('SELECT * FROM platzierung WHERE klasse_id = ? ORDER BY platz', [$k['id']]),
            );
            $klassen[] = $k;
        }
        return $this->druck('druck/siegerliste', t('Siegerliste'), $turnier, ['klassen' => $klassen, 'alle' => $alle]);
    }

    /**
     * Urkunden für bestätigte Platzierungen – eine Seite je Platz, bei Teams je
     * Mitglied. ?klasse=ID für eine Klasse (sonst alle bestätigten), ?vordruck=1
     * nur Text für vorgedrucktes Urkundenpapier.
     */
    public function urkunden(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $klasseId = $request->zahl('klasse');
        $ansicht = new KlassenAnsicht($this->db);
        $urkunden = [];
        foreach ($this->db->alle(
            "SELECT * FROM klasse WHERE turnier_id = ? AND status = 'bestaetigt'" . ($klasseId ? ' AND id = ?' : '') . ' ORDER BY sortierung, code',
            $klasseId ? [$id, $klasseId] : [$id],
        ) as $k) {
            foreach ($this->db->alle('SELECT p.*, s.team_id FROM platzierung p JOIN start s ON s.id = p.start_id WHERE p.klasse_id = ? ORDER BY p.platz', [$k['id']]) as $p) {
                $person = $ansicht->person((int) $p['start_id']);
                if ($p['team_id'] === null) {
                    $urkunden[] = ['art' => 'platz', 'klasse' => $k, 'platz' => (int) $p['platz'], 'name' => $person['name'], 'verein' => $person['verein_voll'], 'team' => null];
                    continue;
                }
                $mitglieder = $this->db->alle(
                    "SELECT a.vorname, a.nachname FROM team_mitglied m JOIN teilnahme t ON t.id = m.teilnahme_id JOIN athlet a ON a.id = t.athlet_id
                      WHERE m.team_id = ? ORDER BY m.rolle DESC, a.nachname",
                    [$p['team_id']],
                ) ?: [['vorname' => '', 'nachname' => $person['name']]];
                foreach ($mitglieder as $m) {
                    $urkunden[] = ['art' => 'platz', 'klasse' => $k, 'platz' => (int) $p['platz'], 'name' => trim($m['vorname'] . ' ' . $m['nachname']), 'verein' => $person['verein_voll'], 'team' => $person['name']];
                }
            }
        }
        if ($klasseId && $urkunden === []) {
            $klasse = $this->db->eine('SELECT code, status FROM klasse WHERE id = ? AND turnier_id = ?', [$klasseId, $id]) ?? throw new NichtGefunden(t('Klasse nicht gefunden.'));
            throw new FachFehler(t('Für Klasse {code} gibt es noch keine Urkunden – bitte zuerst die Platzierungen bestätigen.', ['code' => $klasse['code']]));
        }
        return $this->urkundenSeite($request, $turnier, $urkunden, t('Urkunden ({n})', ['n' => count($urkunden)]), ['klasse' => $klasseId]);
    }

    /**
     * Teilnehmerurkunden – ohne Platzierung und ohne Klasse, eine je Person. ?teilnahme[]=ID für einzelne Teilnehmer,
     * sonst alle mit Start; ?verein=ID nur ein Verein, ?ohne_platz=1 nur wer nicht auf Platz 1–3 kam, ?vordruck=1 nur Text.
     */
    public function teilnehmerurkunden(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $auswahl = $request->get('teilnahme', []);
        $teilnahmen = array_values(array_unique(array_map('intval', array_filter(is_array($auswahl) ? $auswahl : [$auswahl], 'is_numeric'))));
        $ohnePlatz = $request->get('ohne_platz') === '1';
        $vereinId = $request->zahl('verein');
        $urkunden = array_map(
            static fn(array $p): array => $p + ['art' => 'teilnahme', 'klasse' => null, 'platz' => 0, 'team' => null],
            (new Teilnehmerurkunden($this->db))->liste($id, $teilnahmen, $vereinId, $ohnePlatz),
        );
        if ($urkunden === []) {
            throw new FachFehler($teilnahmen !== []
                ? t('Die gewählten Teilnehmer gibt es in diesem Turnier nicht.')
                : t('Keine Teilnehmer für Teilnehmerurkunden gefunden (berücksichtigt werden Teilnehmer mit mindestens einem Start).'));
        }
        return $this->urkundenSeite($request, $turnier, $urkunden, t('Teilnehmerurkunden ({n})', ['n' => count($urkunden)]), [
            'teilnahme' => $teilnahmen, 'verein' => $vereinId, 'ohne_platz' => $ohnePlatz ? 1 : null,
        ], "turnier/$id/druck/teilnehmerurkunden");
    }

    /**
     * Urkunden-Druckseite (Platz- oder Teilnehmerurkunden) mit Umschalter „mit Gestaltung / nur Text (Vordruck)“.
     *
     * @param array<string, mixed> $turnier
     * @param list<array<string, mixed>> $urkunden
     * @param array<string, mixed> $parameter Adressparameter dieser Auswahl (für den Umschalter)
     */
    private function urkundenSeite(Request $request, array $turnier, array $urkunden, string $titel, array $parameter, ?string $pfad = null): Response
    {
        $id = (int) $turnier['id'];
        $vordruck = $request->get('vordruck') === '1';
        $einstellungen = $this->urkundenEinstellungen($turnier);
        $inhalt = $this->app->view->render('druck/urkunden', [
            'logos' => $this->logoAdressen($id),
            'layout' => $einstellungen['logos'],
            'turnier' => $turnier,
            'urkunden' => $urkunden,
            'vordruck' => $vordruck,
            'e' => $einstellungen,
        ]);
        $pfad ??= "turnier/$id/druck/urkunden";
        $parameter = array_filter($parameter, static fn($w) => $w !== null && $w !== 0 && $w !== []);
        return Response::html($this->app->view->render('druck/layout', [
            'inhalt' => $inhalt,
            'titel' => $titel,
            'turnier' => $turnier,
            'zusatz' => $vordruck
                ? '<a href="' . e(url($pfad, $parameter)) . '">' . te('mit Gestaltung') . '</a>'
                : '<a href="' . e(url($pfad, $parameter + ['vordruck' => 1])) . '">' . te('nur Text (Vordruck)') . '</a>',
        ]));
    }

    /** @return array<string, string> Art → Bild-URL der hochgeladenen Logos, Unterschriften und des Hintergrunds */
    private function logoAdressen(int $id): array
    {
        $logos = [];
        foreach ((new LogoService($this->db))->vorhandene($id) as $art => $l) {
            $logos[$art] = url("turnier/$id/logo/$art", ['v' => $l['version']]);
        }
        return $logos;
    }

    /** Logo als Bild ausliefern (für Urkunden und Vorschau im Druckcenter). */
    public function logo(Request $request, int $id, string $art): Response
    {
        $this->turnier($id);
        $bild = (new LogoService($this->db))->bild($id, $art) ?? throw new NichtGefunden(t('Logo nicht gefunden.'));
        return new Response($bild['inhalt'], 200, [
            'Content-Type' => $bild['mime'],
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function urkundenSpeichern(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $alle = json_decode((string) $turnier['einstellungen'], true) ?: [];
        $alle['urkunde'] = [
            'untertitel' => mb_substr($request->text('untertitel'), 0, 200),
            'unterschrift_links' => mb_substr($request->text('unterschrift_links'), 0, 100),
            'unterschrift_rechts' => mb_substr($request->text('unterschrift_rechts'), 0, 100),
            'unterschrift_links_aus' => $request->post('unterschrift_links_aus') !== null,
            'unterschrift_rechts_aus' => $request->post('unterschrift_rechts_aus') !== null,
            'teilnahme_text' => mb_substr($request->text('teilnahme_text'), 0, 200),
            'logos' => self::layoutAusEingabe($request->post),
        ];
        $this->db->update('turnier', ['einstellungen' => json_encode($alle, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)], ['id' => $id]);
        // Logos: hochladen (ersetzt) bzw. entfernen
        $logos = new LogoService($this->db);
        $geaendert = [];
        foreach (LogoService::ARTEN + LogoService::UNTERSCHRIFTEN + LogoService::HINTERGRUND as $art => $name) {
            $datei = $request->files["logo_$art"] ?? null;
            if (is_array($datei) && ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $logos->speichern($id, $art, (string) $datei['tmp_name']);
                $geaendert[] = \Wettkampf\Kern\Sprache::t($name);
            } elseif (is_array($datei) && in_array($datei['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new FachFehler(t('{name}: Datei ist zu groß (max. {mb} MB bzw. die Grenze des Servers).', [
                    'name' => \Wettkampf\Kern\Sprache::t($name), 'mb' => intdiv(LogoService::maxBytes($art), 1024 * 1024),
                ]));
            } elseif (in_array($art, (array) $request->post('logo_entfernen', []), true)) {
                $logos->entfernen($id, $art);
                $geaendert[] = t('{name} entfernt', ['name' => \Wettkampf\Kern\Sprache::t($name)]);
            }
        }
        $this->erfolg(t('Urkunden gespeichert.') . ($geaendert ? ' ' . implode(', ', $geaendert) . '.' : ''));
        return $this->weiter("turnier/$id/druck/urkunden/gestalten");
    }

    /**
     * Vorschau einer Urkunde mit Musterdaten (Druckcenter): gespeicherte Bilder, Texte und Logo-Lage – oder die gerade im
     * Formular gewählten Werte aus der Adresse (noch nicht gespeichert).
     */
    public function urkundenVorschau(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $e = $this->urkundenEinstellungen($turnier);
        $layout = $e['logos'];
        if ($request->get('live') === '1') {
            foreach (['untertitel' => 200, 'unterschrift_links' => 100, 'unterschrift_rechts' => 100, 'teilnahme_text' => 200] as $feld => $max) {
                $wert = mb_substr(trim(text_wert($request->get($feld))), 0, $max);
                $e[$feld] = $wert !== '' || $feld === 'untertitel' ? $wert : ($feld === 'teilnahme_text' ? t('für die erfolgreiche Teilnahme') : $e[$feld]);
            }
            // Häkchen: ein nicht angekreuztes Feld fehlt in der Adresse
            $e['unterschrift_links_aus'] = $request->get('unterschrift_links_aus') !== null;
            $e['unterschrift_rechts_aus'] = $request->get('unterschrift_rechts_aus') !== null;
            $layout = self::layoutAusEingabe($request->query);
        }
        $klasse = $this->db->eine("SELECT code, bezeichnung, disziplin FROM klasse WHERE turnier_id = ? AND status <> 'zusammengelegt' ORDER BY sortierung, code LIMIT 1", [$id])
            ?? ['code' => 'K1', 'bezeichnung' => t('Kata Jugend 12–14 Jahre'), 'disziplin' => 'kata'];
        $muster = ['name' => t('Erika Mustermann'), 'verein' => t('Karateverein Musterstadt'), 'team' => null];
        $inhalt = $this->app->view->render('druck/urkunden', [
            'logos' => $this->logoAdressen($id),
            'layout' => $layout,
            'turnier' => $turnier,
            'urkunden' => [$request->get('art') === 'teilnahme'
                ? $muster + ['art' => 'teilnahme', 'klasse' => null, 'platz' => 0]
                : $muster + ['art' => 'platz', 'klasse' => $klasse, 'platz' => 1]],
            'vordruck' => false,
            'e' => $e,
        ]);
        return Response::html($this->app->view->render('druck/urkunde_vorschau', ['inhalt' => $inhalt]));
    }

    /**
     * Logo-Lage aus Formular bzw. Adresse: logo_pos[art], logo_groesse[art].
     *
     * @param array<string, mixed> $eingabe
     * @return array<string, array{pos: string, groesse: int}>
     */
    private static function layoutAusEingabe(array $eingabe): array
    {
        $pos = is_array($eingabe['logo_pos'] ?? null) ? $eingabe['logo_pos'] : [];
        $groesse = is_array($eingabe['logo_groesse'] ?? null) ? $eingabe['logo_groesse'] : [];
        $werte = [];
        foreach (array_keys(UrkundenLayout::STANDARD) as $art) {
            $werte[$art] = ['pos' => $pos[$art] ?? null, 'groesse' => $groesse[$art] ?? null];
        }
        return UrkundenLayout::lesen($werte);
    }

    /**
     * @param array<string, mixed> $turnier
     * @return array{untertitel: string, unterschrift_links: string, unterschrift_rechts: string, unterschrift_links_aus: bool, unterschrift_rechts_aus: bool, teilnahme_text: string, logos: array<string, array{pos: string, groesse: int}>}
     */
    private function urkundenEinstellungen(array $turnier): array
    {
        $u = (json_decode((string) ($turnier['einstellungen'] ?? ''), true) ?: [])['urkunde'] ?? [];
        return [
            'untertitel' => (string) ($u['untertitel'] ?? ''),
            'unterschrift_links' => (string) (($u['unterschrift_links'] ?? '') ?: t('Wettkampfleitung')),
            'unterschrift_rechts' => (string) (($u['unterschrift_rechts'] ?? '') ?: t('Veranstalter')),
            'unterschrift_links_aus' => !empty($u['unterschrift_links_aus']),
            'unterschrift_rechts_aus' => !empty($u['unterschrift_rechts_aus']),
            'teilnahme_text' => text_wert($u['teilnahme_text'] ?? '') ?: t('für die erfolgreiche Teilnahme'),
            'logos' => UrkundenLayout::lesen($u['logos'] ?? null),
        ];
    }

    /** Starter je Verein mit ihren Klassen (für Coaches / Einlass). */
    public function vereine(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $vereine = [];
        foreach ($this->db->alle(
            "SELECT t.startnummer, a.vorname, a.nachname, a.graduierung, COALESCE(v.name, ?) AS verein,
                    (SELECT GROUP_CONCAT(k.code) FROM start s JOIN klasse k ON k.id = s.klasse_id
                      WHERE s.teilnahme_id = t.id AND s.status <> 'zurueckgezogen') AS klassen
               FROM teilnahme t JOIN athlet a ON a.id = t.athlet_id LEFT JOIN verein v ON v.id = a.verein_id
              WHERE t.turnier_id = ? AND t.status NOT IN ('abgemeldet', 'nicht_erschienen')
              ORDER BY verein, a.nachname, a.vorname",
            [t('ohne Verein'), $id],
        ) as $z) {
            $vereine[$z['verein']][] = $z;
        }
        return $this->druck('druck/vereine', t('Starter nach Verein'), $turnier, ['vereine' => $vereine]);
    }

    /** @param array<string, mixed> $turnier @param array<string, mixed> $daten */
    private function druck(string $template, string $titel, array $turnier, array $daten): Response
    {
        $inhalt = $this->app->view->render($template, $daten + ['turnier' => $turnier]);
        return Response::html($this->app->view->render('druck/layout', ['inhalt' => $inhalt, 'titel' => $titel, 'turnier' => $turnier]));
    }
}
