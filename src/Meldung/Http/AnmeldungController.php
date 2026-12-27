<?php

declare(strict_types=1);

namespace Wettkampf\Meldung\Http;

use Wettkampf\Kern\Girocode;
use Wettkampf\Kern\QrCode;
use Wettkampf\Identitaet\DojoKonten;
use Wettkampf\Identitaet\Konten;
use Wettkampf\Meldung\AnmeldungMails;
use Wettkampf\Meldung\AnmeldungService;
use Wettkampf\Meldung\Einladungen;
use Wettkampf\Meldung\DojoZugangBindung;
use Wettkampf\Turnier\SystemEinstellungen;
use Wettkampf\Meldung\CoachService;
use Wettkampf\Meldung\RechnungService;
use Wettkampf\Meldung\AnmeldungUngueltig;
use Wettkampf\Domain\FachFehler;
use Wettkampf\Kern\Http\NichtGefunden;
use Wettkampf\Kern\Http\Request;
use Wettkampf\Kern\Http\Response;
use Wettkampf\Kern\Drossel;
use Wettkampf\Kern\Http\Controller;
use Wettkampf\Kern\Http\Session;

/**
 * Online-Anmeldung der Dojos (öffentlich, mit Bearbeitungscode) und deren
 * Verwaltung durch die Wettkampfleitung (Einstellungen, Freigabe, Ablehnung). Ein angemeldetes
 * Coach-Konto meldet fest für sein Dojo; die Meldung erscheint dann unter „Meine Meldungen“.
 */
final class AnmeldungController extends Controller
{
    /** Höchstens so viele gespeicherte Meldungen bzw. Änderungen je Absender und Stunde (OWASP A06). */
    private const MAX_JE_STUNDE = 10;

    // --- öffentlich ---------------------------------------------------------------

    /** Anmeldeformular über den Anmeldelink mit Zufallsschlüssel. */
    public function melden(Request $request, string $schluessel): Response
    {
        return $this->formularSeite($this->turnier($this->perSchluessel($schluessel)), null, null);
    }

    /**
     * Alte Adresse /anmeldung/{nr} (fortlaufende Nummer, erratbar): nur die Turnierleitung wird zum Anmeldelink
     * weitergeleitet, für alle anderen gibt es das Formular hier nicht (mehr).
     */
    public function formular(Request $request, int $id): Response
    {
        if (Session::leitet($id) && $this->db->wert('SELECT 1 FROM turnier WHERE id = ?', [$id]) !== null) {
            return $this->weiter('melden/' . $this->service()->anmeldeSchluessel($id));
        }
        throw new NichtGefunden(t('Diese Anmeldeadresse gibt es nicht (mehr). Bitte den Anmeldelink des Ausrichters verwenden.'));
    }

