<?php

declare(strict_types=1);

namespace Wettkampf\Kampfgericht\Http;

use Wettkampf\Domain\FachFehler;
use Wettkampf\Identitaet\Konten;
use Wettkampf\Kampfgericht\KampfgerichtService;
use Wettkampf\Kern\Http\Controller;
use Wettkampf\Kern\Http\Request;
use Wettkampf\Kern\Http\Response;
use Wettkampf\Kern\Http\Session;

/**
 * Kampfgericht eines Turniers. Zugang 'kampfgericht' (Leitung oder Hauptkampfrichter): Personen pflegen, je Tatami einteilen,
 * Soll-Besetzung, Übernahme aus früheren Turnieren, Aushang. Zugang 'turnier' (nur Leitung): einschalten, Hauptkampfrichter
 * ernennen, Abrechnung mit Sätzen, Auszahlung und Quittungen.
 */
final class KampfgerichtController extends Controller
{
    /** Einstieg nach der Anmeldung eines Hauptkampfrichters: sein Turnier bzw. die Auswahl. */
    public function meine(Request $request): Response
    {
        $ids = Session::kampfgerichtTurniere();
        if (count($ids) === 1) {
            return $this->weiter("turnier/{$ids[0]}/kampfgericht");
        }
        $turniere = [];
        foreach ($ids as $tid) {
            $t = $this->db->eine('SELECT id, name, datum, ort FROM turnier WHERE id = ?', [$tid]);
            if ($t !== null) {
                $turniere[] = $t;
            }
        }
        usort($turniere, static fn(array $a, array $b) => strcmp((string) $b['datum'], (string) $a['datum']));
        return $this->seite('kampfgericht/meine', ['turniere' => $turniere, 'aktiv' => 'kampfgericht']);
    }

    public function index(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $dienst = new KampfgerichtService($this->db);
        $leitet = Session::leitet($id);
        return $this->seite('kampfgericht/index', [
            'turnier' => $turnier,
            'einstellungen' => $dienst->einstellungen($id),
            'einteilung' => $dienst->einteilung($id),
            'leitet' => $leitet,
            'hauptkampfrichter' => $leitet ? (new Konten($this->db))->hauptkampfrichter($id) : [],
            'quellen' => $dienst->quellen($id, static fn(int $t) => Session::kampfgericht($t)) !== [],
            'aktiv' => 'kampfgericht',
        ]);
    }

    public function einschalten(Request $request, int $id): Response
    {
        $this->turnier($id);
        $an = $request->post('aktiv') === '1';
        (new KampfgerichtService($this->db))->aktivSetzen($id, $an);
        $this->erfolg($an ? t('Kampfgericht eingerichtet.') : t('Kampfgericht ausgeblendet – die Angaben bleiben erhalten.'));
        return $this->weiter($an ? "turnier/$id/kampfgericht" : "turnier/$id/einstellungen");
    }

    public function soll(Request $request, int $id): Response
    {
        $this->turnier($id);
        (new KampfgerichtService($this->db))->sollSpeichern($id, $request->post);
        $this->erfolg(t('Besetzung je Tatami gespeichert.'));
        return $this->weiter("turnier/$id/kampfgericht");
    }

    public function anlegen(Request $request, int $id): Response
    {
        $this->turnier($id);
        (new KampfgerichtService($this->db))->speichern($id, $request->post);
        $this->erfolg(t('Kampfrichter angelegt.'));
        return $this->weiter("turnier/$id/kampfgericht");
    }

    public function bearbeiten(Request $request, int $id, int $pid): Response
    {
        $turnier = $this->turnier($id);
        $dienst = new KampfgerichtService($this->db);
        return $this->seite('kampfgericht/person', [
            'turnier' => $turnier,
            'person' => $dienst->person($id, $pid),
            'tatamis' => $dienst->einteilung($id)['tatamis'],
            'funktionen' => $dienst->einstellungen($id)['funktionen'],
            'aktiv' => 'kampfgericht',
        ]);
    }

    public function speichern(Request $request, int $id, int $pid): Response
    {
        $this->turnier($id);
        (new KampfgerichtService($this->db))->speichern($id, $request->post, $pid);
        $this->erfolg(t('Kampfrichter gespeichert.'));
        return $this->weiter("turnier/$id/kampfgericht");
    }

    public function einteilen(Request $request, int $id, int $pid): Response
    {
        $this->turnier($id);
        (new KampfgerichtService($this->db))->einteilen($id, $pid, $request->text('einsatz'));
        $this->erfolg(t('Einteilung gespeichert.'));
        return $this->weiter("turnier/$id/kampfgericht");
    }

    public function loeschen(Request $request, int $id, int $pid): Response
    {
        $this->turnier($id);
        (new KampfgerichtService($this->db))->loeschen($id, $pid);
        $this->erfolg(t('Kampfrichter entfernt.'));
        return $this->weiter("turnier/$id/kampfgericht");
    }

    public function uebernehmenFormular(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $dienst = new KampfgerichtService($this->db);
        $quellen = $dienst->quellen($id, static fn(int $t) => Session::kampfgericht($t));
        $quelle = $request->zahl('quelle');
        $gewaehlt = null;
        foreach ($quellen as $q) {
            if ($q['id'] === $quelle) {
                $gewaehlt = $q;
            }
        }
        return $this->seite('kampfgericht/uebernehmen', [
            'turnier' => $turnier,
            'quellen' => $quellen,
            'quelle' => $gewaehlt,
            'personen' => $gewaehlt !== null ? $dienst->quellPersonen($gewaehlt['id']) : [],
            'aktiv' => 'kampfgericht',
        ]);
    }

