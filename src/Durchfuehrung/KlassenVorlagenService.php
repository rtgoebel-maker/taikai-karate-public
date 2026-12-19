<?php

declare(strict_types=1);

namespace Wettkampf\Durchfuehrung;

use Wettkampf\Domain\FachFehler;
use Wettkampf\Domain\Klasse\Vorlagen;
use Wettkampf\Kern\Db\Database;
use Wettkampf\Kern\Protokoll;

/**
 * Eigene Klassen-Vorlagen: die Klassen eines Turniers als Vorlage für künftige Turniere speichern.
 * Installationsweit für alle Turnierleitungen sichtbar; Vorlagen von Demo-Zugängen sieht nur ihr Ersteller.
 * Enthalten nur Klassendefinitionen (keine Starter, keine Personenangaben).
 */
final class KlassenVorlagenService
{
    /** Schlüssel eigener Vorlagen in der Auswahl: 'eigen:<id>' (eingebaute Vorlagen haben feste Schlüssel ohne Doppelpunkt) */
    public const PRAEFIX = 'eigen:';
    public const MAX_NAME = 100;
    /** Obergrenze je Installation (Schutz vor Missbrauch; Admin kann aufräumen) */
    public const MAX_VORLAGEN = 200;

    /** Felder der Tabelle klasse, die eine Vorlage übernimmt (wie KlassenService::felderPruefen) */
    private const FELDER = [
        'code', 'bezeichnung', 'disziplin', 'kumite_form', 'geschlecht', 'alter_min', 'alter_max', 'grad_min', 'grad_max',
        'erlaubte_kata', 'exklusiv_gruppe', 'modus', 'anzahl_pools', 'aufsteiger_pro_pool', 'finale_art', 'finalisten',
        'wertung', 'wertung_finale', 'kampfrichter', 'min_starter', 'dojo_trennung', 'gleiche_flaeche', 'optionen', 'sortierung',
    ];

    public function __construct(private readonly Database $db) {}

    /**
     * Auswahlliste: eingebaute Vorlagen, danach die eigenen (für diesen Benutzer sichtbaren).
     *
     * @return array<string, string> Schlüssel => Bezeichnung
     */
    public function auswahl(int $benutzerId, bool $demo): array
    {
        $liste = Vorlagen::liste();
        foreach ($this->eigene($benutzerId, $demo, false) as $v) {
            $liste[self::PRAEFIX . $v['id']] = t('Eigene Vorlage: {name} ({n} Klassen)', ['name' => $v['name'], 'n' => $v['anzahl']]);
        }
        return $liste;
    }

    /**
     * Für diesen Benutzer sichtbare eigene Vorlagen.
     *
     * @return list<array{id: int, name: string, anzahl: int, erstellt_am: string, meine: bool, loeschbar: bool}>
     */
    public function eigene(int $benutzerId, bool $demo, bool $admin): array
    {
        $zeilen = $this->db->alle(
            'SELECT id, name, anzahl, erstellt_am, erstellt_von FROM klassen_vorlage
              WHERE demo = 0 OR erstellt_von = ? ORDER BY name, id',
            [$benutzerId],
        );
        return array_map(static function (array $z) use ($benutzerId, $admin): array {
            $meine = $benutzerId > 0 && (int) ($z['erstellt_von'] ?? 0) === $benutzerId;
            return [
                'id' => (int) $z['id'],
                'name' => (string) $z['name'],
                'anzahl' => (int) $z['anzahl'],
                'erstellt_am' => (string) $z['erstellt_am'],
                'meine' => $meine,
                'loeschbar' => $meine || $admin,
            ];
        }, $zeilen);
    }

