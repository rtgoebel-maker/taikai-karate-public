<?php

declare(strict_types=1);

namespace Wettkampf\Identitaet\Http;

use Wettkampf\Domain\FachFehler;
use Wettkampf\Identitaet\AnmeldeSchutz;
use Wettkampf\Identitaet\DojoKonten;
use Wettkampf\Identitaet\Konten;
use Wettkampf\Identitaet\KontoVertrauen;
use Wettkampf\Kern\Drossel;
use Wettkampf\Kern\Http\Controller;
use Wettkampf\Kern\Http\Request;
use Wettkampf\Kern\Http\Response;
use Wettkampf\Kern\Http\Session;
use Wettkampf\Kern\QrCode;
use Wettkampf\Kern\Totp;

/**
 * „Konto & Sicherheit“ für jedes angemeldete Konto: eigene Angaben und Passwort ändern, Authenticator-App einrichten bzw.
 * entfernen, neue Wiederherstellungscodes, vertraute Geräte vergessen. Passwort, E-Mail-Adresse, App entfernen und neue
 * Codes nur mit dem bisherigen Passwort (Fehlversuche gesperrt wie beim Login, OWASP A07).
 */
final class SicherheitController extends Controller
{
    private const GEHEIMNIS = 'konto_app_geheimnis';
    /** Passwort- und E-Mail-Wechsel je Konto in 24 Stunden */
    private const MAX_WECHSEL = 5;

    public function index(Request $request): Response
    {
        $id = $this->ich();
        $app = $this->app->authenticatorApp();
        $daten = [
            'appSeit' => $app->seit($id),
            'codesOffen' => $app->wiederherstellungOffen($id),
            'vertraut' => (new KontoVertrauen($this->db))->anzahl($id),
            'pflicht' => $this->app->zweiterFaktorPflicht(),
            'mailMoeglich' => $this->app->postausgang() !== null,
            'einrichten' => null,
            'konto' => $this->db->eine(
                'SELECT b.email, b.vorname, b.nachname, b.telefon, v.name AS verein FROM benutzer b LEFT JOIN verein v ON v.id = b.verein_id WHERE b.id = ?',
                [$id],
            ) ?? [],
            'min' => Konten::MIN_PASSWORT,
            'emailOffen' => (new DojoKonten($this->db))->emailOffen($id),
        ];
        if ($daten['appSeit'] === null) {
            $_SESSION[self::GEHEIMNIS] ??= Totp::geheimnis();
            $email = (string) ($this->db->wert('SELECT COALESCE(email, login) FROM benutzer WHERE id = ?', [$id]) ?? '');
            $daten['einrichten'] = [
                'qr' => QrCode::svg(Totp::uri((string) $_SESSION[self::GEHEIMNIS], $email)),
                'schluessel' => Totp::lesbar((string) $_SESSION[self::GEHEIMNIS]),
                'ziel' => url('konto/sicherheit/app'),
                'imLogin' => false,
            ];
        }
        return $this->seite('auth/sicherheit', $daten);
    }

    public function appEinrichten(Request $request): Response
    {
        $this->keinDemo();
        $id = $this->ich();
        $geheimnis = $_SESSION[self::GEHEIMNIS] ?? throw new FachFehler(t('Bitte die Seite neu laden und den QR-Code erneut scannen.'));
        $drossel = new Drossel($this->db);
        $drossel->pruefen('app-einrichten:' . $id, 10, 600);
        $drossel->zaehlen('app-einrichten:' . $id, 600);
        $codes = $this->app->authenticatorApp()->einrichten($id, (string) $geheimnis, $request->text('code'));
        unset($_SESSION[self::GEHEIMNIS]);
        return $this->seite('auth/wiederherstellung', ['codes' => $codes, 'weiter' => url('konto/sicherheit')]);
    }

