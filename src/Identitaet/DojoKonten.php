<?php

declare(strict_types=1);

namespace Wettkampf\Identitaet;

use Wettkampf\Domain\FachFehler;
use Wettkampf\Kern\Db\Database;
use Wettkampf\Kern\Mail\Postausgang;
use Wettkampf\Kern\Protokoll;

/**
 * Selbst angelegte Dojo-Konten (bei der Online-Anmeldung), E-Mail-Bestätigung und „Passwort vergessen“.
 *
 * Sicherheit (OWASP A01/A07):
 * - Ein neues Konto ist erst nach Bestätigung der E-Mail-Adresse nutzbar; unbestätigte Konten verfallen nach 7 Tagen.
 * - Es sieht nur die eigenen Anmeldungen. Zugriff auf ein Dojo (Starter, Ergebnisse, Portal) erst, wenn die
 *   Wettkampfleitung es bei der Freigabe zuordnet – sonst könnte sich jeder als bestehendes Dojo ausgeben.
 * - Antworten verraten nie, ob es eine E-Mail-Adresse schon gibt (gleiche Meldung, Hinweis nur per Mail).
 * - Einmal-Links: zufälliges Token, gespeichert nur als SHA-256, begrenzt gültig, nach Gebrauch gelöscht.
 * - Selbst angelegte Konten gelten bis zu einer festen Zahl Monate nach dem (letzten) Turnier und werden danach
 *   gelöscht; je Turnier ist eine neue Anmeldung nötig.
 */
final class DojoKonten
{
    public const ZWECK_BESTAETIGEN = 'bestaetigen';
    public const ZWECK_PASSWORT = 'passwort';
    /** neue E-Mail-Adresse eines bestehenden Kontos (Spalte email) */
    public const ZWECK_EMAIL = 'email';
    private const BESTAETIGEN_STUNDEN = 72;
    private const PASSWORT_MINUTEN = 60;
    private const EMAIL_STUNDEN = 24;
    private const UNBESTAETIGT_TAGE = 7;

    public function __construct(private readonly Database $db) {}

    /**
     * Konto bei der Online-Anmeldung anlegen bzw. mit einem noch unbestätigten Konto derselben Adresse verbinden.
     * Gibt es schon ein bestätigtes Konto zur Adresse, steht nur ein Hinweis in der Mail (keine Verknüpfung –
     * die Anmeldung erscheint dort trotzdem, weil sie dieselbe E-Mail-Adresse trägt).
     * Den Bestätigungslink enthält die Eingangsbestätigung der Anmeldung (Meldung\Adressbestaetigung).
     *
     * @param array<string, mixed> $daten konto_vorname, konto_nachname, konto_passwort, konto_passwort2
     * @param string $ablauf Konto gültig bis (Y-m-d)
     * @return array{konto: int|null, mail: string} neues bzw. erneuertes Konto (wartet auf Bestätigung) und Text für die Mail
     */
    public function anlegenFuerAnmeldung(array $daten, string $email, string $anmeldungUuid, string $ablauf, string $turnierName, Postausgang $post): array
    {
        $passwort = text_wert($daten['konto_passwort'] ?? '');
        if ($passwort !== text_wert($daten['konto_passwort2'] ?? '')) {
            throw new FachFehler(t('Die beiden Passwörter stimmen nicht überein.'));
        }
        Konten::passwortPruefen($passwort);
        $email = Konten::email($email);
        $this->aufraeumen();
        $vorhanden = $this->db->eine('SELECT id, bestaetigung_offen, aktiv FROM benutzer WHERE email = ?', [$email]);

        if ($vorhanden !== null && !(int) $vorhanden['bestaetigung_offen']) {
            return ['konto' => null, 'mail' => !(int) $vorhanden['aktiv'] ? ''
                : t('bei der Online-Anmeldung zu „{turnier}“ wurde ein Konto für diese E-Mail-Adresse gewünscht. Für diese Adresse gibt es bereits ein Konto, deshalb wurde kein neues angelegt. Ihre Anmeldung ist trotzdem eingegangen – den Bearbeitungsstand sehen Sie jederzeit über den Bearbeitungslink aus der Eingangsbestätigung.', ['turnier' => $turnierName]) . "\n"
                . t('Zum bestehenden Konto: {link} (Passwort vergessen? {link_vergessen})', ['link' => $post->link('login'), 'link_vergessen' => $post->link('passwort-vergessen')])];
        }

        $id = $this->db->transaktion(function () use ($vorhanden, $daten, $email, $passwort, $ablauf) {
            if ($vorhanden !== null) {
                $id = (int) $vorhanden['id']; // unbestätigtes Konto: Angaben erneuern; ältere Links gelten nicht mehr
                $this->db->update('benutzer', ['passwort_hash' => password_hash($passwort, PASSWORD_DEFAULT)], ['id' => $id]);
                $this->db->delete('konto_token', ['benutzer_id' => $id]);
            } else {
                $id = (new Konten($this->db))->anlegen([
                    'email' => $email, 'vorname' => $daten['konto_vorname'] ?? '', 'nachname' => $daten['konto_nachname'] ?? '',
                ], $passwort, false);
                $this->db->update('benutzer', ['bestaetigung_offen' => 1], ['id' => $id]);
            }
            $this->verlaengern($id, $ablauf);
            return $id;
        });
        $this->verknuepfen($id, $anmeldungUuid);
        return ['konto' => $id, 'mail' => t('Derselbe Link bestätigt auch den gewünschten Dojo-Zugang. Danach melden Sie sich mit Ihrer E-Mail-Adresse und Ihrem Passwort an und sehen unter „Meine Meldungen“ jederzeit den Bearbeitungsstand. Ohne Bestätigung wird der Zugang nach {tage} Tagen gelöscht.', ['tage' => self::UNBESTAETIGT_TAGE]) . "\n"
            . t('Das Konto gilt bis {datum} und wird danach automatisch gelöscht. Für jedes weitere Turnier ist eine neue Anmeldung nötig (angemeldet verlängert sie das Konto).', ['datum' => datum_de(date('Y-m-d', (int) strtotime($ablauf)))])];
    }