    /**
     * Klassen des Turniers als Vorlage speichern. Gleicher Name einer eigenen Vorlage = überschreiben.
     *
     * @return array{id: int, anzahl: int, ersetzt: bool}
     */
    public function speichern(int $turnierId, string $name, int $benutzerId, bool $demo): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '') {
            throw new FachFehler(t('Bitte einen Namen für die Vorlage angeben.'));
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new FachFehler(t('Der Name der Vorlage ist zu lang (höchstens {n} Zeichen).', ['n' => self::MAX_NAME]));
        }
        $klassen = $this->klassen($turnierId);
        if ($klassen === []) {
            throw new FachFehler(t('Das Turnier hat noch keine Klassen.'));
        }
        if (isset(array_flip(array_map('mb_strtolower', Vorlagen::liste()))[mb_strtolower($name)])) {
            throw new FachFehler(t('So heißt bereits eine eingebaute Vorlage. Bitte einen anderen Namen wählen.'));
        }
        return $this->db->transaktion(function () use ($turnierId, $name, $klassen, $benutzerId, $demo) {
            // Vorlagen gelöschter Demo-Zugänge sieht niemand mehr
            $this->db->query('DELETE FROM klassen_vorlage WHERE demo = 1 AND erstellt_von IS NULL');
            $gleich = $this->db->alle(
                'SELECT id, erstellt_von FROM klassen_vorlage WHERE LOWER(name) = LOWER(?) AND (demo = 0 OR erstellt_von = ?)',
                [$name, $benutzerId],
            );
            $eigene = array_values(array_filter($gleich, static fn(array $z) => (int) ($z['erstellt_von'] ?? 0) === $benutzerId));
            if ($gleich !== [] && $eigene === []) {
                throw new FachFehler(t('Eine Vorlage mit diesem Namen gibt es bereits. Bitte einen anderen Namen wählen.'));
            }
            $felder = [
                'name' => $name,
                'anzahl' => count($klassen),
                'daten' => json_encode($klassen, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'erstellt_am' => date('Y-m-d H:i:s'),
            ];
            if ($eigene !== []) {
                $id = (int) $eigene[0]['id'];
                $this->db->update('klassen_vorlage', $felder, ['id' => $id]);
            } else {
                if ((int) $this->db->wert('SELECT COUNT(*) FROM klassen_vorlage') >= self::MAX_VORLAGEN) {
                    throw new FachFehler(t('Es gibt bereits {n} eigene Vorlagen. Bitte zuerst nicht mehr benötigte löschen.', ['n' => self::MAX_VORLAGEN]));
                }
                $id = $this->db->insert('klassen_vorlage', $felder + ['demo' => $demo ? 1 : 0, 'erstellt_von' => $benutzerId > 0 ? $benutzerId : null]);
            }
            (new Protokoll($this->db))->eintragen($turnierId, 'klassen_vorlage', $id, 'gespeichert', ['name' => $name, 'anzahl' => count($klassen)], false);
            return ['id' => $id, 'anzahl' => count($klassen), 'ersetzt' => $eigene !== []];
        });
    }

    /**
     * Klassen einer eigenen Vorlage (nur wenn für diesen Benutzer sichtbar).
     *
     * @return list<array<string, mixed>>
     */
    public function laden(string $schluessel, int $benutzerId, bool $demo): array
    {
        $id = self::id($schluessel);
        $daten = $id === null ? null : $this->db->wert(
            'SELECT daten FROM klassen_vorlage WHERE id = ? AND (demo = 0 OR erstellt_von = ?)',
            [$id, $benutzerId],
        );
        if ($daten === null) {
            throw new FachFehler(t('Bitte eine Vorlage auswählen.'));
        }
        $klassen = json_decode((string) $daten, true);
        return is_array($klassen) ? array_values(array_filter($klassen, 'is_array')) : [];
    }

    public function loeschen(int $id, int $benutzerId, bool $admin, ?int $turnierId = null): string
    {
        $v = $this->db->eine('SELECT id, name, erstellt_von FROM klassen_vorlage WHERE id = ?', [$id]);
        if ($v === null || (!$admin && (int) ($v['erstellt_von'] ?? 0) !== $benutzerId)) {
            throw new FachFehler(t('Die Vorlage gibt es nicht oder sie gehört nicht Ihnen.'));
        }
        $this->db->delete('klassen_vorlage', ['id' => $id]);
        (new Protokoll($this->db))->eintragen($turnierId, 'klassen_vorlage', $id, 'geloescht', ['name' => $v['name']], false);
        return (string) $v['name'];
    }

    public static function istEigene(string $schluessel): bool
    {
        return str_starts_with($schluessel, self::PRAEFIX);
    }

    public static function id(string $schluessel): ?int
    {
        $rest = substr($schluessel, strlen(self::PRAEFIX));
        return self::istEigene($schluessel) && ctype_digit($rest) ? (int) $rest : null;
    }

    /**
     * Klassen des Turniers im Vorlagenformat (Sortierung ab 1, rundenabhängige Regeln als 'regeln').
     *
     * @return list<array<string, mixed>>
     */
    private function klassen(int $turnierId): array
    {
        $zeilen = $this->db->alle('SELECT * FROM klasse WHERE turnier_id = ? ORDER BY sortierung, code, id', [$turnierId]);
        $regeln = [];
        foreach ($this->db->alle(
            'SELECT r.klasse_id, r.ab_runde, r.kumite_form, r.erlaubte_kata, r.wertung FROM klasse_regel r
               JOIN klasse k ON k.id = r.klasse_id WHERE k.turnier_id = ? ORDER BY r.id',
            [$turnierId],
        ) as $r) {
            $regeln[(int) $r['klasse_id']][] = [
                'ab_runde' => $r['ab_runde'],
                'kumite_form' => $r['kumite_form'],
                'erlaubte_kata' => $r['erlaubte_kata'],
                'wertung' => $r['wertung'],
            ];
        }
        $klassen = [];
        foreach ($zeilen as $i => $z) {
            $k = array_intersect_key($z, array_flip(self::FELDER));
            $k['sortierung'] = $i + 1;
            $k['regeln'] = $regeln[(int) $z['id']] ?? [];
            $klassen[] = $k;
        }
        return $klassen;
    }
}