    public function uebernehmen(Request $request, int $id): Response
    {
        $this->turnier($id);
        $dienst = new KampfgerichtService($this->db);
        $quelle = (int) $request->zahl('quelle', 0);
        // nur aus Turnieren, deren Kampfgericht dieses Konto sehen darf (OWASP A01)
        if (!in_array($quelle, array_column($dienst->quellen($id, static fn(int $t) => Session::kampfgericht($t)), 'id'), true)) {
            throw new FachFehler(t('Aus diesem Turnier können keine Kampfrichter übernommen werden.'));
        }
        $ids = array_map('intval', array_filter((array) $request->post('personen', []), static fn($w) => is_string($w) && ctype_digit($w)));
        $neu = $dienst->uebernehmen($id, $quelle, array_values($ids));
        $this->erfolg(t('{n} Kampfrichter übernommen.', ['n' => $neu]));
        return $this->weiter("turnier/$id/kampfgericht");
    }

    public function aushang(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $dienst = new KampfgerichtService($this->db);
        return $this->seite('kampfgericht/aushang', [
            'turnier' => $turnier,
            'einstellungen' => $dienst->einstellungen($id),
            'einteilung' => $dienst->einteilung($id),
        ]);
    }

    public function hauptkampfrichterHinzufuegen(Request $request, int $id): Response
    {
        $this->keinDemo();
        $this->turnier($id);
        $konten = new Konten($this->db);
        if ($request->post('neu') !== null) {
            $benutzerId = $konten->anlegen($request->post, text_wert($request->post('passwort', '')), false);
        } else {
            $konto = $konten->perEmail($request->text('email'))
                ?? throw new FachFehler(t('Es gibt kein aktives Konto mit dieser E-Mail-Adresse. Unten kann ein neues Konto angelegt werden.'));
            $benutzerId = (int) $konto['id'];
        }
        $konten->hauptkampfrichterHinzufuegen($id, $benutzerId, Session::akteur());
        $this->erfolg(t('Zum Hauptkampfrichter ernannt.'));
        return $this->weiter("turnier/$id/kampfgericht");
    }

    public function hauptkampfrichterEntfernen(Request $request, int $id, int $benutzerid): Response
    {
        $this->keinDemo();
        $this->turnier($id);
        (new Konten($this->db))->hauptkampfrichterEntfernen($id, $benutzerid);
        $this->erfolg(t('Rolle Hauptkampfrichter entzogen.'));
        return $this->weiter("turnier/$id/kampfgericht");
    }

    public function abrechnung(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $dienst = new KampfgerichtService($this->db);
        $personen = $dienst->personen($id);
        return $this->seite('kampfgericht/abrechnung', [
            'turnier' => $turnier,
            'einstellungen' => $dienst->einstellungen($id),
            'personen' => $personen,
            'summen' => KampfgerichtService::summen($personen),
            'aktiv' => 'kampfgericht',
        ]);
    }

    public function abrechnungSpeichern(Request $request, int $id): Response
    {
        $this->turnier($id);
        (new KampfgerichtService($this->db))->abrechnungSpeichern($id, $request->post);
        $this->erfolg(t('Abrechnung gespeichert.'));
        return $this->weiter("turnier/$id/kampfgericht/abrechnung");
    }

    public function betrag(Request $request, int $id, int $pid): Response
    {
        $this->turnier($id);
        (new KampfgerichtService($this->db))->betragSpeichern($id, $pid, $request->post);
        $this->erfolg(t('Betrag gespeichert.'));
        return $this->weiter("turnier/$id/kampfgericht/abrechnung");
    }

    public function auszahlung(Request $request, int $id, int $pid): Response
    {
        $this->turnier($id);
        $ausgezahlt = $request->post('ausgezahlt') === '1';
        (new KampfgerichtService($this->db))->auszahlungSetzen($id, $pid, $ausgezahlt, Session::akteur());
        $this->erfolg($ausgezahlt ? t('Auszahlung vermerkt.') : t('Auszahlung zurückgenommen.'));
        return $this->weiter("turnier/$id/kampfgericht/abrechnung");
    }

    /** Quittungsnummern vergeben (POST), danach die Druckansicht (GET) – Nummern entstehen nie beim bloßen Ansehen. */
    public function quittungenErstellen(Request $request, int $id): Response
    {
        $this->turnier($id);
        $person = $request->zahl('person');
        (new KampfgerichtService($this->db))->quittungsnummernVergeben($id, $person !== null ? [$person] : null);
        return $this->weiter("turnier/$id/kampfgericht/quittungen", $person !== null ? ['person' => $person] : []);
    }

    public function quittungen(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $dienst = new KampfgerichtService($this->db);
        $person = $request->zahl('person');
        $personen = array_values(array_filter(
            $dienst->personen($id),
            static fn(array $k) => $k['quittung_nr'] !== null && ($person === null || (int) $k['id'] === $person),
        ));
        return $this->seite('kampfgericht/quittungen', [
            'turnier' => $turnier,
            'einstellungen' => $dienst->einstellungen($id),
            'personen' => $personen,
        ]);
    }

    /** Demo-Zugänge ernennen niemanden: Das würde Konten anlegen bzw. verraten, welche Adressen ein Konto haben. */
    private function keinDemo(): void
    {
        if (Session::istDemo()) {
            throw new FachFehler(t('Mit einem Demo-Zugang lassen sich keine Hauptkampfrichter ernennen.'));
        }
    }
}