    public function absenden(Request $request, string $schluessel): Response
    {
        $id = $this->perSchluessel($schluessel);
        $turnier = $this->turnier($id);
        $kontoAnlegen = $this->kontoMoeglich($turnier, null) !== null && $request->post('konto_anlegen') !== null;
        try {
            $this->einwilligungPruefen($request);
            $this->botPruefen($request);
            $this->bindungPruefen($id);
            $this->drossel()->pruefen($this->absender($request), self::MAX_JE_STUNDE, 3600);
            if ($kontoAnlegen) {
                $this->kontoVorpruefen($request);
            }
            $this->adressePruefen($request->text('email'));
            $code = $this->service()->einreichen($id, $request->post, null, Session::coachVerein());
            $this->drossel()->zaehlen($this->absender($request), 3600);
        } catch (AnmeldungUngueltig $f) {
            return $this->formularSeite($turnier, null, $request->post, $f->fehler);
        }
        $anmeldung = $this->perCode($id, $code);
        [$hinweis, $kontoId, $mailZusatz] = $this->konto($turnier, $anmeldung, $kontoAnlegen, $request);
        $mails = $this->mails();
        $bestaetigung = $this->app->adressbestaetigung();
        $einladung = $this->einladung($turnier, $request);
        $token = null;
        if ($mails !== null && !$this->eigeneAdresse($anmeldung)) {
            $token = $bestaetigung->beginnen($anmeldung, $kontoId, $einladung);
        } else {
            if ($mails !== null) {
                $bestaetigung->nachgewiesen($anmeldung);
            }
            if ($einladung !== null) {
                $bestaetigung->einwilligen($anmeldung, $einladung);
            }
        }
        $mailUnterwegs = $mails?->eingegangen($turnier, $anmeldung, $token, $mailZusatz);
        $this->erfolg(t('Vielen Dank – die Anmeldung ist eingegangen. Wie es weitergeht, zeigt der Bearbeitungsstand unten; die Zahlungsdaten stehen bei „Zahlungsaufforderung“.')
            . match ($mailUnterwegs) {
                true => $token === null
                    ? t(' Eine Bestätigung mit dem Bearbeitungslink ist per E-Mail unterwegs.')
                    : t(' Eine E-Mail mit Bestätigungslink ist unterwegs: Bitte bestätigen Sie damit Ihre Adresse – sonst erhalten Sie keine weiteren E-Mails zu dieser Anmeldung.'),
                false => t(' An diese E-Mail-Adresse gingen zuletzt sehr viele Mails, deshalb kommt keine Bestätigung. Bitte diese Übersicht speichern und den Bearbeitungslink aufbewahren.'),
                null => t(' Bitte diese Übersicht speichern und den Bearbeitungslink aufbewahren – darüber ist der Stand jederzeit abrufbar.'),
            } . $hinweis);
        return $this->weiter("anmeldung/$id/$code/uebersicht");
    }

    public function bearbeiten(Request $request, int $id, string $code): Response
    {
        $turnier = $this->turnier($id);
        return $this->formularSeite($turnier, $this->perCode($id, $code), null);
    }

    public function aendern(Request $request, int $id, string $code): Response
    {
        $turnier = $this->turnier($id);
        $anmeldung = $this->perCode($id, $code);
        try {
            $this->einwilligungPruefen($request);
            $this->botPruefen($request);
            $this->drossel()->pruefen($this->absender($request), self::MAX_JE_STUNDE, 3600);
            if (mb_strtolower($request->text('email')) !== mb_strtolower((string) $anmeldung['email'])) {
                $this->adressePruefen($request->text('email'));
            }
            $this->service()->einreichen($id, $request->post, $code);
            $this->drossel()->zaehlen($this->absender($request), 3600);
        } catch (AnmeldungUngueltig $f) {
            return $this->formularSeite($turnier, $anmeldung, $request->post, $f->fehler);
        }
        $neu = $this->perCode($id, $code);
        $mails = $this->mails();
        $bestaetigung = $this->app->adressbestaetigung();
        $einladung = $this->einladung($turnier, $request);
        $neueAdresse = $mails !== null && mb_strtolower((string) $neu['email']) !== mb_strtolower((string) $anmeldung['email']);
        if ($neueAdresse) {
            $mails->eingegangen($turnier, $neu, $bestaetigung->beginnen($neu, null, $einladung)); // enthält auch die Zahlungsaufforderung
        } else {
            if ($einladung !== null) {
                $bestaetigung->einwilligen($neu, $einladung);
            }
            if ((int) $neu['aufforderung_version'] !== (int) $anmeldung['aufforderung_version']) {
                $mails?->neueAufforderung($turnier, $neu);
            }
        }
        $this->erfolg(t('Änderungen gespeichert – hier die aktuelle Übersicht. Hat sich das Startgeld geändert, gilt die neue Version der Zahlungsaufforderung.')
            . ($neueAdresse ? t(' Bitte die neue E-Mail-Adresse über den Link in der E-Mail bestätigen.') : ''));
        return $this->weiter("anmeldung/$id/$code/uebersicht");
    }

