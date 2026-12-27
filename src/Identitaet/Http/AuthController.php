<?php

declare(strict_types=1);

namespace Wettkampf\Identitaet\Http;

use Wettkampf\Identitaet\AnmeldeSchutz;
use Wettkampf\Identitaet\Einrichtung;
use Wettkampf\Identitaet\DojoKonten;
use Wettkampf\Identitaet\Konten;
use Wettkampf\Identitaet\KontoVertrauen;
use Wettkampf\Identitaet\ZweiterFaktor;
use Wettkampf\Kern\Drossel;
use Wettkampf\Kern\Mail\Postausgang;
use Wettkampf\Kern\QrCode;
use Wettkampf\Kern\Totp;
use Wettkampf\Kern\Protokoll;
use Wettkampf\Domain\FachFehler;
use Wettkampf\Kern\Http\Request;
use Wettkampf\Kern\Http\Response;
use Wettkampf\Kern\Http\Session;
use Wettkampf\Kern\Http\Controller;

final class AuthController extends Controller
{
    /** Höchstens so viele Anmeldecodes per E-Mail je Konto in CODE_MAIL_SEKUNDEN (Login und „Neuer Code“ zusammen). */
    private const CODE_MAILS = 5;
    /** Demo-Zugänge teilt sich oft eine ganze Schulungsgruppe */
    private const CODE_MAILS_DEMO = 40;
    private const CODE_MAIL_SEKUNDEN = 900;

    /** bcrypt-Hash eines Passworts, das zu keinem Konto gehört (nur für gleiche Antwortzeit beim Login) */

    public function setupFormular(Request $request): Response
    {
        $einrichtung = $this->einrichtung();
        if (!$einrichtung->offen()) {
            return $this->weiter('login');
        }
        $codeNoetig = !Einrichtung::lokalerServer();
        if ($codeNoetig) {
            $einrichtung->code(); // Datei anlegen, damit sie auf dem Server zu finden ist
        }
        return $this->seite('auth/setup', ['codeNoetig' => $codeNoetig]);
    }

    public function setup(Request $request): Response
    {
        $einrichtung = $this->einrichtung();
        if (!$einrichtung->offen()) {
            return $this->weiter('login');
        }
        if (!Einrichtung::lokalerServer()) {
            $schutz = new AnmeldeSchutz($this->db);
            $ip = $this->app->clientIp($request);
            $schutz->pruefen('setup', $ip);
            if (!$einrichtung->codePasst($request->text('code'))) {
                $schutz->fehlschlag('setup', $ip);
                throw new FachFehler(t('Der Einrichtungscode ist falsch. Er steht in der Datei data/einrichtung.token auf dem Server.'));
            }
            $schutz->erfolg('setup', $ip);
        }
        $passwort = text_wert($request->post('passwort', ''));
        if ($passwort !== $request->post('passwort2')) {
            throw new FachFehler(t('Die Passwörter stimmen nicht überein.'));
        }
        // erstes Konto = globale Administration
        $id = (new Konten($this->db))->anlegen($request->post, $passwort, true);
        $einrichtung->abschliessen();
        $rechte = (new Konten($this->db))->rechte($id) ?? throw new \RuntimeException('Konto fehlt nach dem Anlegen.');
        Session::anmelden($id, $rechte['name'], true, [], $rechte['verein']);
        Session::passwortMerken((new Konten($this->db))->passwortHash($id));
        (new Konten($this->db))->anmeldungMerken($id, $this->app->clientIp($request));
        (new Protokoll($this->db))->eintragen(null, 'benutzer', $id, 'eingerichtet');
        $this->erfolg(t('Einrichtung abgeschlossen. Willkommen!'));
        return $this->weiter('/');
    }

    public function loginFormular(Request $request): Response
    {
        return $this->seite('auth/login', [
            'zurueck' => $request->text('zurueck'),
            'botschutz' => $this->app->botSchutz()->felder('login'),
            'mailAktiv' => $this->app->postausgang() !== null,
        ]);
    }

