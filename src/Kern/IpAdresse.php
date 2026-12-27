<?php

declare(strict_types=1);

namespace Wettkampf\Kern;

/** IP-Adressen für Zähler und Sperren zusammenfassen. */
final class IpAdresse
{
    /**
     * Internetanschluss zu einer IP-Adresse. Bei IPv6 bekommt jeder Anschluss mindestens ein /64-Netz, also praktisch beliebig
     * viele Adressen – je Einzeladresse gezählt wären alle Grenzen wirkungslos. Ein /64 entspricht dem, was bei IPv4 eine
     * einzelne Adresse ist (ein Haushalt, ein Handy, ein WLAN). IPv4 und alles andere bleibt unverändert.
     */
    public static function anschluss(string $ip): string
    {
        $binaer = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;
        if ($binaer === false) {
            return $ip;
        }
        if (str_starts_with($binaer, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($binaer, 12)); // IPv4 in IPv6-Schreibweise (::ffff:192.0.2.1)
        }
        return inet_ntop(substr($binaer, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
