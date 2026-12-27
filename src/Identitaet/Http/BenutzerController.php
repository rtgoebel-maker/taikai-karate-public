<?php

declare(strict_types=1);

namespace Wettkampf\Identitaet\Http;

use Wettkampf\Domain\FachFehler;
use Wettkampf\Identitaet\AnmeldeSchutz;
use Wettkampf\Identitaet\Konten;
use Wettkampf\Identitaet\KontoVertrauen;
use Wettkampf\Kern\Protokoll;
use Wettkampf\Kern\Http\Controller;
use Wettkampf\Kern\Http\Request;
use Wettkampf\Kern\Http\Response;
use Wettkampf\Kern\Http\Session;

/**
 * Konten verwalten (nur Administration): E-Mail als Benutzername, Name, Telefon, Dojo,
 * Administration. Turnierleitungen werden je Turnier vergeben (TurnierleitungController).
 * Die Tischbesatzung braucht kein Konto – sie meldet sich mit der Tatami-PIN an.
 */
final class BenutzerController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->seite('benutzer/index', [
            'konten' => $this->konten()->alle(),
            'vereine' => $this->db->alle('SELECT id, name FROM verein ORDER BY name'),
            'ich' => Session::benutzer(),
        ]);
    }

    public function anlegen(Request $request): Response
    {
        $demo = $request->post('admin') === null && $request->post('demo') !== null;
        $id = $this->konten()->anlegen($request->post, text_wert($request->post('passwort', '')), $request->post('admin') !== null, $demo);
        $this->erfolg(t('Konto für {email} angelegt.', ['email' => Konten::email($request->text('email'))]) . ($demo ? $this->demoBereit($id) : ''));
        return $this->weiter('benutzer');
    }

    public function bearbeiten(Request $request, int $id): Response
    {
        $this->konten()->aendern($id, $request->post);
        $this->erfolg(t('Konto gespeichert.'));
        return $this->weiter('benutzer');
    }

    /**
     * Neues Passwort setzen. Für fremde Konten setzt die Administration es ohne das alte Passwort
     * zu kennen (Entscheidung 29.10.2026, z. B. vergessenes Passwort). Das eigene Passwort lässt
     * sich nur mit dem bisherigen ändern; Fehlversuche zählen im AnmeldeSchutz.
     */
    public function passwort(Request $request, int $id): Response
    {
        $konten = $this->konten();
        $neu = text_wert($request->post('passwort', ''));
        if ($neu !== text_wert($request->post('passwort2', ''))) {
            throw new FachFehler(t('Die beiden Eingaben des neuen Passworts stimmen nicht überein.'));
        }
        Konten::passwortPruefen($neu);
        if ($id === $this->ich()) {
            $schutz = new AnmeldeSchutz($this->db);
            $ziel = 'passwort-bestaetigung:' . $id;
            $ip = $this->app->clientIp($request);
            $schutz->pruefen($ziel, $ip);
            if (!$konten->passwortStimmt($id, text_wert($request->post('bisheriges_passwort', '')))) {
                $schutz->fehlschlag($ziel, $ip);
                throw new FachFehler(t('Das bisherige Passwort ist falsch.'));
            }
            $schutz->erfolg($ziel, $ip);
        }
        $konten->passwortSetzen($id, $neu);
        if ($id === $this->ich()) {
            Session::passwortMerken($konten->passwortHash($id)); // diese Sitzung bleibt angemeldet, alle anderen enden
        }
        $this->erfolg(t('Passwort geändert.'));
        return $this->weiter('benutzer');
    }

    /** Authenticator-App eines Kontos zurücksetzen (Handy verloren, keine Wiederherstellungscodes mehr). */
    public function appZuruecksetzen(Request $request, int $id): Response
    {
        $this->app->authenticatorApp()->entfernen($id, 'administration');
        (new KontoVertrauen($this->db))->widerrufen($id);
        $this->erfolg(t('Authenticator-App zurückgesetzt – bei der nächsten Anmeldung Code per E-Mail bzw. neue Einrichtung der App.'));
        return $this->weiter('benutzer');
    }

    /** Vertraute Geräte eines Kontos vergessen (z. B. Gerät verloren): beim nächsten Login wieder Code per E-Mail. */
    public function vertrauenZuruecksetzen(Request $request, int $id): Response
    {
        (new KontoVertrauen($this->db))->widerrufen($id);
        (new Protokoll($this->db))->eintragen(null, 'benutzer', $id, 'vertraute_geraete_zurueckgesetzt');
        $this->erfolg(t('Vertraute Geräte zurückgesetzt – beim nächsten Login ist wieder der Code nötig.'));
        return $this->weiter('benutzer');
    }

    public function aktivUmschalten(Request $request, int $id): Response
    {
        $this->konten()->aktivUmschalten($id, $this->ich());
        $this->erfolg(t('Konto geändert.') . $this->demoAbgleich($id));
        return $this->weiter('benutzer');
    }

    public function loeschen(Request $request, int $id): Response
    {
        $this->konten()->loeschen($id, $this->ich(), $request->text('bestaetigung'));
        $this->erfolg(t('Konto endgültig gelöscht – die E-Mail-Adresse ist wieder frei.') . $this->demoAbgleich($id));
        return $this->weiter('benutzer');
    }

    public function demoUmschalten(Request $request, int $id): Response
    {
        $this->konten()->demoSetzen($id, $request->post('demo') === '1');
        if ($request->post('demo') === '1') {
            $bereit = $this->demoBereit($id); // zuerst anlegen, dann abgleichen: ein deaktiviertes Konto merkt auch die neuen Demos vor
            $this->erfolg(t('Demo-Zugang eingerichtet.') . $this->demoAbgleich($id) . $bereit);
        } else {
            $this->erfolg(t('Demo-Zugang entzogen.') . $this->demoAbgleich($id));
        }
        return $this->weiter('benutzer');
    }

    public function adminUmschalten(Request $request, int $id): Response
    {
        $this->konten()->adminSetzen($id, $request->post('admin') === '1', $this->ich());
        $this->app->demoBesitzAbgleichen($id);
        $this->erfolg(t('Administrationsrecht geändert.'));
        return $this->weiter('benutzer');
    }

    private function konten(): Konten
    {
        return new Konten($this->db);
    }

    private function ich(): int
    {
        return (int) (Session::benutzer()['id'] ?? 0);
    }

    /** Standard-Demos für den Demo-Zugang bereitstellen; Text für die Erfolgsmeldung. */
    private function demoBereit(int $id): string
    {
        $neu = $this->app->demoTurniereSicherstellen($id);
        return ' ' . ($neu === []
            ? t('Die Demo-Turniere sind bereits vorhanden.')
            : t('Demo-Turniere angelegt: {namen}.', ['namen' => implode(', ', $neu)]));
    }

    /** Demo-Turniere des Kontos vormerken bzw. Vormerkung aufheben; Text für die Erfolgsmeldung. */
    private function demoAbgleich(int $id): string
    {
        $anzahl = $this->app->demoBesitzAbgleichen($id);
        if ($anzahl === 0) {
            return '';
        }
        $vorgemerkt = $this->db->eine('SELECT aktiv, rolle FROM benutzer WHERE id = ?', [$id]);
        $aktiverDemo = $vorgemerkt !== null && (int) $vorgemerkt['aktiv'] === 1 && in_array($vorgemerkt['rolle'], [Konten::ROLLE_DEMO, 'admin'], true);
        return ' ' . ($aktiverDemo
            ? t('Löschvormerkung für {n} Demo-Turniere aufgehoben.', ['n' => $anzahl])
            : t('{n} Demo-Turniere dieses Kontos sind zum Löschen vorgemerkt und werden in {stunden} Stunden gelöscht.', ['n' => $anzahl, 'stunden' => 72]));
    }
}
