<?php

declare(strict_types=1);

namespace Wettkampf\Ausschreibung\Http;

use Wettkampf\Ausschreibung\AusschreibungService;
use Wettkampf\Domain\FachFehler;
use Wettkampf\Kern\Http\Controller;
use Wettkampf\Kern\Http\NichtGefunden;
use Wettkampf\Kern\Http\Request;
use Wettkampf\Kern\Http\Response;
use Wettkampf\Kern\Http\Session;
use Wettkampf\Meldung\AnmeldungService;
use Wettkampf\Turnier\LogoService;

/**
 * Ausschreibung: bearbeiten (Texte, Abschnitte, Gestaltung), drucken bzw. als PDF speichern (Druckcenter) und – wenn
 * freigegeben – öffentlich über den Anmeldelink (/melden/{schluessel}/ausschreibung).
 */
final class AusschreibungController extends Controller
{
    public function bearbeiten(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        [$anmeldeLink, $datenschutzLink] = $this->links($id);
        $dienst = new AusschreibungService($this->db);
        return $this->seite('ausschreibung/bearbeiten', [
            'turnier' => $turnier,
            'e' => AusschreibungService::einstellungen($turnier),
            'vorschlaege' => $dienst->vorschlaege($turnier, $anmeldeLink, $datenschutzLink),
            'logos' => (new LogoService($this->db))->vorhandene($id),
            'oeffentlichLink' => "$anmeldeLink/ausschreibung",
            'qrMoeglich' => AusschreibungService::istAbsolut($anmeldeLink),
            'aktiv' => 'druck',
        ]);
    }