    public function login(Request $request): Response
    {
        $schutz = new AnmeldeSchutz($this->db);
        $konten = new Konten($this->db);
        $this->app->botSchutz()->pruefen($request->post, 'login', 1);
        $email = Konten::email($request->text('login'));
        $ziel = 'login:' . $email;
        $ip = $this->app->clientIp($request);
        $schutz->pruefen($ziel, $ip);
        $benutzer = $konten->perEmail($email);
        // Auch ohne passendes Konto einen Hash prüfen: gleiche Antwortzeit, E-Mail nicht per Zeitmessung erkennbar
        $passwortOk = password_verify(text_wert($request->post('passwort', '')), $benutzer['passwort_hash'] ?? Konten::KEIN_KONTO_HASH);
        if ($benutzer === null || !$passwortOk) {
            $schutz->fehlschlag($ziel, $ip);
            throw new FachFehler(t('E-Mail oder Passwort ist falsch.'));
        }
        $schutz->erfolg($ziel, $ip);
        if ((int) ($benutzer['bestaetigung_offen'] ?? 0)) {
            throw new FachFehler(t('Bitte zuerst die E-Mail-Adresse bestätigen – den Link haben Sie per E-Mail erhalten. Einen neuen Link gibt es unter „Passwort vergessen“.'));
        }
        $rechte = $konten->rechte((int) $benutzer['id']) ?? throw new FachFehler(t('E-Mail oder Passwort ist falsch.'));
        $istLeitung = $rechte['admin'] || $rechte['turniere'] !== [] || $rechte['demo'];
        // selbst angelegtes Dojo-Konto (Online-Anmeldung) sieht vor der Zuordnung zum Dojo seine eigenen Meldungen
        $selbstAngelegt = $benutzer['ablauf_am'] !== null;
        if (!$istLeitung && $rechte['verein'] === null && $rechte['kampfgericht'] === [] && !$selbstAngelegt) {
            throw new FachFehler(t('Für dieses Konto ist noch kein Bereich freigeschaltet. Die Administration kann ihm ein Dojo zuordnen oder eine Turnierleitung es einem Turnier.'));
        }
        $zurueck = self::internerPfad($request->text('zurueck'));
        $id = (int) $benutzer['id'];
        // Zweiter Faktor (Notschalter: 'mfa' => false in config.php): App, sonst bei Pflicht Code per E-Mail, sonst App einrichten
        if ($this->app->zweiterFaktorAktiv() && !(new KontoVertrauen($this->db))->vertraut($id)) {
            if ($this->app->authenticatorApp()->aktiv($id)) {
                ZweiterFaktor::warten($id, $zurueck, 'app');
                ZweiterFaktor::passwortMerken((string) $benutzer['passwort_hash']);
                return $this->weiter('login/code');
            }
            // Demo-Zugang: Code per E-Mail, sobald ein Mailserver eingerichtet ist; ohne Mailserver keine Pflicht – sein Konto
            // ist nicht änderbar, eine Authenticator-App ließe sich also nicht einrichten
            if ($this->app->zweiterFaktorPflicht() && (!$rechte['demo'] || $this->app->postausgang() !== null)) {
                $email = (string) ($benutzer['email'] ?? '');
                if ($this->app->postausgang() !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                    $this->codeSenden($id, $email, $rechte['name'], $zurueck);
                    ZweiterFaktor::passwortMerken((string) $benutzer['passwort_hash']);
                    return $this->weiter('login/code');
                }
                ZweiterFaktor::warten($id, $zurueck, 'einrichten');
                ZweiterFaktor::passwortMerken((string) $benutzer['passwort_hash']);
                return $this->weiter('login/app-einrichten');
            }
        }
        return $this->anmeldungAbschliessen($request, $id, $zurueck);
    }

