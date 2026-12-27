<?php

declare(strict_types=1);

namespace Wettkampf\Identitaet;

use Wettkampf\Domain\FachFehler;
use Wettkampf\Kern\Http\Session;
use Wettkampf\Kern\Mail\Postausgang;
use Wettkampf\Kern\Totp;

/**
 * Zweiter Faktor bei der Anmeldung (OWASP A07): Nach richtiger E-Mail und richtigem Passwort ist man erst „halb“ angemeldet –
 * dieser Zustand liegt in der (serverseitigen) Sitzung. Arten:
 *
 *  - 'mail': 6-stelliger Code an die hinterlegte E-Mail-Adresse (in der Sitzung nur sein Hash)
 *  - 'app': Code aus der Authenticator-App (oder ein Wiederherstellungscode), siehe AuthenticatorApp
 *  - 'einrichten': Pflicht, aber weder App noch E-Mail möglich – die App wird jetzt eingerichtet
 *
 * Der Zustand gilt 10 Minuten (Einrichten: 20) und verträgt höchstens 5 Fehlversuche – danach muss das Passwort erneut
 * eingegeben werden. Das allein bremst niemanden, der das Passwort kennt: Falsche Codes zählt deshalb zusätzlich der
 * AnmeldeSchutz je Konto, über Sitzungen und IPs hinweg (AuthController::code).
 */
final class ZweiterFaktor
{
    public const GUELTIG_SEKUNDEN = 600;
    public const EINRICHTEN_SEKUNDEN = 1200;
    public const MAX_VERSUCHE = 5;
    private const SCHLUESSEL = 'zweiter_faktor';

    /**
     * Offene Anmeldung an das eben geprüfte Passwort binden: Wird es geändert, bevor der Code eingegeben ist, gilt sie nicht mehr.
     */
    public static function passwortMerken(string $passwortHash): void
    {
        if (isset($_SESSION[self::SCHLUESSEL])) {
            $_SESSION[self::SCHLUESSEL]['passwort'] = Session::merkmal($passwortHash);
        }
    }