    public function speichern(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        [$anmeldeLink, $datenschutzLink] = $this->links($id);
        (new AusschreibungService($this->db))->speichern($turnier, $request->post, $anmeldeLink, $datenschutzLink);
        $logos = new LogoService($this->db);
        $datei = $request->files['hintergrund'] ?? null;
        if (is_array($datei) && ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $logos->speichern($id, LogoService::AUSSCHREIBUNG, (string) $datei['tmp_name']);
        } elseif (is_array($datei) && in_array($datei['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new FachFehler(t('Hintergrundbild: Datei ist zu groß (max. {mb} MB bzw. die Grenze des Servers).', ['mb' => intdiv(LogoService::MAX_BYTES_HINTERGRUND, 1024 * 1024)]));
        } elseif ($request->post('hintergrund_entfernen') !== null) {
            $logos->entfernen($id, LogoService::AUSSCHREIBUNG);
        }
        $this->erfolg(t('Ausschreibung gespeichert.'));
        return $this->weiter("turnier/$id/ausschreibung");
    }

    /**
     * Live-Vorschau beim Bearbeiten (im Rahmen rechts): GET zeigt den gespeicherten Stand, POST die gerade eingegebenen
     * Werte – ohne zu speichern. Neue Hintergrundbilder erscheinen erst nach dem Speichern.
     */
    public function vorschau(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        [$anmeldeLink, $datenschutzLink] = $this->links($id);
        $dienst = new AusschreibungService($this->db);
        if ($request->methode === 'POST') {
            try {
                $turnier = $dienst->mitEingabe($turnier, $request->post, $anmeldeLink, $datenschutzLink);
            } catch (FachFehler $f) {
                // ungültige Eingabe: Hinweis im Vorschaurahmen statt Weiterleitung (die Seite würde sonst im Rahmen landen)
                return Response::html('<!doctype html><meta charset="utf-8"><p style="font:14px system-ui;padding:1rem;color:#b91c1c">' . e($f->getMessage()) . '</p>');
            }
        }
        $version = (new LogoService($this->db))->vorhandene($id);
        return Response::html($this->app->view->render('ausschreibung/vorschau', [
            'turnier' => $turnier,
            'a' => $dienst->ansicht($turnier, $anmeldeLink, $datenschutzLink, $request->post('hintergrund_entfernen') !== null),
            'bild' => static fn(string $art): string => url("turnier/$id/logo/$art", ['v' => $version[$art]['version'] ?? '']),
        ]));
    }

    /** Druckansicht (A4, Drucken bzw. als PDF speichern über den Browser). */
    public function druck(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        [$anmeldeLink, $datenschutzLink] = $this->links($id);
        $version = (new LogoService($this->db))->vorhandene($id);
        return Response::html($this->app->view->render('ausschreibung/druck', [
            'turnier' => $turnier,
            'a' => (new AusschreibungService($this->db))->ansicht($turnier, $anmeldeLink, $datenschutzLink),
            'bild' => static fn(string $art): string => url("turnier/$id/logo/$art", ['v' => $version[$art]['version'] ?? '']),
            'zusatz' => '<a href="' . e(url("turnier/$id/ausschreibung")) . '">' . te('Ausschreibung bearbeiten') . '</a>',
        ]));
    }

    /** Öffentliche Ansicht über den Anmeldelink – nur wenn die Leitung sie freigegeben hat (die Leitung sieht sie immer). */
    public function oeffentlich(Request $request, string $schluessel): Response
    {
        $turnier = $this->freigegeben($schluessel);
        $id = (int) $turnier['id'];
        [$anmeldeLink, $datenschutzLink] = $this->links($id);
        $version = (new LogoService($this->db))->vorhandene($id);
        return Response::html($this->app->view->render('ausschreibung/oeffentlich', [
            'turnier' => $turnier,
            'a' => (new AusschreibungService($this->db))->ansicht($turnier, $anmeldeLink, $datenschutzLink),
            'bild' => static fn(string $art): string => url("melden/$schluessel/ausschreibung/bild/$art", ['v' => $version[$art]['version'] ?? '']),
            'anmelden' => url("melden/$schluessel"),
            'vorschau' => !AusschreibungService::einstellungen($turnier)['oeffentlich'],
        ]));
    }

    /** Logos und Hintergrund der öffentlichen Ansicht (keine Unterschriften, kein Urkunden-Hintergrund). */
    public function bild(Request $request, string $schluessel, string $art): Response
    {
        $turnier = $this->freigegeben($schluessel);
        $a = AusschreibungService::einstellungen($turnier);
        $erlaubt = $art === LogoService::AUSSCHREIBUNG || (isset(LogoService::ARTEN[$art]) && in_array($art, $a['logos'] ?? array_keys(LogoService::ARTEN), true));
        $bild = $erlaubt ? (new LogoService($this->db))->bild((int) $turnier['id'], $art) : null;
        if ($bild === null) {
            throw new NichtGefunden(t('Bild nicht gefunden.'));
        }
        return new Response($bild['inhalt'], 200, [
            'Content-Type' => $bild['mime'],
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array<string, mixed> */
    private function freigegeben(string $schluessel): array
    {
        $id = (new AnmeldungService($this->db))->turnierPerSchluessel($schluessel);
        $turnier = $id === null ? null : $this->db->eine('SELECT * FROM turnier WHERE id = ?', [$id]);
        if ($turnier === null || (!AusschreibungService::einstellungen($turnier)['oeffentlich'] && !Session::leitet((int) $turnier['id']))) {
            throw new NichtGefunden(t('Diese Ausschreibung gibt es nicht oder sie ist (noch) nicht veröffentlicht.'));
        }
        return $turnier;
    }

    /**
     * Anmeldelink und Link zu den Datenschutzhinweisen – absolut nur aus der Konfiguration (nie aus dem Host-Header,
     * OWASP A07), sonst relativ.
     *
     * @return array{0: string, 1: string}
     */
    private function links(int $id): array
    {
        $schluessel = (new AnmeldungService($this->db))->anmeldeSchluessel($id);
        $basis = rtrim((string) ($this->app->mailKonfiguration()['oeffentliche_url'] ?? ''), '/');
        $anmelden = preg_match('#^https?://#', $basis) ? "$basis/melden/$schluessel" : url("melden/$schluessel");
        return [$anmelden, "$anmelden/datenschutz"];
    }
}