    /** Eingabe des Codes (E-Mail oder Authenticator-App). */
    public function codeFormular(Request $request): Response
    {
        $offen = ZweiterFaktor::offen();
        if ($offen === null) {
            return $this->weiter('login');
        }
        if ($offen['art'] === 'einrichten') {
            return $this->weiter('login/app-einrichten');
        }
        $email = (string) ($this->db->wert('SELECT email FROM benutzer WHERE id = ?', [$offen['benutzer']]) ?? '');
        return $this->seite($offen['art'] === 'app' ? 'auth/app_code' : 'auth/code', [
            'email' => self::emailVerdeckt($email),
            'mailMoeglich' => $this->app->postausgang() !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            'minuten' => intdiv(ZweiterFaktor::GUELTIG_SEKUNDEN, 60),
            'tage' => KontoVertrauen::TAGE,
        ]);
    }

    public function code(Request $request): Response
    {
        $offen = $this->offeneAnmeldung();
        $id = (int) $offen['benutzer'];
        // je Konto statt je Sitzung und IP: Wer das Passwort kennt, könnte sonst durch neues Anmelden beliebig viele Codes probieren
        $schutz = new AnmeldeSchutz($this->db);
        $schutz->pruefen(self::codeZiel($id), AnmeldeSchutz::JE_KONTO);
        if (($offen['art'] ?? 'mail') === 'app') {
            if (!$this->app->authenticatorApp()->pruefen($id, $request->text('code'))) {
                $this->codeFalsch($id);
                ZweiterFaktor::fehlversuch();
            }
            ZweiterFaktor::verwerfen();
            $ergebnis = ['benutzer' => $id, 'zurueck' => (string) $offen['zurueck']];
            $uebrig = $this->app->authenticatorApp()->wiederherstellungOffen($id);
            if (preg_match('/[a-z]/i', $request->text('code'))) {
                Session::flash('hinweis', t('Mit Wiederherstellungscode angemeldet – noch {n} übrig. Unter „Konto & Sicherheit“ die App neu einrichten bzw. neue Codes erzeugen.', ['n' => $uebrig]));
            }
        } else {
            try {
                $ergebnis = ZweiterFaktor::pruefen($request->text('code'));
            } catch (FachFehler $f) {
                $this->codeFalsch($id);
                throw $f;
            }
        }
        $schutz->erfolg(self::codeZiel($id), AnmeldeSchutz::JE_KONTO);
        if ($request->post('vertrauen') !== null) {
            (new KontoVertrauen($this->db))->merken($ergebnis['benutzer'], self::geraetName($request->header('user-agent') ?? ''));
            (new Protokoll($this->db))->eintragen(null, 'benutzer', $ergebnis['benutzer'], 'geraet_vertraut', ['tage' => KontoVertrauen::TAGE]);
        }
        return $this->anmeldungAbschliessen($request, $ergebnis['benutzer'], $ergebnis['zurueck']);
    }