    /** Anmeldung einem Konto zuordnen (angemeldet abgeschickt bzw. bei der Kontoanlage). */
    public function verknuepfen(int $benutzerId, string $anmeldungUuid): void
    {
        if ($this->db->wert('SELECT benutzer_id FROM konto_anmeldung WHERE benutzer_id = ? AND anmeldung_uuid = ?', [$benutzerId, $anmeldungUuid]) === null) {
            $this->db->insert('konto_anmeldung', ['benutzer_id' => $benutzerId, 'anmeldung_uuid' => $anmeldungUuid, 'erstellt_am' => date('Y-m-d H:i:s')]);
        }
    }

    /** Ablaufdatum eines selbst angelegten Kontos nach hinten schieben (nie verkürzen; Konten ohne Ablauf bleiben ohne). */
    public function verlaengern(int $benutzerId, string $ablauf): void
    {
        $alt = $this->db->eine('SELECT ablauf_am, bestaetigung_offen FROM benutzer WHERE id = ?', [$benutzerId]);
        // selbst angelegt = mit Ablaufdatum bzw. noch unbestätigt; von der Administration angelegte Konten laufen nie ab
        if ($alt === null || ($alt['ablauf_am'] === null && !(int) $alt['bestaetigung_offen'])) {
            return;
        }
        if ($alt['ablauf_am'] === null || (string) $alt['ablauf_am'] < $ablauf) {
            $this->db->update('benutzer', ['ablauf_am' => $ablauf], ['id' => $benutzerId]);
        }
    }

    /** E-Mail bestätigen. @return int Konto */
    public function bestaetigen(string $token): int
    {
        $t = $this->tokenPruefen($token, self::ZWECK_BESTAETIGEN)
            ?? throw new FachFehler(t('Der Bestätigungslink ist ungültig oder abgelaufen. Einen neuen Link gibt es über „Passwort vergessen“.'));
        $id = (int) $t['benutzer_id'];
        $this->freischalten($id);
        // Die Adresse ist damit nachgewiesen: auch ihre Anmeldungen gelten als bestätigt (Einwilligungen nur über deren eigenen Link)
        $this->db->query(
            'UPDATE anmeldung_bestaetigung SET bestaetigt_am = ? WHERE bestaetigt_am IS NULL AND einladung IS NULL AND email = ?',
            [date('Y-m-d H:i:s'), (string) $this->db->wert('SELECT email FROM benutzer WHERE id = ?', [$id])],
        );
        return $id;
    }

    /** Unbestätigtes Konto nutzbar machen: Die Adresse ist über einen Link nachgewiesen. */
    public function freischalten(int $id): void
    {
        $this->db->update('benutzer', ['bestaetigung_offen' => 0], ['id' => $id]);
        $this->db->delete('konto_token', ['benutzer_id' => $id, 'zweck' => self::ZWECK_BESTAETIGEN]);
        (new Protokoll($this->db))->eintragen(null, 'benutzer', $id, 'email_bestaetigt');
    }

