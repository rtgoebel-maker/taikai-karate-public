<?php

declare(strict_types=1);

namespace Wettkampf\Meldung\Http;

use Wettkampf\Domain\FachFehler;
use Wettkampf\Kern\Drossel;
use Wettkampf\Kern\Http\Controller;
use Wettkampf\Kern\Http\NichtGefunden;
use Wettkampf\Kern\Http\Request;
use Wettkampf\Kern\Http\Response;
use Wettkampf\Meldung\AnmeldungMails;
use Wettkampf\Meldung\AnmeldungService;

/**
 * E-Mail-Adresse einer Online-Anmeldung bestätigen (öffentlich, zweistufig: GET zeigt nur, POST bestätigt –
 * Virenscanner und Link-Vorschauen öffnen Links von selbst).
 */
final class BestaetigungController extends Controller
{
    public function frage(Request $request, string $token): Response
    {
        $b = $this->app->adressbestaetigung()->perToken($token) ?? throw self::ungueltig();
        $a = $b['anmeldung'];
        if ($b['bestaetigt']) {
            return $this->weiter("anmeldung/{$a['turnier_id']}/{$a['code']}/uebersicht");
        }
        $turnier = $this->turnier((int) $a['turnier_id']);
        $punkte = [t('Online-Anmeldung zu „{turnier}“ – Sie erhalten E-Mails zu Zahlung und Freigabe', ['turnier' => $turnier['name']])];
        if ($b['konto'] !== null) {
            $punkte[] = t('Dojo-Zugang – Sie können sich danach mit dieser Adresse und Ihrem Passwort anmelden');
        }
        if ($b['einladung'] !== null) {
            $punkte[] = t('Einladungen zu künftigen Turnieren des Veranstalters per E-Mail (freiwillig, jederzeit widerrufbar)');
        }
        return Response::html($this->app->view->render('auth/bestaetigen', [
            'email' => $b['email'], 'punkte' => $punkte, 'ziel' => url("anmeldung-bestaetigen/$token"),
        ]));
    }

    public function bestaetigen(Request $request, string $token): Response
    {
        $a = $this->app->adressbestaetigung()->bestaetigen($token) ?? throw self::ungueltig();
        $this->erfolg(t('Danke – die E-Mail-Adresse ist bestätigt. Hier sehen Sie den aktuellen Bearbeitungsstand.'));
        return $this->weiter("anmeldung/{$a['turnier_id']}/{$a['code']}/uebersicht");
    }

    /** Neuen Bestätigungslink schicken (Anmeldeübersicht des Dojos). */
    public function erneut(Request $request, int $id, string $code): Response
    {
        $turnier = $this->turnier($id);
        $a = (new AnmeldungService($this->db))->perCode($id, $code) ?? throw new NichtGefunden(t('Anmeldung nicht gefunden – bitte den Link prüfen.'));
        $post = $this->app->postausgang();
        $bestaetigung = $this->app->adressbestaetigung();
        if ($post !== null && $bestaetigung->offen($a)) {
            $drossel = new Drossel($this->db);
            $ziel = 'bestaetigung:' . $this->app->clientAnschluss($request);
            $drossel->pruefen($ziel, 10, 3600);
            $drossel->zaehlen($ziel, 3600);
            // ohne neue Mail muss der bisherige Link gültig bleiben
            $this->db->transaktion(function () use ($bestaetigung, $post, $turnier, $a): void {
                if (!(new AnmeldungMails($this->db, $post, $bestaetigung))->eingegangen($turnier, $a, $bestaetigung->erneut($a))) {
                    throw new FachFehler(t('An diese E-Mail-Adresse gingen zuletzt sehr viele Mails. Bitte in einer Stunde erneut versuchen.'));
                }
            });
            $this->erfolg(t('Ein neuer Bestätigungslink ist per E-Mail unterwegs; der bisherige gilt nicht mehr.'));
        }
        return $this->weiter("anmeldung/$id/$code/uebersicht");
    }

    private static function ungueltig(): NichtGefunden
    {
        return new NichtGefunden(t('Dieser Bestätigungslink ist ungültig oder durch einen neueren ersetzt. Einen neuen Link gibt es auf der Anmeldeübersicht.'));
    }
}