    /** Druckbare Übersicht für das Dojo (per Bearbeitungscode). */
    public function uebersicht(Request $request, int $id, string $code): Response
    {
        $turnier = $this->turnier($id);
        $anmeldung = $this->perCode($id, $code);
        return $this->druckSeite($turnier, $anmeldung, url("anmeldung/$id/$code"), true);
    }

    /** Druckbare Übersicht für die Wettkampfleitung. */
    public function druck(Request $request, int $id, int $anmeldungid): Response
    {
        $turnier = $this->turnier($id);
        return $this->druckSeite($turnier, $this->service()->anmeldung($id, $anmeldungid), url("turnier/$id/anmeldung/$anmeldungid"));
    }

    /**
     * Rechnung zur Anmeldung für das Dojo (per Bearbeitungscode) – nur wenn das Turnier sie anbietet und die
     * Zahlung vollständig eingegangen ist; sonst genügt die Übersicht als Anmelde- und Zahlungsbestätigung.
     */
    public function rechnungDojo(Request $request, int $id, string $code): Response
    {
        $turnier = $this->turnier($id);
        $anmeldung = $this->perCode($id, $code);
        if (!$this->service()->einstellungen($turnier)['rechnung_fuer_dojos'] || !$this->service()->stand($anmeldung, $turnier)['bezahlt_voll']) {
            throw new NichtGefunden(t('Eine Rechnung gibt es für diese Anmeldung (noch) nicht – bei Bedarf bitte bei der Wettkampfleitung anfragen.'));
        }
        return $this->rechnungSeite($turnier, $anmeldung, url("anmeldung/$id/$code/uebersicht"));
    }

    // --- Wettkampfleitung ----------------------------------------------------------

    /** Rechnung zur Anmeldung auf Wunsch (auch vor der Zahlung, dann mit Zahlungsziel). */
    public function rechnung(Request $request, int $id, int $anmeldungid): Response
    {
        $turnier = $this->turnier($id);
        return $this->rechnungSeite($turnier, $this->service()->anmeldung($id, $anmeldungid), url("turnier/$id/anmeldung/$anmeldungid"));
    }

    public function zahlung(Request $request, int $id, int $anmeldungid): Response
    {
        $this->turnier($id);
        $vorher = $this->service()->anmeldung($id, $anmeldungid);
        $this->service()->zahlungErfassen($id, $anmeldungid, $request->text('betrag'), $request->text('datum'), $request->text('notiz'));
        $nachher = $this->service()->anmeldung($id, $anmeldungid);
        // Mehrfachklick bzw. nur Notiz geändert: keine weitere Mail an das Dojo
        if ((int) $vorher['bezahlt_cent'] === (int) $nachher['bezahlt_cent'] && $vorher['bezahlt_am'] === $nachher['bezahlt_am']) {
            $this->erfolg(t('Zahlungseingang gespeichert – Betrag und Datum sind unverändert.'));
            return $this->weiter("turnier/$id/anmeldung/$anmeldungid");
        }
        $verschickt = $this->mails()?->zahlungEingegangen($this->turnier($id), $nachher);
        $this->erfolg($verschickt === true
            ? t('Zahlungseingang erfasst – das Dojo sieht ihn auf seiner Anmeldeübersicht und erhält eine E-Mail.')
            : t('Zahlungseingang erfasst – das Dojo sieht ihn auf seiner Anmeldeübersicht.') . self::ohneMail($verschickt));
        return $this->weiter("turnier/$id/anmeldung/$anmeldungid");
    }

    public function zahlungZuruecknehmen(Request $request, int $id, int $anmeldungid): Response
    {
        $this->turnier($id);
        $this->service()->zahlungZuruecknehmen($id, $anmeldungid);
        $this->erfolg(t('Zahlungseingang zurückgenommen.'));
        return $this->weiter("turnier/$id/anmeldung/$anmeldungid");
    }

