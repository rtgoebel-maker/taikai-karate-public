<?php

declare(strict_types=1);

namespace Wettkampf\Meldung;

use Wettkampf\Identitaet\DojoKonten;
use Wettkampf\Kern\Db\Database;
use Wettkampf\Kern\Protokoll;

/**
 * Bestätigung der E-Mail-Adresse einer Online-Anmeldung (Double-Opt-in): Bis der Link aus der Eingangsbestätigung
 * angeklickt ist, gehen keine weiteren Mails an die Adresse. Derselbe Link bestätigt den dabei gewünschten Dojo-Zugang und
 * die Einwilligung zu Einladungen. Die Anmeldung selbst gilt auch ohne Bestätigung.
 *
 * Anmeldungen ohne Eintrag (Altbestand, ohne E-Mail-Versand, aus einem Turnierpaket) gelten als bestätigt.
 */
final class Adressbestaetigung
{
    /** So lange wartet eine Einwilligung zu Einladungen auf die Bestätigung, danach wird sie verworfen. */
    public const EINLADUNG_TAGE = 7;

    public function __construct(private readonly Database $db, private readonly Einladungen $einladungen) {}

    /**
     * Bestätigung (neu) anfordern, z. B. nach dem Absenden oder einer geänderten Adresse.
     *
     * @param array<string, mixed> $anmeldung
     * @param int|null $kontoId dabei angelegter, noch unbestätigter Dojo-Zugang
     * @param array<string, string>|null $einladung Einladungen::angaben()
     * @return string Klartext-Token für den Link
     */
    public function beginnen(array $anmeldung, ?int $kontoId = null, ?array $einladung = null): string
    {
        $this->aufraeumen();
        $token = bin2hex(random_bytes(32));
        $this->db->transaktion(function () use ($anmeldung, $kontoId, $einladung, $token): void {
            if ($kontoId !== null) {
                // Wer die Adresse kennt, kann das unbestätigte Konto mit eigenem Passwort neu anlegen: ältere Links dürfen es nicht freischalten
                $this->db->update('anmeldung_bestaetigung', ['benutzer_id' => null], ['benutzer_id' => $kontoId]);
            }
            $this->eintragen($anmeldung, $token, $kontoId, $einladung, null);
        });
        return $token;
    }

    /**
     * Adresse ist schon nachgewiesen (Anmeldung mit einem Konto derselben Adresse).
     *
     * @param array<string, mixed> $anmeldung
     */
    public function nachgewiesen(array $anmeldung): void
    {
        $this->eintragen($anmeldung, bin2hex(random_bytes(32)), null, null, date('Y-m-d H:i:s'));
    }

    /**
     * Neuer Link für eine offene Bestätigung (der bisherige gilt nicht mehr); Zugang und Einwilligung bleiben vorgemerkt.
     *
     * @param array<string, mixed> $anmeldung
     */
    public function erneut(array $anmeldung): string
    {
        $zeile = $this->zeile($anmeldung);
        if ($zeile === null || $zeile['email'] !== self::adresse($anmeldung)) {
            return $this->beginnen($anmeldung);
        }
        $token = bin2hex(random_bytes(32));
        $this->db->update('anmeldung_bestaetigung', ['token_hash' => hash('sha256', $token)], ['anmeldung_uuid' => $anmeldung['uuid']]);
        return $token;
    }

    /**
     * Wartet die Adresse der Anmeldung noch auf die Bestätigung?
     *
     * @param array<string, mixed> $anmeldung
     */
    public function offen(array $anmeldung): bool
    {
        $zeile = $this->zeile($anmeldung);
        return $zeile !== null && ($zeile['bestaetigt_am'] === null || $zeile['email'] !== self::adresse($anmeldung));
    }

    /**
     * Einwilligung zu Einladungen bei einer Änderung der Anmeldung: sofort, wenn die Adresse nachgewiesen ist, sonst vormerken.
     *
     * @param array<string, mixed> $anmeldung
     * @param array<string, string> $einladung Einladungen::angaben()
     */
    public function einwilligen(array $anmeldung, array $einladung): void
    {
        if ($this->offen($anmeldung)) {
            $this->db->update('anmeldung_bestaetigung', ['einladung' => self::json($einladung), 'erstellt_am' => date('Y-m-d H:i:s')], ['anmeldung_uuid' => $anmeldung['uuid']]);
            return;
        }
        $this->einladungen->eintragen(self::adresse($anmeldung), $einladung, $this->zeile($anmeldung) !== null);
    }

