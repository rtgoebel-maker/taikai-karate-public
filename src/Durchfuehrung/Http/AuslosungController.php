<?php

declare(strict_types=1);

namespace Wettkampf\Durchfuehrung\Http;

use Wettkampf\Domain\FachFehler;
use Wettkampf\Domain\TurnierPhase;
use Wettkampf\Durchfuehrung\AuslosungService;
use Wettkampf\Kern\Http\NichtGefunden;
use Wettkampf\Kern\Http\Request;
use Wettkampf\Kern\Http\Response;
use Wettkampf\Kern\Http\Controller;

final class AuslosungController extends Controller
{
    public function auslosen(Request $request, int $id, int $klasseid): Response
    {
        $this->turnier($id);
        $seed = $request->text('seed');
        (new AuslosungService($this->db))->auslosen($id, $klasseid, $seed !== '' ? $seed : null);
        $this->erfolg(t('Klasse ausgelost.'));
        return $this->weiter("turnier/$id/klasse/$klasseid");
    }

    public function zuruecknehmen(Request $request, int $id, int $klasseid): Response
    {
        $this->turnier($id);
        (new AuslosungService($this->db))->zuruecknehmen($id, $klasseid);
        $this->erfolg(t('Auslosung zurückgenommen. Die Klasse ist wieder offen.'));
        return $this->weiter("turnier/$id/klasse/$klasseid");
    }

    /** Laufende bzw. unterbrochene Gruppe abbrechen (Ergebnisse verwerfen), damit Teilnehmer ergänzt und neu ausgelost werden kann. */
    public function abbrechen(Request $request, int $id, int $klasseid): Response
    {
        $turnier = $this->turnier($id);
        if (TurnierPhase::von($turnier) === TurnierPhase::ABGESCHLOSSEN) {
            throw new FachFehler(t('Das Turnier ist abgeschlossen – Ergebnisse sind gesperrt.'));
        }
        $code = (string) ($this->db->wert('SELECT code FROM klasse WHERE id = ? AND turnier_id = ?', [$klasseid, $id])
            ?? throw new NichtGefunden(t('Klasse nicht gefunden.')));
        if ($request->post('bestaetigt') === null) {
            throw new FachFehler(t('Bitte bestätigen, dass alle Ergebnisse dieser Gruppe verworfen werden.'));
        }
        $n = (new AuslosungService($this->db))->abbrechen($id, $klasseid, $request->text('grund'));
        $this->erfolg(t('Gruppe {code} abgebrochen – {n} Ergebnisse verworfen. Teilnehmer können jetzt ergänzt und die Gruppe neu ausgelost werden.', ['code' => $code, 'n' => $n]));
        return $this->weiter("turnier/$id/klasse/$klasseid");
    }

    public function alle(Request $request, int $id): Response
    {
        $this->turnier($id);
        $anzahl = (new AuslosungService($this->db))->alleAuslosen($id);
        $this->erfolg(t('{n} Klassen ausgelost.', ['n' => $anzahl]));
        return $this->weiter("turnier/$id/klassen");
    }

    /** Protokoll aller Auslosungen einer Klasse (Seed, Zeitpunkt, Ergebnis). */
    public function protokoll(Request $request, int $id, int $klasseid): Response
    {
        $turnier = $this->turnier($id);
        $klasse = $this->db->eine('SELECT * FROM klasse WHERE id = ? AND turnier_id = ?', [$klasseid, $id])
            ?? throw new NichtGefunden(t('Klasse nicht gefunden.'));
        $auslosungen = $this->db->alle('SELECT * FROM auslosung WHERE klasse_id = ? ORDER BY id DESC', [$klasseid]);
        return $this->seite('klasse/protokoll', compact('turnier', 'klasse', 'auslosungen') + ['aktiv' => 'klassen']);
    }
}