    public function index(Request $request, int $id): Response
    {
        $turnier = $this->turnier($id);
        $anmeldungen = $this->db->alle('SELECT * FROM anmeldung WHERE turnier_id = ? ORDER BY eingereicht_am DESC', [$id]);
        $service = $this->service();
        $unbestaetigt = $this->app->adressbestaetigung()->offeneImTurnier($id);
        foreach ($anmeldungen as &$a) {
            $a['email_offen'] = isset($unbestaetigt[(string) $a['uuid']]);
            $daten = json_decode((string) $a['daten'], true);
            $a['teilnehmer'] = count($daten['teilnehmer']);
            $a['teams'] = count($daten['teams']);
            $a['eigener_verein'] = $service->eigenerVerein($a, Session::coachVerein());
            $a['stand'] = $service->stand($a, $turnier);
        }
        unset($a);
        return $this->seite('anmeldung/index', [
            'turnier' => $turnier,
            'anmeldungen' => $anmeldungen,
            'einstellungen' => $service->einstellungen($turnier),
            'geschlossen' => $service->geschlossenGrund($turnier),
            'antraegeOffen' => (new CoachService($this->db))->offeneAntraege($id),
            'anmeldelink' => url('melden/' . $service->anmeldeSchluessel($id)),
            'aktiv' => 'anmeldungen',
        ]);
    }

    /** Neuer Anmeldelink, der bisherige gilt nicht mehr. */
    public function linkErneuern(Request $request, int $id): Response
    {
        $this->turnier($id);
        $this->service()->schluesselErneuern($id);
        $this->erfolg(t('Neuer Anmeldelink erzeugt – der bisherige gilt nicht mehr. Bereits abgeschickte Anmeldungen und ihre Bearbeitungslinks bleiben gültig.'));
        return $this->weiter("turnier/$id/anmeldungen");
    }

    public function einstellungen(Request $request, int $id): Response
    {
        $this->turnier($id);
        $this->service()->einstellungenSpeichern($id, $request->post);
        $this->erfolg(t('Einstellungen der Anmeldung gespeichert.'));
        return $this->weiterNach($request, "turnier/$id/anmeldungen");
    }

    public function detail(Request $request, int $id, int $anmeldungid): Response
    {
        $turnier = $this->turnier($id);
        $anmeldung = $this->service()->anmeldung($id, $anmeldungid);
        return $this->seite('anmeldung/detail', $this->ansicht($turnier, $anmeldung) + [
            'aktiv' => 'anmeldungen',
            'zahlungVorFreigabe' => $this->service()->einstellungen($turnier)['zahlung_vor_freigabe'],
            'konten' => (new Konten($this->db))->zurAnmeldung((string) $anmeldung['uuid']),
            'eigenerVerein' => $this->service()->eigenerVerein($anmeldung, Session::coachVerein()),
            'emailOffen' => $this->app->adressbestaetigung()->offen($anmeldung),
        ]);
    }

    public function freigeben(Request $request, int $id, int $anmeldungid): Response
    {
        $turnier = $this->turnier($id);
        $hinweise = $this->service()->freigeben($id, $anmeldungid, $request->post('konto_zuordnen') !== null);
        $verschickt = $this->mails()?->freigegeben($turnier, $this->service()->anmeldung($id, $anmeldungid));
        $this->erfolg(t('Anmeldung freigegeben – Teilnehmer und Teams wurden übernommen und den Klassen zugeordnet.')
            . ($hinweise ? t(' Hinweise: {hinweise}', ['hinweise' => implode(' · ', $hinweise)]) : '') . self::ohneMail($verschickt));
        return $this->weiter("turnier/$id/anmeldung/$anmeldungid");
    }

    public function ablehnen(Request $request, int $id, int $anmeldungid): Response
    {
        $this->turnier($id);
        $this->service()->ablehnen($id, $anmeldungid, $request->text('grund'));
        $verschickt = $this->mails()?->abgelehnt($this->turnier($id), $this->service()->anmeldung($id, $anmeldungid));
        $this->erfolg(t('Anmeldung abgelehnt.') . self::ohneMail($verschickt));
        return $this->weiter("turnier/$id/anmeldung/$anmeldungid");
    }