    /**
     * Was bestätigt der Link? null = ungültig.
     *
     * @return array{anmeldung: array<string, mixed>, email: string, bestaetigt: bool, konto: int|null, einladung: array<string, string>|null}|null
     */
    public function perToken(string $token): ?array
    {
        $z = preg_match('/^[0-9a-f]{64}$/', $token) === 1
            ? $this->db->eine('SELECT * FROM anmeldung_bestaetigung WHERE token_hash = ?', [hash('sha256', $token)]) : null;
        $anmeldung = $z === null ? null : $this->db->eine('SELECT * FROM anmeldung WHERE uuid = ?', [$z['anmeldung_uuid']]);
        if ($z === null || $anmeldung === null || $z['email'] !== self::adresse($anmeldung)) {
            return null;
        }
        $konto = $z['benutzer_id'] === null ? null : $this->db->wert('SELECT id FROM benutzer WHERE id = ? AND email = ? AND bestaetigung_offen = 1', [$z['benutzer_id'], $z['email']]);
        $einladung = json_decode((string) $z['einladung'], true);
        $grenze = date('Y-m-d H:i:s', time() - self::EINLADUNG_TAGE * 86400);
        return [
            'anmeldung' => $anmeldung,
            'email' => (string) $z['email'],
            'bestaetigt' => $z['bestaetigt_am'] !== null,
            'konto' => $konto === null ? null : (int) $konto,
            'einladung' => is_array($einladung) && ($einladung['eingewilligt_am'] ?? '') >= $grenze ? array_map('strval', $einladung) : null,
        ];
    }

    /**
     * Link angeklickt und bestätigt.
     *
     * @return array<string, mixed>|null Anmeldung bzw. null bei ungültigem Link
     */
    public function bestaetigen(string $token): ?array
    {
        return $this->db->transaktion(function () use ($token): ?array {
            $b = $this->perToken($token);
            if ($b === null || $b['bestaetigt']) {
                return $b['anmeldung'] ?? null;
            }
            $a = $b['anmeldung'];
            $this->db->update('anmeldung_bestaetigung', ['bestaetigt_am' => date('Y-m-d H:i:s'), 'benutzer_id' => null, 'einladung' => null], ['anmeldung_uuid' => $a['uuid']]);
            (new Protokoll($this->db))->eintragen((int) $a['turnier_id'], 'anmeldung', (int) $a['id'], 'email_bestaetigt');
            if ($b['konto'] !== null) {
                (new DojoKonten($this->db))->freischalten($b['konto']);
            }
            if ($b['einladung'] !== null) {
                $this->einladungen->eintragen($b['email'], $b['einladung'], true);
            }
            return $a;
        });
    }

    /**
     * Unbestätigte Anmeldungen eines Turniers (für die Liste der Leitung).
     *
     * @return array<string, true> UUID => true
     */
    public function offeneImTurnier(int $turnierId): array
    {
        return array_fill_keys(array_map('strval', $this->db->spalte(
            'SELECT b.anmeldung_uuid FROM anmeldung_bestaetigung b JOIN anmeldung a ON a.uuid = b.anmeldung_uuid
              WHERE a.turnier_id = ? AND (b.bestaetigt_am IS NULL OR b.email <> LOWER(a.email))',
            [$turnierId],
        )), true);
    }

    /** Nicht bestätigte Einwilligungen und Einträge gelöschter Anmeldungen entfernen (Speicherbegrenzung). */
    public function aufraeumen(?int $jetzt = null): void
    {
        $this->db->query(
            'UPDATE anmeldung_bestaetigung SET einladung = NULL WHERE einladung IS NOT NULL AND erstellt_am < ?',
            [date('Y-m-d H:i:s', ($jetzt ?? time()) - self::EINLADUNG_TAGE * 86400)],
        );
        $this->db->query('DELETE FROM anmeldung_bestaetigung WHERE NOT EXISTS (SELECT 1 FROM anmeldung a WHERE a.uuid = anmeldung_bestaetigung.anmeldung_uuid)');
    }

    /**
     * @param array<string, mixed> $anmeldung
     * @param array<string, string>|null $einladung
     */
    private function eintragen(array $anmeldung, string $token, ?int $kontoId, ?array $einladung, ?string $bestaetigtAm): void
    {
        $this->db->delete('anmeldung_bestaetigung', ['anmeldung_uuid' => $anmeldung['uuid']]);
        $this->db->insert('anmeldung_bestaetigung', [
            'anmeldung_uuid' => $anmeldung['uuid'], 'email' => self::adresse($anmeldung), 'token_hash' => hash('sha256', $token),
            'benutzer_id' => $kontoId, 'einladung' => $einladung === null ? null : self::json($einladung),
            'erstellt_am' => date('Y-m-d H:i:s'), 'bestaetigt_am' => $bestaetigtAm,
        ]);
    }

    /**
     * @param array<string, mixed> $anmeldung
     * @return array<string, mixed>|null
     */
    private function zeile(array $anmeldung): ?array
    {
        return $this->db->eine('SELECT * FROM anmeldung_bestaetigung WHERE anmeldung_uuid = ?', [$anmeldung['uuid']]);
    }

    /** @param array<string, mixed> $anmeldung */
    private static function adresse(array $anmeldung): string
    {
        return mb_strtolower(trim((string) $anmeldung['email']));
    }

    /** @param array<string, string> $einladung */
    private static function json(array $einladung): string
    {
        return json_encode($einladung, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