    /** Adresse zu einem gültigen Bestätigungslink (Konto bzw. neue Adresse), null = ungültig oder abgelaufen. */
    public function adresseZumLink(string $token, string $zweck): ?string
    {
        $t = $this->tokenPruefen($token, $zweck);
        return $t === null ? null : (string) ($t['email'] ?? $this->db->wert('SELECT email FROM benutzer WHERE id = ?', [$t['benutzer_id']]));
    }

    /**
     * Neue E-Mail-Adresse eines Kontos: Link an die neue Adresse, bis dahin gilt die bisherige.
     *
     * @return bool false = Grenze je Empfänger erreicht, nichts verschickt
     */
    public function emailWechsel(int $id, string $neu, Postausgang $post): bool
    {
        $neu = (new Konten($this->db))->freieEmail($neu, $id);
        return $this->db->transaktion(function () use ($id, $neu, $post): bool {
            $token = $this->token($id, self::ZWECK_EMAIL, self::EMAIL_STUNDEN * 60, $neu);
            return $post->einreihenOeffentlich($neu, t('Bitte neue E-Mail-Adresse bestätigen'), t('Guten Tag,') . "\n\n"
                . t('diese Adresse soll künftig für ein Konto bei Taikai – Karate gelten. Bitte bestätigen Sie sie innerhalb von {stunden} Stunden mit diesem Link:', ['stunden' => self::EMAIL_STUNDEN]) . "\n\n"
                . $post->link('konto/email/' . $token) . "\n\n"
                . t('Bis dahin gilt die bisherige Adresse. Sie haben das nicht veranlasst? Dann ignorieren Sie diese E-Mail.') . "\n" . self::fuss(), 'konto_email_bestaetigen');
        });
    }

    /** Neue Adresse, die noch auf die Bestätigung wartet. */
    public function emailOffen(int $id): ?string
    {
        $email = $this->db->wert('SELECT email FROM konto_token WHERE benutzer_id = ? AND zweck = ? AND ablauf >= ?', [$id, self::ZWECK_EMAIL, date('Y-m-d H:i:s')]);
        return is_string($email) ? $email : null;
    }

    /**
     * Neue Adresse bestätigt: ab jetzt gilt sie.
     *
     * @return array{alt: string, neu: string}
     */
    public function emailBestaetigen(string $token): array
    {
        return $this->db->transaktion(function () use ($token): array {
            $t = $this->tokenPruefen($token, self::ZWECK_EMAIL);
            $alt = $t === null ? null : $this->db->wert('SELECT email FROM benutzer WHERE id = ? AND aktiv = 1', [$t['benutzer_id']]);
            if ($t === null || $alt === null) {
                throw new FachFehler(t('Der Bestätigungslink ist ungültig oder abgelaufen. Bitte die Adresse unter „Konto & Sicherheit“ erneut ändern.'));
            }
            $neu = (string) $t['email'];
            (new Konten($this->db))->emailSetzen((int) $t['benutzer_id'], $neu);
            return ['alt' => (string) $alt, 'neu' => $neu];
        });
    }

    /**
     * „Passwort vergessen“: Link zum Neusetzen (bzw. bei unbestätigtem Konto ein neuer Bestätigungslink).
     * Gibt nie preis, ob die Adresse bekannt ist.
     */
    public function passwortVergessen(string $email, Postausgang $post): void
    {
        $this->aufraeumen();
        $konto = $this->db->eine('SELECT id, bestaetigung_offen FROM benutzer WHERE email = ? AND aktiv = 1', [Konten::email($email)]);
        if ($konto === null) {
            return;
        }
        if ((int) $konto['bestaetigung_offen']) {
            $token = $this->token((int) $konto['id'], self::ZWECK_BESTAETIGEN, self::BESTAETIGEN_STUNDEN * 60);
            $post->einreihen(Konten::email($email), t('Bitte E-Mail-Adresse bestätigen'), t('Guten Tag,') . "\n\n" . t('Ihr Konto ist noch nicht bestätigt. Bitte bestätigen Sie die Adresse mit diesem Link:') . "\n\n"
                . $post->link('konto/bestaetigen/' . $token) . "\n" . self::fuss(), 'konto_bestaetigen');
            return;
        }
        $token = $this->token((int) $konto['id'], self::ZWECK_PASSWORT, self::PASSWORT_MINUTEN);
        $post->einreihen(Konten::email($email), t('Passwort neu setzen'), t('Guten Tag,') . "\n\n"
            . t('für Ihr Konto wurde ein neues Passwort angefordert. Mit diesem Link (gültig {minuten} Minuten, nur einmal) setzen Sie es:', ['minuten' => self::PASSWORT_MINUTEN]) . "\n\n"
            . $post->link('passwort-neu/' . $token) . "\n\n"
            . t('Sie haben nichts angefordert? Dann ignorieren Sie diese E-Mail – Ihr Passwort bleibt unverändert.') . "\n" . self::fuss(), 'passwort_vergessen');
    }