    public function oeffnen(Request $request, int $id, int $anmeldungid): Response
    {
        $this->turnier($id);
        $this->service()->wiederOeffnen($id, $anmeldungid);
        $this->erfolg(t('Anmeldung wieder geöffnet – das Dojo kann sie ändern.'));
        return $this->weiter("turnier/$id/anmeldung/$anmeldungid");
    }

    // --- Hilfen ------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $turnier
     * @param array<string, mixed> $anmeldung
     */
    private function druckSeite(array $turnier, array $anmeldung, string $zurueck, bool $fuerDojo = false): Response
    {
        $service = $this->service();
        $einstellungen = $service->einstellungen($turnier);
        $stand = $service->stand($anmeldung, $turnier);
        return $this->seite('anmeldung/druck', $this->ansicht($turnier, $anmeldung) + [
            'einstellungen' => $einstellungen,
            'rechnungLink' => $einstellungen['rechnung_fuer_dojos'] && $stand['bezahlt_voll'] && $fuerDojo
                ? url("anmeldung/{$turnier['id']}/{$anmeldung['code']}/rechnung") : null,
            'bearbeitbar' => $anmeldung['status'] === 'eingereicht' && $service->geschlossenGrund($turnier) === null,
            'zurueck' => $zurueck,
            'fuerDojo' => $fuerDojo,
            'bestaetigungZiel' => $fuerDojo && $this->app->postausgang() !== null && $this->app->adressbestaetigung()->offen($anmeldung)
                ? url("anmeldung/{$turnier['id']}/{$anmeldung['code']}/bestaetigung") : null,
            'rechnungLeitung' => $fuerDojo ? null : url("turnier/{$turnier['id']}/anmeldung/{$anmeldung['id']}/rechnung"),
        ]);
    }

    /**
     * @param array<string, mixed> $turnier
     * @param array<string, mixed> $anmeldung
     */
    private function rechnungSeite(array $turnier, array $anmeldung, string $zurueck): Response
    {
        $blatt = (new RechnungService($this->db))->anmeldungRechnung($turnier, $anmeldung);
        return Response::html($this->app->view->render('anmeldung/rechnung', ['blatt' => $blatt, 'zurueck' => $zurueck]));
    }

    /** Ein angemeldeter, an ein anderes Turnier gebundener Dojo-Zugang meldet hier nicht (DojoZugangBindung). */
    private function bindungPruefen(int $turnierId): void
    {
        $text = $this->bindungHinweis($turnierId);
        if ($text !== null) {
            throw new AnmeldungUngueltig([$text]);
        }
    }

    private function bindungHinweis(int $turnierId): ?string
    {
        $konto = Session::benutzer()['id'] ?? null;
        $bindung = new DojoZugangBindung($this->db);
        if ($konto === null || $bindung->erlaubt((int) $konto, $turnierId)) {
            return null;
        }
        return t('Sie sind mit einem Dojo-Zugang angemeldet, der nur für „{turniere}“ gilt. Für dieses Turnier bitte abmelden und ohne Anmeldung melden (auf Wunsch mit neuem Zugang über eine andere E-Mail-Adresse).', ['turniere' => $bindung->namen((int) $konto)]);
    }

    /** E-Mails zum Bearbeitungsstand; null ohne eingerichteten Versand. */
    private function mails(): ?AnmeldungMails
    {
        $post = $this->app->postausgang();
        return $post === null ? null : new AnmeldungMails($this->db, $post, $this->app->adressbestaetigung());
    }

    /** Zusatz für die Leitung, wenn die Mail an das Dojo ausfiel (false = Adresse nicht bestätigt, null = kein Versand eingerichtet). */
    private static function ohneMail(?bool $verschickt): string
    {
        return $verschickt === false ? t(' Das Dojo erhält keine E-Mail, weil es seine Adresse noch nicht bestätigt hat.') : '';
    }

