<?php

declare(strict_types=1);

namespace Wettkampf\Betrieb\Http;

use Wettkampf\Betrieb\TurnierAssistent;
use Wettkampf\Durchfuehrung\AusrufService;
use Wettkampf\Durchfuehrung\KlassenVorlagenService;
use Wettkampf\Kern\Http\Controller;
use Wettkampf\Kern\Http\NichtGefunden;
use Wettkampf\Kern\Http\Request;
use Wettkampf\Kern\Http\Response;
use Wettkampf\Kern\Http\Session;
use Wettkampf\Meldung\AnmeldungService;
use Wettkampf\Meldung\CoachService;
use Wettkampf\Meldung\RechnungService;

/** Einrichtungs-Assistent eines Turniers (Turnierleitung): ein Schritt je Seite, speichert über die üblichen Formulare. */
final class AssistentController extends Controller
{
    /** Assistent fortsetzen: erster noch offener Schritt. */
    public function index(Request $request, int $id): Response
    {
        $this->turnier($id);
        return $this->weiter("turnier/$id/assistent/" . (new TurnierAssistent($this->db))->ersterOffener($id));
    }

    public function schritt(Request $request, int $id, string $schritt): Response
    {
        $turnier = $this->turnier($id);
        if (!TurnierAssistent::gueltig($schritt)) {
            throw new NichtGefunden(t('Diesen Schritt gibt es nicht.'));
        }
        $daten = [
            'turnier' => $turnier,
            'schritt' => $schritt,
            'stand' => (new TurnierAssistent($this->db))->stand($id),
            'naechster' => TurnierAssistent::naechster($schritt),
            'vorheriger' => TurnierAssistent::vorheriger($schritt),
            'aktiv' => 'uebersicht',
        ];
        $daten += match ($schritt) {
            'klassen' => [
                'vorlagen' => (new KlassenVorlagenService($this->db))->auswahl((int) (Session::benutzer()['id'] ?? 0), Session::istDemo()),
                'klassen' => (int) $this->db->wert("SELECT COUNT(*) FROM klasse WHERE turnier_id = ? AND status <> 'zusammengelegt'", [$id]),
            ],
            'tatamis' => [
                'tatamis' => $this->db->alle('SELECT * FROM tatami WHERE turnier_id = ? ORDER BY nummer', [$id]),
                'akaSeite' => AusrufService::akaSeite($turnier),
                'uhr' => AusrufService::kampfuhr($turnier),
            ],
            'anmeldung' => ['einstellungen' => (new AnmeldungService($this->db))->einstellungen($turnier)],
            'zahlung' => ['zahlung' => (new RechnungService($this->db))->einstellungen($turnier)],
            'portal' => ['coach' => CoachService::einstellungen($turnier)],
            'datenschutz' => ['vorlagen' => array_values(array_filter(
                $this->db->alle('SELECT id, name, datum, einstellungen FROM turnier WHERE id <> ? ORDER BY datum DESC, id DESC', [$id]),
                static fn(array $t): bool => \Wettkampf\Kern\Http\Session::leitet((int) $t['id'])
                    && isset((json_decode((string) ($t['einstellungen'] ?? ''), true) ?: [])['datenschutz']['loeschfrist_wochen']),
            ))],
            default => [],
        };
        return $this->seite('assistent/schritt', $daten);
    }
}
