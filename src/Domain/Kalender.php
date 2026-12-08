<?php

declare(strict_types=1);

namespace Wettkampf\Domain;

/**
 * Datumsangaben aus Formularen prüfen: nur echte Kalendertage im Format JJJJ-MM-TT
 * (strtotime() nähme auch „2026-02-31“ an und machte daraus den 3. März).
 */
final class Kalender
{
    /** Turniere, Meldeschluss, Rechnungen und Zahlungen nur in diesem Bereich (Tippfehler im Jahr abfangen). */
    public const JAHR_MIN = 2000;
    public const JAHR_MAX = 2100;

    public static function tag(string $datum): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $datum, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** Echter Kalendertag zwischen JAHR_MIN und JAHR_MAX. */
    public static function imBereich(string $datum): bool
    {
        return self::tag($datum) && (int) substr($datum, 0, 4) >= self::JAHR_MIN && (int) substr($datum, 0, 4) <= self::JAHR_MAX;
    }

    /** Heute plus/minus Abstand („+2 years“), als JJJJ-MM-TT. */
    public static function relativ(string $heute, string $abstand): string
    {
        return (new \DateTimeImmutable($heute))->modify($abstand)->format('Y-m-d');
    }
}
