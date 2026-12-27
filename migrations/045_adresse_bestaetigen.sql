-- E-Mail-Adressen per Link bestätigen: Online-Anmeldung, Einladungen, Wechsel der Kontoadresse.

-- Bestätigung der Adresse einer Online-Anmeldung (Meldung\Adressbestaetigung). Bewusst eine eigene Tabelle über die UUID:
-- gehört nicht zum Turnierpaket. Anmeldungen ohne Zeile (von vor dieser Migration, ohne E-Mail-Versand, aus einem
-- Turnierpaket) gelten als bestätigt. einladung = vorgemerkte Einwilligung (JSON), erst mit der Bestätigung übernommen.
CREATE TABLE anmeldung_bestaetigung (
    anmeldung_uuid VARCHAR(36) NOT NULL PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    token_hash VARCHAR(64) NOT NULL UNIQUE,
    benutzer_id {{FK}} NULL,
    einladung TEXT NULL,
    erstellt_am VARCHAR(19) NOT NULL,
    bestaetigt_am VARCHAR(19) NULL,
    FOREIGN KEY (benutzer_id) REFERENCES benutzer(id) ON DELETE SET NULL
){{OPTS}};
CREATE INDEX idx_anmeldung_bestaetigung_email ON anmeldung_bestaetigung (email);

-- NULL = nicht bestätigt (auch alle Einwilligungen von vor dieser Migration): bleibt gespeichert, bekommt aber keine Einladungen
ALTER TABLE einladung ADD COLUMN bestaetigt_am VARCHAR(19) NULL;

-- Wechsel der Kontoadresse: neue Adresse, bis der Link angeklickt ist
ALTER TABLE konto_token ADD COLUMN email VARCHAR(190) NULL;