    public function appEntfernen(Request $request): Response
    {
        $this->keinDemo();
        $id = $this->passwortBestaetigt($request);
        $this->app->authenticatorApp()->entfernen($id, 'selbst');
        $this->erfolg(t('Authenticator-App entfernt.') . ($this->app->zweiterFaktorPflicht() && $this->app->postausgang() === null
            ? ' ' . t('Bei der nächsten Anmeldung muss sie neu eingerichtet werden (zweiter Faktor ist Pflicht).') : ''));
        return $this->weiter('konto/sicherheit');
    }

    public function codesNeu(Request $request): Response
    {
        $this->keinDemo();
        $id = $this->passwortBestaetigt($request);
        if (!$this->app->authenticatorApp()->aktiv($id)) {
            throw new FachFehler(t('Bitte zuerst die Authenticator-App einrichten.'));
        }
        return $this->seite('auth/wiederherstellung', ['codes' => $this->app->authenticatorApp()->wiederherstellungNeu($id), 'weiter' => url('konto/sicherheit')]);
    }

    /** Eigene Angaben ändern; eine neue E-Mail-Adresse (= Anmeldename) nur mit Passwort. Mit E-Mail-Versand gilt sie erst nach der Bestätigung (KontoController::emailBestaetigen). */
    public function angaben(Request $request): Response
    {
        $this->keinDemo();
        $id = $this->ich();
        $neueEmail = Konten::email($request->text('email'));
        $bisher = (string) ($this->db->wert('SELECT email FROM benutzer WHERE id = ?', [$id]) ?? '');
        if ($neueEmail !== $bisher) {
            $this->wechselPruefen($id);
            $this->passwortBestaetigt($request);
        }
        $konten = new Konten($this->db);
        $post = $this->app->postausgang();
        // ganz ohne bisherige Adresse (sehr alte Konten) gilt die neue sofort
        $mitLink = $neueEmail !== $bisher && $bisher !== '' && $post !== null;
        if ($mitLink) {
            $konten->freieEmail($neueEmail, $id);
            if (!$this->app->mailEmpfangsfaehig($neueEmail)) {
                throw new FachFehler(t('Die Adresse „{email}“ kann keine E-Mails empfangen – bitte die Schreibweise nach dem @ prüfen.', ['email' => $neueEmail]));
            }
        }
        $alt = $this->db->transaktion(function () use ($konten, $id, $request, $mitLink, $neueEmail, $bisher, $post): ?string {
            $alt = $konten->eigeneAngabenAendern($id, ($mitLink ? ['email' => $bisher] : []) + $request->post);
            if ($mitLink && !(new DojoKonten($this->db))->emailWechsel($id, $neueEmail, $post)) {
                throw new FachFehler(t('An diese E-Mail-Adresse gingen zuletzt sehr viele Mails. Bitte in einer Stunde erneut versuchen.'));
            }
            return $alt;
        });
        $rechte = $konten->rechte($id);
        if ($rechte !== null) {
            Session::rechteAktualisieren($rechte['name'], $rechte['admin'], $rechte['turniere'], $rechte['verein'], $rechte['demo'], $rechte['kampfgericht']);
        }
        if ($mitLink) {
            $this->wechselZaehlen($id);
            $this->erfolg(t('Angaben gespeichert. An {email} ist ein Bestätigungslink unterwegs – bis Sie ihn anklicken, gilt die bisherige Adresse.', ['email' => $neueEmail]));
            return $this->weiter('konto/sicherheit');
        }
        if ($alt !== null) {
            $this->wechselZaehlen($id);
            $this->app->postausgang()?->einreihen($alt, t('E-Mail-Adresse geändert – Taikai – Karate'), self::hinweisText(
                t('die E-Mail-Adresse Ihres Kontos wurde gerade auf {email} geändert. Mit ihr melden Sie sich künftig an.', ['email' => $neueEmail]),
            ), 'konto_email_geaendert');
        }
        $this->erfolg($alt !== null ? t('Angaben gespeichert – künftig mit {email} anmelden.', ['email' => $neueEmail]) : t('Angaben gespeichert.'));
        return $this->weiter('konto/sicherheit');
    }

