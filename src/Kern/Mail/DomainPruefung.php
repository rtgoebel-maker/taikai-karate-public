<?php

declare(strict_types=1);

namespace Wettkampf\Kern\Mail;

/**
 * Kann die Domain einer E-Mail-Adresse überhaupt Mails empfangen? Fängt Tippfehler („gmial.con“) vor dem ersten Versand ab.
 * Ob es das Postfach gibt, zeigt erst der Bestätigungslink. Ist die Namensauflösung gestört, gilt die Adresse als brauchbar.
 */
final class DomainPruefung
{
    /** @var \Closure(string): (list<array<string, mixed>>|false) */
    private readonly \Closure $abfrage;

    /** @param null|\Closure(string): (list<array<string, mixed>>|false) $abfrage DNS-Einträge (MX, A, AAAA) zur Domain, false = Abfrage gescheitert */
    public function __construct(?\Closure $abfrage = null)
    {
        $this->abfrage = $abfrage ?? static fn(string $domain): array|false => function_exists('dns_get_record')
            ? @dns_get_record($domain . '.', DNS_MX | DNS_A | DNS_AAAA) : false;
    }

    public function empfangsfaehig(string $email): bool
    {
        $domain = strtolower(substr((string) strrchr($email, '@'), 1));
        if ($domain === '' || $domain[0] === '[') {
            return false; // [192.0.2.1]: kein Postfach eines Dojos
        }
        $eintraege = ($this->abfrage)($domain);
        if ($eintraege === false) {
            return true;
        }
        $mx = array_filter($eintraege, static fn(array $e): bool => ($e['type'] ?? '') === 'MX');
        if ($mx === []) {
            return $eintraege !== []; // ohne MX geht die Mail an die Adresse der Domain selbst (RFC 5321)
        }
        // „Null MX“ (RFC 7505): Die Domain nimmt ausdrücklich keine Mails an
        return array_filter($mx, static fn(array $e): bool => rtrim((string) ($e['target'] ?? ''), '.') !== '') !== [];
    }
}