    /** Tippfehler in der Domain vor dem ersten Versand abfangen (Format prüft AnmeldungService). */
    private function adressePruefen(string $email): void
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false && !$this->app->mailEmpfangsfaehig($email)) {
            throw new AnmeldungUngueltig([t('Die Adresse „{email}“ kann keine E-Mails empfangen – bitte die Schreibweise nach dem @ prüfen.', ['email' => $email])]);
        }
    }

    /**
     * Anmeldung mit dem eigenen Konto und dessen Adresse: schon nachgewiesen. Demo-Zugänge haben keine echte Adresse.
     *
     * @param array<string, mixed> $anmeldung
     */
    private function eigeneAdresse(array $anmeldung): bool
    {
        $ich = Session::benutzer()['id'] ?? null;
        return $ich !== null && !Session::istDemo()
            && $this->db->wert('SELECT email FROM benutzer WHERE id = ?', [$ich]) === Konten::email((string) $anmeldung['email']);
    }

    /** Bot-Schutz des öffentlichen Formulars; ein Verdacht kommt als Formularfehler (Eingaben bleiben erhalten). */
    private function botPruefen(Request $request): void
    {
        try {
            $this->app->botSchutz()->pruefen($request->post, 'anmeldung');
        } catch (FachFehler $f) {
            throw new AnmeldungUngueltig([$f->getMessage()]);
        }
    }

    /**
     * Kann zu dieser Anmeldung ein Dojo-Zugang angelegt werden? Nur neu, nicht angemeldet, mit E-Mail-Versand.
     *
     * @param array<string, mixed> $turnier
     * @param array<string, mixed>|null $anmeldung
     * @return string|null Ablaufdatum des Zugangs (Y-m-d) bzw. null
     */
    private function kontoMoeglich(array $turnier, ?array $anmeldung): ?string
    {
        if ($anmeldung !== null || Session::benutzer() !== null || $this->app->postausgang() === null) {
            return null;
        }
        return (new SystemEinstellungen($this->db))->kontoAblauf((string) $turnier['datum']);
    }

    /** Angaben zum Zugang vor dem Speichern prüfen – sonst wäre die Anmeldung gespeichert, der Zugang aber nicht. */
    private function kontoVorpruefen(Request $request): void
    {
        $fehler = [];
        if ($request->text('konto_vorname') === '' || $request->text('konto_nachname') === '') {
            $fehler[] = t('Zugang: bitte Vor- und Nachname angeben.');
        }
        $passwort = text_wert($request->post('konto_passwort', ''));
        try {
            Konten::passwortPruefen($passwort);
        } catch (FachFehler $f) {
            $fehler[] = t('Zugang: {fehler}', ['fehler' => $f->getMessage()]);
        }
        if ($passwort !== text_wert($request->post('konto_passwort2', ''))) {
            $fehler[] = t('Zugang: Die beiden Passwörter stimmen nicht überein.');
        }
        if ($fehler !== []) {
            throw new AnmeldungUngueltig($fehler);
        }
    }

    /**
     * Nach dem Absenden: angemeldetes Konto verknüpfen (und dessen Zugang verlängern) bzw. neuen Zugang anlegen.
     *
     * @param array<string, mixed> $turnier
     * @param array<string, mixed> $anmeldung
     * @return array{string, int|null, string} Zusatz für die Erfolgsmeldung, neuer Zugang, Hinweis für die Mail
     */
    private function konto(array $turnier, array $anmeldung, bool $anlegen, Request $request): array
    {
        $konten = new DojoKonten($this->db);
        $ablauf = (new SystemEinstellungen($this->db))->kontoAblauf((string) $turnier['datum']);
        $ich = Session::benutzer()['id'] ?? null;
        if ($ich !== null) {
            $konten->verknuepfen((int) $ich, (string) $anmeldung['uuid']);
            $konten->verlaengern((int) $ich, $ablauf);
            return ['', null, ''];
        }
        $post = $this->app->postausgang();
        if (!$anlegen || $post === null) {
            return ['', null, ''];
        }
        try {
            ['konto' => $kontoId, 'mail' => $mail] = $konten->anlegenFuerAnmeldung($request->post, (string) $anmeldung['email'], (string) $anmeldung['uuid'], $ablauf, (string) $turnier['name'], $post);
        } catch (FachFehler $f) {
            return [t(' Der Zugang konnte nicht angelegt werden: {fehler}', ['fehler' => $f->getMessage()]), null, ''];
        }
        return [t(' Auch der Zugang ist erst nach der Bestätigung nutzbar.'), $kontoId, $mail];
    }

    private function service(): AnmeldungService
    {
        return new AnmeldungService($this->db);
    }

    private function drossel(): Drossel
    {
        return new Drossel($this->db);
    }

    /** Absender für die Drosselung: Coach-Konto bzw. IP-Adresse. */
    private function absender(Request $request): string
    {
        $konto = Session::benutzer()['id'] ?? null;
        return 'anmeldung:' . ($konto !== null ? 'konto:' . $konto : 'ip:' . $this->app->clientAnschluss($request));
    }

    /** @return array<string, mixed> */
    private function perCode(int $id, string $code): array
    {
        return $this->service()->perCode($id, $code) ?? throw new NichtGefunden(t('Anmeldung nicht gefunden – bitte den Link prüfen.'));
    }

    private function perSchluessel(string $schluessel): int
    {
        return $this->service()->turnierPerSchluessel($schluessel)
            ?? throw new NichtGefunden(t('Diesen Anmeldelink gibt es nicht (mehr). Bitte den aktuellen Link beim Ausrichter erfragen.'));
    }

    /**
     * Angaben zur freiwilligen Einwilligung in Einladungen bzw. null (nur wenn angeboten und angekreuzt; nicht ankreuzen widerruft nichts).
     *
     * @param array<string, mixed> $turnier
     * @return array<string, string>|null
     */
    private function einladung(array $turnier, Request $request): ?array
    {
        return Einladungen::angeboten($turnier) && $request->post('einladungen') !== null
            ? Einladungen::angaben($request->text('ansprechpartner'), $request->text('dojo'), $turnier) : null;
    }

    private function einwilligungPruefen(Request $request): void
    {
        if ($request->text('webseite') !== '') {
            throw new FachFehler(t('Anmeldung konnte nicht gespeichert werden.')); // Spam-Falle
        }
        if ($request->post('einwilligung') === null) {
            throw new AnmeldungUngueltig([t('Bitte bestätigen, dass die Starter bzw. Erziehungsberechtigten über die Datenschutzhinweise informiert wurden.')]);
        }
    }

    /**
     * @param array<string, mixed> $turnier
     * @param array<string, mixed> $anmeldung
     * @return array<string, mixed>
     */
    private function ansicht(array $turnier, array $anmeldung): array
    {
        $daten = json_decode((string) $anmeldung['daten'], true);
        $service = $this->service();
        $rechnung = new RechnungService($this->db);
        $stand = $service->stand($anmeldung, $turnier);
        $zahlung = $rechnung->einstellungen($turnier) + ['nummer' => $rechnung->nummerAnmeldung($turnier, (int) $anmeldung['id'])];
        // Überweisungs-QR-Code (GiroCode) für Banking-Apps – nur mit Empfänger und gültiger IBAN
        $giro = $stand['offen'] > 0
            ? Girocode::nutzdaten($zahlung['absender'], $zahlung['bank'], $stand['offen'], $zahlung['nummer'] . ' ' . $anmeldung['dojo'])
            : null;
        return [
            'turnier' => $turnier,
            'anmeldung' => $anmeldung,
            'stand' => $stand,
            'zahlungsangaben' => $zahlung,
            'girocode' => $giro === null ? null : QrCode::svg($giro),
            'angaben' => $daten,
            'preis' => $service->preis($service->einstellungen($turnier), $daten),
        ];
    }

    /**
     * Formular (neu oder per Code) bzw. schreibgeschützte Übersicht, wenn die
     * Anmeldung nicht mehr geändert werden kann.
     *
     * @param array<string, mixed> $turnier
     * @param array<string, mixed>|null $anmeldung
     * @param array<string, mixed>|null $eingabe
     * @param list<string> $fehler
     */
    private function formularSeite(array $turnier, ?array $anmeldung, ?array $eingabe, array $fehler = []): Response
    {
        $service = $this->service();
        $geschlossen = $service->geschlossenGrund($turnier);
        $bearbeitbar = $geschlossen === null && ($anmeldung === null || $anmeldung['status'] === 'eingereicht');
        $werte = $eingabe ?? ($anmeldung !== null ? AnmeldungService::formularWerte($anmeldung) : $this->coachVorgaben());
        // Meldung eines Coach-Kontos: Dojo fest (Name aus den Stammdaten)
        $vereinId = $anmeldung !== null && $anmeldung['verein_id'] !== null ? (int) $anmeldung['verein_id'] : ($anmeldung === null ? Session::coachVerein() : null);
        $festesDojo = $vereinId === null ? null : $this->db->wert('SELECT name FROM verein WHERE id = ?', [$vereinId]);
        $einstellungen = $service->einstellungen($turnier);
        return $this->seite('anmeldung/formular', [
            'formularZiel' => $anmeldung !== null
                ? url("anmeldung/{$turnier['id']}/{$anmeldung['code']}")
                : url('melden/' . $service->anmeldeSchluessel((int) $turnier['id'])),
            'einladungAngebot' => $bearbeitbar && Einladungen::angeboten($turnier),
            'datenschutzLink' => url('melden/' . $service->anmeldeSchluessel((int) $turnier['id']) . '/datenschutz'),
            // Ausschreibung (Modul Ausschreibung) nur verlinken, wenn die Leitung sie freigegeben hat
            'ausschreibungLink' => !empty(((json_decode((string) ($turnier['einstellungen'] ?? ''), true) ?: [])['ausschreibung'] ?? [])['oeffentlich'] ?? false)
                ? url('melden/' . $service->anmeldeSchluessel((int) $turnier['id']) . '/ausschreibung') : null,
            'botschutz' => $bearbeitbar ? $this->app->botSchutz()->felder('anmeldung') : '',
            'bindungHinweis' => $anmeldung === null ? $this->bindungHinweis((int) $turnier['id']) : null,
            'kontoBis' => $bearbeitbar ? $this->kontoMoeglich($turnier, $anmeldung) : null,
            'kontoMonate' => (new SystemEinstellungen($this->db))->kontoMonate(),
            'angemeldetAls' => Session::benutzer() !== null ? (string) ($this->db->wert('SELECT email FROM benutzer WHERE id = ?', [(int) Session::benutzer()['id']]) ?? '') : null,
            'einstellungen' => $einstellungen,
            'preisFormular' => $service->preis($einstellungen, $service->normalisieren($werte)['daten']),
            'geschlossen' => $geschlossen,
            'bearbeitbar' => $bearbeitbar,
            'werte' => $werte,
            'fehler' => $fehler,
            'festesDojo' => is_string($festesDojo) ? $festesDojo : null,
        ] + ($anmeldung !== null ? $this->ansicht($turnier, $anmeldung) : ['turnier' => $turnier, 'anmeldung' => null]));
    }

    /**
     * Vorbelegung des Formulars für ein angemeldetes Coach-Konto (Ansprechperson, E-Mail, Telefon).
     *
     * @return array<string, mixed>
     */
    private function coachVorgaben(): array
    {
        $konto = Session::coachVerein() === null ? null
            : $this->db->eine('SELECT name, email, telefon FROM benutzer WHERE id = ?', [(int) (Session::benutzer()['id'] ?? 0)]);
        return $konto === null ? [] : ['ansprechpartner' => $konto['name'], 'email' => $konto['email'], 'telefon' => $konto['telefon'] ?? ''];
    }
}