    /** Neuen E-Mail-Code für ein Konto anlegen (ersetzt einen offenen). @return string Code im Klartext – nur für die Mail */
    public static function starten(int $benutzerId, string $zurueck, ?int $jetzt = null): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $salz = bin2hex(random_bytes(16));
        // „Neuer Code“ für dieselbe offene Anmeldung: Bindung ans Passwort behalten
        $bisher = $_SESSION[self::SCHLUESSEL] ?? null;
        $merkmal = is_array($bisher) && ($bisher['benutzer'] ?? null) === $benutzerId ? array_intersect_key($bisher, ['passwort' => true]) : [];
        $_SESSION[self::SCHLUESSEL] = [
            'art' => 'mail',
            'benutzer' => $benutzerId,
            'hash' => hash('sha256', $salz . $code),
            'salz' => $salz,
            'ablauf' => ($jetzt ?? time()) + self::GUELTIG_SEKUNDEN,
            'versuche' => 0,
            'zurueck' => $zurueck,
        ] + $merkmal;
        return $code;
    }

    /** Auf Code aus der App warten ('app') bzw. die App jetzt einrichten lassen ('einrichten'). */
    public static function warten(int $benutzerId, string $zurueck, string $art, ?int $jetzt = null): void
    {
        $_SESSION[self::SCHLUESSEL] = [
            'art' => $art,
            'benutzer' => $benutzerId,
            'ablauf' => ($jetzt ?? time()) + ($art === 'einrichten' ? self::EINRICHTEN_SEKUNDEN : self::GUELTIG_SEKUNDEN),
            'versuche' => 0,
            'zurueck' => $zurueck,
        ];
    }

    /** @return array{benutzer: int, zurueck: string, art: string}|null offene Anmeldung, die auf den zweiten Faktor wartet */
    public static function offen(?int $jetzt = null): ?array
    {
        $z = $_SESSION[self::SCHLUESSEL] ?? null;
        if (!is_array($z) || ($z['ablauf'] ?? 0) < ($jetzt ?? time())) {
            return null;
        }
        return ['benutzer' => (int) $z['benutzer'], 'zurueck' => (string) $z['zurueck'], 'art' => (string) ($z['art'] ?? 'mail')];
    }

    /** Geheimnis für die Einrichtung während der Anmeldung (bleibt bis zur Bestätigung in der Sitzung). */
    public static function einrichtGeheimnis(): string
    {
        if (!isset($_SESSION[self::SCHLUESSEL]['geheimnis'])) {
            $_SESSION[self::SCHLUESSEL]['geheimnis'] = Totp::geheimnis();
        }
        return (string) $_SESSION[self::SCHLUESSEL]['geheimnis'];
    }

    /**
     * E-Mail-Code prüfen; die offene Anmeldung ist danach verbraucht.
     *
     * @return array{benutzer: int, zurueck: string}
     */
    public static function pruefen(string $eingabe, ?int $jetzt = null): array
    {
        $z = self::gueltig($jetzt);
        $code = preg_replace('/\D/', '', $eingabe) ?? '';
        if (($z['art'] ?? 'mail') === 'mail' && strlen($code) === 6 && hash_equals((string) $z['hash'], hash('sha256', $z['salz'] . $code))) {
            self::verwerfen();
            return ['benutzer' => (int) $z['benutzer'], 'zurueck' => (string) $z['zurueck']];
        }
        self::fehlversuch();
    }

    /**
     * Offenen Zustand holen oder mit Hinweis verwerfen.
     *
     * @return array<string, mixed>
     */
    public static function gueltig(?int $jetzt = null): array
    {
        $z = $_SESSION[self::SCHLUESSEL] ?? null;
        if (!is_array($z) || ($z['ablauf'] ?? 0) < ($jetzt ?? time())) {
            self::verwerfen();
            throw new FachFehler(t('Die Anmeldung ist abgelaufen – bitte erneut mit E-Mail und Passwort anmelden.'));
        }
        return $z;
    }

    /** Falscher Code: zählen, nach MAX_VERSUCHE die offene Anmeldung verwerfen. */
    public static function fehlversuch(): never
    {
        $versuche = (int) ($_SESSION[self::SCHLUESSEL]['versuche'] ?? 0) + 1;
        if ($versuche >= self::MAX_VERSUCHE || !isset($_SESSION[self::SCHLUESSEL])) {
            self::verwerfen();
            throw new FachFehler(t('Zu viele falsche Codes – bitte erneut mit E-Mail und Passwort anmelden.'));
        }
        $_SESSION[self::SCHLUESSEL]['versuche'] = $versuche;
        throw new FachFehler(t('Der Code stimmt nicht. Noch {n} Versuche.', ['n' => self::MAX_VERSUCHE - $versuche]));
    }

    public static function verwerfen(): void
    {
        unset($_SESSION[self::SCHLUESSEL]);
    }

    public static function mailText(string $code, string $name): string
    {
        return t('Guten Tag {name},', ['name' => Postausgang::ohneLinks($name)]) . "\n\n"
            . t('Ihr Anmeldecode für Taikai – Karate: {code}', ['code' => substr($code, 0, 3) . ' ' . substr($code, 3)]) . "\n\n"
            . t('Er gilt {minuten} Minuten und nur für diese Anmeldung.', ['minuten' => intdiv(self::GUELTIG_SEKUNDEN, 60)]) . "\n\n"
            . t('Sie haben sich gerade nicht angemeldet? Dann kennt jemand Ihr Passwort – bitte ändern Sie es umgehend') . "\n"
            . t('(Passwort vergessen bzw. Administration). Ohne diesen Code kommt niemand in Ihr Konto.') . "\n"
            . "\n-- \n" . t('Diese Nachricht wurde automatisch von Taikai – Karate verschickt.');
    }

    /** Hinweis an den Kontoinhaber, wenn falsche Codes zur Sperre führten. */
    public static function warnText(string $name, string $linkVergessen): string
    {
        return t('Guten Tag {name},', ['name' => Postausgang::ohneLinks($name)]) . "\n\n"
            . t('bei der Anmeldung mit Ihrem Konto wurde mehrmals ein falscher Code eingegeben. Die Code-Eingabe ist deshalb vorübergehend gesperrt.') . "\n\n"
            . t('Das waren nicht Sie? Dann kennt vermutlich jemand Ihr Passwort – bitte setzen Sie sofort ein neues: {link}', ['link' => $linkVergessen]) . "\n\n"
            . t('Haben Sie sich nur vertippt, warten Sie bitte kurz und melden sich dann erneut an.') . "\n"
            . "\n-- \n" . t('Diese Nachricht wurde automatisch von Taikai – Karate verschickt.');
    }
}