    /** Gehört das Token zu einem gültigen Passwort-Link? */
    public function passwortTokenGueltig(string $token): bool
    {
        return $this->tokenPruefen($token, self::ZWECK_PASSWORT) !== null;
    }

    public function passwortNeu(string $token, string $passwort, string $wiederholung): void
    {
        $t = $this->tokenPruefen($token, self::ZWECK_PASSWORT)
            ?? throw new FachFehler(t('Der Link ist ungültig oder abgelaufen – bitte unter „Passwort vergessen“ einen neuen anfordern.'));
        if ($passwort !== $wiederholung) {
            throw new FachFehler(t('Die beiden Passwörter stimmen nicht überein.'));
        }
        (new Konten($this->db))->passwortSetzen((int) $t['benutzer_id'], $passwort);
        // alle offenen Passwort-Links dieses Kontos verfallen
        $this->db->query('DELETE FROM konto_token WHERE benutzer_id = ? AND zweck = ?', [$t['benutzer_id'], self::ZWECK_PASSWORT]);
    }

    /**
     * Abgelaufene Konten und Links löschen: selbst angelegte Konten nach ihrem Ablaufdatum (außer mit Leitungs- oder
     * Administrationsrechten), unbestätigte nach 7 Tagen. @return int gelöschte Konten
     */
    public function aufraeumen(?int $jetzt = null): int
    {
        $jetzt ??= time();
        $this->db->query('DELETE FROM konto_token WHERE ablauf < ?', [date('Y-m-d H:i:s', $jetzt)]);
        $ids = array_map('intval', $this->db->spalte(
            'SELECT id FROM benutzer b WHERE ist_admin = 0 AND NOT EXISTS (SELECT 1 FROM turnier_rolle r WHERE r.benutzer_id = b.id)
               AND ((ablauf_am IS NOT NULL AND ablauf_am < ?) OR (bestaetigung_offen = 1 AND erstellt_am < ?))',
            [date('Y-m-d', $jetzt), date('Y-m-d H:i:s', $jetzt - self::UNBESTAETIGT_TAGE * 86400)],
        ));
        foreach ($ids as $id) {
            $this->db->delete('konto_anmeldung', ['benutzer_id' => $id]);
            $this->db->delete('konto_token', ['benutzer_id' => $id]);
            $this->db->delete('benutzer', ['id' => $id]);
            (new Protokoll($this->db))->eintragen(null, 'benutzer', $id, 'abgelaufen_geloescht');
        }
        return count($ids);
    }

    /** Neues Einmal-Token (ältere desselben Zwecks verfallen). @return string Klartext für den Link */
    private function token(int $benutzerId, string $zweck, int $minuten, ?string $email = null): string
    {
        $this->db->query('DELETE FROM konto_token WHERE benutzer_id = ? AND zweck = ?', [$benutzerId, $zweck]);
        $token = bin2hex(random_bytes(32));
        $this->db->insert('konto_token', [
            'benutzer_id' => $benutzerId, 'zweck' => $zweck, 'email' => $email, 'token_hash' => hash('sha256', $token),
            'ablauf' => date('Y-m-d H:i:s', time() + $minuten * 60), 'erstellt_am' => date('Y-m-d H:i:s'),
        ]);
        return $token;
    }

    /** @return array<string, mixed>|null */
    private function tokenPruefen(string $token, string $zweck): ?array
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $t = $this->db->eine('SELECT * FROM konto_token WHERE token_hash = ? AND zweck = ?', [hash('sha256', $token), $zweck]);
        return $t !== null && (string) $t['ablauf'] >= date('Y-m-d H:i:s') ? $t : null;
    }

    private static function fuss(): string
    {
        return "\n-- \n" . t('Diese Nachricht wurde automatisch von Taikai – Karate verschickt.');
    }
}