    /** Eigenes Passwort ändern (bisheriges nötig); andere Geräte werden abgemeldet, vertraute Geräte fragen danach wieder nach dem Code. */
    public function passwort(Request $request): Response
    {
        $this->keinDemo();
        $neu = text_wert($request->post('neu', ''));
        if ($neu !== text_wert($request->post('neu2', ''))) {
            throw new FachFehler(t('Die beiden Eingaben des neuen Passworts stimmen nicht überein.'));
        }
        Konten::passwortPruefen($neu);
        $this->wechselPruefen($this->ich());
        $id = $this->passwortBestaetigt($request);
        $konten = new Konten($this->db);
        $konten->passwortSetzen($id, $neu);
        $this->wechselZaehlen($id);
        Session::passwortMerken($konten->passwortHash($id)); // diese Sitzung bleibt angemeldet, alle anderen enden
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $email = (string) ($this->db->wert('SELECT email FROM benutzer WHERE id = ?', [$id]) ?? '');
        $this->app->postausgang()?->einreihen($email, t('Passwort geändert – Taikai – Karate'), self::hinweisText(
            t('das Passwort Ihres Kontos wurde gerade geändert. Alle anderen Geräte wurden abgemeldet; vertraute Geräte fragen bei der nächsten Anmeldung wieder nach dem Code.'),
        ), 'konto_passwort_geaendert');
        $this->erfolg(t('Passwort geändert.'));
        return $this->weiter('konto/sicherheit');
    }

    /** Jeder Wechsel löst eine Mail aus, und die Adresse ist frei wählbar – ohne Grenze ließe sich ein fremdes Postfach fluten. */
    private function wechselPruefen(int $id): void
    {
        try {
            (new Drossel($this->db))->pruefen('konto-wechsel:' . $id, self::MAX_WECHSEL, 86400);
        } catch (FachFehler) {
            throw new FachFehler(t('Passwort und E-Mail-Adresse lassen sich zusammen höchstens {n}-mal in 24 Stunden ändern. Bitte später erneut versuchen.', ['n' => self::MAX_WECHSEL]));
        }
    }

    private function wechselZaehlen(int $id): void
    {
        (new Drossel($this->db))->zaehlen('konto-wechsel:' . $id, 86400);
    }

    public static function hinweisText(string $was): string
    {
        return t('Guten Tag,') . "\n\n$was\n\n"
            . t('Das waren nicht Sie? Dann bitte sofort über „Passwort vergessen“ ein neues Passwort setzen und die Administration informieren.') . "\n"
            . "\n-- \n" . t('Diese Nachricht wurde automatisch von Taikai – Karate verschickt.');
    }

    public function vertrauenWiderrufen(Request $request): Response
    {
        (new KontoVertrauen($this->db))->widerrufen($this->ich());
        $this->erfolg(t('Kein Gerät wird mehr ohne Code angemeldet.'));
        return $this->weiter('konto/sicherheit');
    }

    private function ich(): int
    {
        return (int) (Session::benutzer()['id'] ?? throw new FachFehler(t('Bitte anmelden.')));
    }

    /** Passwort des eigenen Kontos prüfen; Fehlversuche sperren wie beim Login. */
    private function passwortBestaetigt(Request $request): int
    {
        $id = $this->ich();
        $schutz = new AnmeldeSchutz($this->db);
        $ziel = 'passwort-bestaetigung:' . $id;
        $ip = $this->app->clientIp($request);
        $schutz->pruefen($ziel, $ip);
        if (!(new Konten($this->db))->passwortStimmt($id, text_wert($request->post('passwort', '')))) {
            $schutz->fehlschlag($ziel, $ip);
            throw new FachFehler(t('Das Passwort ist falsch.'));
        }
        $schutz->erfolg($ziel, $ip);
        return $id;
    }

    /** Demo-Zugänge werden oft von einer ganzen Schulungsgruppe geteilt: keine Änderungen am Konto. */
    private function keinDemo(): void
    {
        if (Session::istDemo()) {
            throw new FachFehler(t('Bei einem Demo-Zugang lassen sich Angaben, Passwort und zweiter Faktor nicht ändern.'));
        }
    }
}