    /** Neuen Code per E-Mail schicken – auch statt der App (Grenze je Konto: codeSenden). */
    public function codeNeu(Request $request): Response
    {
        $offen = ZweiterFaktor::offen() ?? throw new FachFehler(t('Bitte erneut mit E-Mail und Passwort anmelden.'));
        if ($offen['art'] === 'einrichten') {
            throw new FachFehler(t('Bitte zuerst die Authenticator-App einrichten.'));
        }
        $konto = $this->db->eine('SELECT email, name FROM benutzer WHERE id = ?', [$offen['benutzer']]) ?? throw new FachFehler(t('Konto nicht gefunden.'));
        if (filter_var((string) $konto['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new FachFehler(t('Für dieses Konto ist keine E-Mail-Adresse hinterlegt.'));
        }
        $this->codeSenden($offen['benutzer'], (string) $konto['email'], (string) $konto['name'], $offen['zurueck']);
        $this->erfolg($offen['art'] === 'app' ? t('Code per E-Mail ist unterwegs.') : t('Neuer Code ist unterwegs – der vorige gilt nicht mehr.'));
        return $this->weiter('login/code');
    }

    /** Pflicht ohne App und ohne E-Mail: Authenticator-App jetzt einrichten (Teil der Anmeldung). */
    public function appEinrichtenFormular(Request $request): Response
    {
        $offen = ZweiterFaktor::offen();
        if ($offen === null || $offen['art'] !== 'einrichten') {
            return $this->weiter('login');
        }
        $email = (string) ($this->db->wert('SELECT COALESCE(email, login) FROM benutzer WHERE id = ?', [$offen['benutzer']]) ?? '');
        $geheimnis = ZweiterFaktor::einrichtGeheimnis();
        return $this->seite('auth/app_einrichten', [
            'qr' => QrCode::svg(Totp::uri($geheimnis, $email)),
            'schluessel' => Totp::lesbar($geheimnis),
            'ziel' => url('login/app-einrichten'),
            'imLogin' => true,
        ]);
    }

    public function appEinrichten(Request $request): Response
    {
        $offen = $this->offeneAnmeldung();
        if (($offen['art'] ?? '') !== 'einrichten' || !isset($offen['geheimnis'])) {
            throw new FachFehler(t('Bitte erneut mit E-Mail und Passwort anmelden.'));
        }
        $id = (int) $offen['benutzer'];
        try {
            $codes = $this->app->authenticatorApp()->einrichten($id, (string) $offen['geheimnis'], $request->text('code'));
        } catch (FachFehler $f) {
            ZweiterFaktor::fehlversuch();
        }
        ZweiterFaktor::verwerfen();
        $ziel = $this->anmeldungAbschliessen($request, $id, (string) $offen['zurueck']);
        return $this->seite('auth/wiederherstellung', ['codes' => $codes, 'weiter' => $ziel->headers['Location'] ?? url('/')]);
    }

    /**
     * Anmeldung, die auf den zweiten Faktor wartet – nicht mehr, wenn das Passwort inzwischen geändert wurde.
     *
     * @return array<string, mixed>
     */
    private function offeneAnmeldung(): array
    {
        $offen = ZweiterFaktor::gueltig();
        $hash = (new Konten($this->db))->passwortHash((int) $offen['benutzer']);
        if (isset($offen['passwort']) && !hash_equals((string) $offen['passwort'], Session::merkmal($hash))) {
            ZweiterFaktor::verwerfen();
            throw new FachFehler(t('Das Passwort dieses Kontos wurde geändert – bitte mit dem neuen Passwort anmelden.'));
        }
        return $offen;
    }

    private static function codeZiel(int $benutzerId): string
    {
        return 'mfa:' . $benutzerId;
    }

    /** Falschen Code je Konto zählen; löst er eine Sperre aus, den Inhaber warnen (höchstens einmal am Tag). */
    private function codeFalsch(int $benutzerId): void
    {
        if (!(new AnmeldeSchutz($this->db))->fehlschlag(self::codeZiel($benutzerId), AnmeldeSchutz::JE_KONTO)) {
            return;
        }
        $post = $this->app->postausgang();
        $konto = $this->db->eine('SELECT email, name FROM benutzer WHERE id = ?', [$benutzerId]);
        if ($post === null || $konto === null) {
            return;
        }
        $drossel = new Drossel($this->db);
        try {
            $drossel->pruefen('mfa-warnung:' . $benutzerId, 1, 86400);
        } catch (FachFehler) {
            return;
        }
        $drossel->zaehlen('mfa-warnung:' . $benutzerId, 86400);
        $post->einreihen((string) $konto['email'], t('Falsche Anmeldecodes – Taikai – Karate'), ZweiterFaktor::warnText((string) $konto['name'], $post->link('passwort-vergessen')), 'mfa_warnung');
    }

    /** Anmeldecode verschicken – nicht, solange die Code-Eingabe gesperrt ist, und je Konto begrenzt (keine Mailflut). */
    private function codeSenden(int $benutzerId, string $email, string $name, string $zurueck): void
    {
        (new AnmeldeSchutz($this->db))->pruefen(self::codeZiel($benutzerId), AnmeldeSchutz::JE_KONTO);
        $demo = (new Konten($this->db))->rechte($benutzerId)['demo'] ?? false;
        $drossel = new Drossel($this->db);
        $drossel->pruefen('mfa-mail:' . $benutzerId, $demo ? self::CODE_MAILS_DEMO : self::CODE_MAILS, self::CODE_MAIL_SEKUNDEN);
        $transport = Postausgang::transport($this->app->mailKonfiguration(), $this->app->wurzel)
            ?? throw new FachFehler(t('Der E-Mail-Versand ist nicht eingerichtet.'));
        $drossel->zaehlen('mfa-mail:' . $benutzerId, self::CODE_MAIL_SEKUNDEN);
        $code = ZweiterFaktor::starten($benutzerId, $zurueck);
        try {
            $transport->senden($email, t('Ihr Anmeldecode – Taikai – Karate'), ZweiterFaktor::mailText($code, $name));
        } catch (\Throwable $f) {
            ZweiterFaktor::verwerfen();
            error_log('Anmeldecode nicht verschickt: ' . $f->getMessage());
            throw new FachFehler(t('Der Anmeldecode konnte nicht per E-Mail verschickt werden (E-Mail-Versand gestört). Bitte die Administration informieren.'));
        }
    }

    /** Angemeldet: Sitzung setzen, aufräumen, weiterleiten. */
    private function anmeldungAbschliessen(Request $request, int $benutzerId, string $zurueck): Response
    {
        $konten = new Konten($this->db);
        $rechte = $konten->rechte($benutzerId) ?? throw new FachFehler(t('Das Konto ist nicht mehr aktiv.'));
        $istLeitung = $rechte['admin'] || $rechte['turniere'] !== [] || $rechte['demo'];
        Session::anmelden($benutzerId, $rechte['name'], $rechte['admin'], $rechte['turniere'], $rechte['verein'], $rechte['demo'], $rechte['kampfgericht']);
        Session::passwortMerken($konten->passwortHash($benutzerId));
        $konten->anmeldungMerken($benutzerId, $this->app->clientIp($request));
        (new Protokoll($this->db))->aufraeumen(); // Aufbewahrungsfrist globaler Einträge (ohne Cronjob)
        (new DojoKonten($this->db))->aufraeumen(); // abgelaufene Dojo-Konten (ohne Cronjob)
        // reines Coach-Konto: Startseite der Leitung ist gesperrt, also zu „Meine Meldungen“; reiner Hauptkampfrichter: zum Kampfgericht
        if (!$istLeitung && $zurueck === '/') {
            return $this->weiter($rechte['verein'] === null && $rechte['kampfgericht'] !== [] ? 'kampfgericht' : 'coach');
        }
        return $this->weiter($zurueck);
    }

    /** Grobe Gerätebezeichnung aus dem User-Agent (nur zur Anzeige, kein Sicherheitsmerkmal). */
    public static function geraetName(string $agent): string
    {
        $system = match (true) {
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'unbekanntes System',
        };
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        return $browser . ' auf ' . $system;
    }

    /** „r***@gmail.com“ – Hinweis, wohin der Code ging, ohne die Adresse ganz zu zeigen. */
    public static function emailVerdeckt(string $email): string
    {
        [$lokal, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return mb_substr($lokal, 0, 1) . '***@' . $domain;
    }

    /** Nur interne Pfade zulassen – kein offener Redirect (auch nicht „//fremd“ oder „/\fremd“). */
    public static function internerPfad(string $pfad): string
    {
        return preg_match('#^/(?!/)[\w/\-]*$#', $pfad) ? $pfad : '/';
    }

    public function logout(Request $request): Response
    {
        Session::abmelden();
        return $this->weiter('login');
    }

    private function einrichtung(): Einrichtung
    {
        return new Einrichtung($this->db, $this->app->wurzel . '/data/einrichtung.token');
    }
}
