<?php

declare(strict_types=1);

namespace Wettkampf\Kern\Mail;

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

/**
 * Versand über SMTP mit PHPMailer (Zugangsdaten eines Postfachs in config.php, Abschnitt 'mail').
 * Nur reiner Text; Empfänger und Betreff prüft bzw. kodiert PHPMailer (kein Header-Einschleusen, OWASP A03).
 */
final class SmtpTransport implements Transport
{
    /** @param array<string, mixed> $c host, port, verschluesselung (tls|ssl|''), benutzer, passwort, absender, absender_name, antwort_an */
    public function __construct(private readonly array $c) {}

    public function senden(string $empfaenger, string $betreff, string $text, array $anhaenge = []): void
    {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = (string) ($this->c['host'] ?? '');
        $mail->Port = (int) ($this->c['port'] ?? 587);
        $verschluesselung = (string) ($this->c['verschluesselung'] ?? 'tls');
        $mail->SMTPSecure = match ($verschluesselung) {
            'ssl' => PHPMailer::ENCRYPTION_SMTPS,
            '' => '',
            default => PHPMailer::ENCRYPTION_STARTTLS,
        };
        $mail->SMTPAutoTLS = $verschluesselung !== '';
        if (($this->c['benutzer'] ?? '') !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = (string) $this->c['benutzer'];
            $mail->Password = (string) ($this->c['passwort'] ?? '');
        }
        $mail->Timeout = 15;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
        $mail->setFrom((string) ($this->c['absender'] ?? ''), (string) ($this->c['absender_name'] ?? 'Taikai – Karate'));
        if (($this->c['antwort_an'] ?? '') !== '') {
            $mail->addReplyTo((string) $this->c['antwort_an']);
        }
        $mail->addAddress($empfaenger);
        $mail->Subject = $betreff;
        $mail->isHTML(false);
        $mail->Body = $text;
        foreach ($anhaenge as $a) {
            $mail->addStringAttachment($a['daten'], $a['name'], PHPMailer::ENCODING_BASE64, $a['mime']);
        }
        // PHPMailer meldet nur Text; der Antwortcode zum Empfänger ist danach schon überschrieben
        $smtp = new class extends SMTP {
            /** @var array<string, mixed> */
            public array $abgelehnt = [];

            public function recipient($address, $dsn = '')
            {
                $ok = parent::recipient($address, $dsn);
                if (!$ok) {
                    $this->abgelehnt = $this->getError();
                }
                return $ok;
            }
        };
        $mail->setSMTPInstance($smtp);
        try {
            $mail->send();
        } catch (Exception $f) {
            $a = $smtp->abgelehnt;
            if (self::adresseUnbekannt((int) ($a['smtp_code'] ?? 0), (string) ($a['smtp_code_ex'] ?? ''), (string) ($a['detail'] ?? ''))) {
                throw new Unzustellbar($f->getMessage(), 0, $f);
            }
            throw $f;
        }
    }

    /**
     * Heißt die Ablehnung des Empfängers „diese Adresse gibt es nicht“? Andere 5xx (Spamverdacht, Versandgrenze, Anmeldung
     * nötig) sagen nichts über die Adresse – dort lohnt ein weiterer Versuch.
     */
    public static function adresseUnbekannt(int $code, string $erweitert, string $text): bool
    {
        if ($code < 500 || $code > 599) {
            return false;
        }
        if ($erweitert !== '') {
            return in_array($erweitert, ['5.1.1', '5.1.2', '5.1.3', '5.1.6', '5.1.10'], true); // RFC 3463, RFC 7505
        }
        return preg_match('/user unknown|unknown (user|recipient)|no such (user|recipient|mailbox)|(user|mailbox|recipient|address) (not found|does not exist|doesn\'t exist)/i', $text) === 1;
    }
}
