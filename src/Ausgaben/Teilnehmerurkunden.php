<?php

declare(strict_types=1);

namespace Wettkampf\Ausgaben;

use Wettkampf\Kern\Db\Database;

/**
 * Teilnehmerurkunden: eine Urkunde je Person für die Teilnahme – ohne Platzierung und ohne Klasse.
 *
 * Auswahl: einzelne Teilnehmer (auch abgemeldete, wenn ausdrücklich gewählt), sonst alle mit mindestens einem Start
 * (einzeln oder im Team), optional nur eines Vereins bzw. nur ohne Platz 1–3.
 */
final class Teilnehmerurkunden
{
    /** wer ausgefallen ist, bekommt ohne ausdrückliche Auswahl keine Urkunde (wie StammdatenService::AUSGEFALLEN) */
    private const AUSGEFALLEN = ['gesperrt', 'abgemeldet', 'nicht_erschienen'];

    public function __construct(private readonly Database $db) {}

    /**
     * @param list<int> $teilnahmen ausdrücklich gewählte Teilnahmen (leer = alle mit Start)
     * @return list<array{name: string, verein: string}>
     */
    public function liste(int $turnierId, array $teilnahmen = [], ?int $vereinId = null, bool $ohnePlatz = false): array
    {
        $sql = 'SELECT t.id, a.vorname, a.nachname, COALESCE(v.name, \'\') AS verein
                  FROM teilnahme t JOIN athlet a ON a.id = t.athlet_id LEFT JOIN verein v ON v.id = a.verein_id
                 WHERE t.turnier_id = ?';
        $werte = [$turnierId];
        if ($teilnahmen !== []) {
            $sql .= ' AND t.id IN (' . implode(',', array_fill(0, count($teilnahmen), '?')) . ')';
            array_push($werte, ...$teilnahmen);
        } else {
            $sql .= ' AND t.status NOT IN (' . implode(',', array_fill(0, count(self::AUSGEFALLEN), '?')) . ')';
            array_push($werte, ...self::AUSGEFALLEN);
            $sql .= ' AND t.id IN (' . self::MIT_START . ')';
        }
        if ($vereinId !== null) {
            $sql .= ' AND a.verein_id = ?';
            $werte[] = $vereinId;
        }
        if ($ohnePlatz) {
            $sql .= ' AND t.id NOT IN (' . self::PLATZIERT . ')';
        }
        $sql .= ' ORDER BY verein, a.nachname, a.vorname';
        return array_map(
            static fn(array $z): array => ['name' => trim($z['vorname'] . ' ' . $z['nachname']), 'verein' => (string) $z['verein']],
            $this->db->alle($sql, $werte),
        );
    }

    /** Teilnahmen mit mindestens einem Start – einzeln oder als Teammitglied */
    private const MIT_START = "SELECT s.teilnahme_id FROM start s WHERE s.teilnahme_id IS NOT NULL AND s.status <> 'zurueckgezogen'
        UNION SELECT m.teilnahme_id FROM team_mitglied m JOIN start s ON s.team_id = m.team_id WHERE s.status <> 'zurueckgezogen'";

    /** Teilnahmen mit Platz 1–3 – einzeln oder als Teammitglied */
    private const PLATZIERT = 'SELECT s.teilnahme_id FROM platzierung p JOIN start s ON s.id = p.start_id WHERE p.platz <= 3 AND s.teilnahme_id IS NOT NULL
        UNION SELECT m.teilnahme_id FROM platzierung p JOIN start s ON s.id = p.start_id JOIN team_mitglied m ON m.team_id = s.team_id WHERE p.platz <= 3';
}
