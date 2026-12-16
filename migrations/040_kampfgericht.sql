-- Kampfgericht je Turnier (optional): Hauptkampfrichter (turnier_rolle.rolle = 'hauptkampfrichter'), Kampfrichter und
-- Obleute je Tatami, Aufwandsentschädigung mit Quittung (bar, Unterschrift auf Papier).
-- Wird online gepflegt: weder im Turnierpaket (Hallen-Laptop) noch in der Turniersicherung; die Personenangaben werden mit
-- der Löschfrist des Turniers pseudonymisiert. Eigene Tabelle statt turnier.einstellungen, weil die Einstellungen bei der
-- Rückgabe vom Hallen-Laptop überschrieben werden.
CREATE TABLE kampfgericht (
    turnier_id {{FK}} NOT NULL PRIMARY KEY,
    aktiv INTEGER NOT NULL DEFAULT 1,
    soll_obmann INTEGER NOT NULL DEFAULT 1,
    soll_kampfrichter INTEGER NOT NULL DEFAULT 5,
    satz_obmann_cent INTEGER NOT NULL DEFAULT 0,
    satz_kampfrichter_cent INTEGER NOT NULL DEFAULT 0,
    zahlstelle VARCHAR(600) NOT NULL DEFAULT '',
    quittung_text VARCHAR(1000) NOT NULL DEFAULT '',
    quittung_praefix VARCHAR(20) NOT NULL DEFAULT 'KR',
    quittung_zaehler INTEGER NOT NULL DEFAULT 0,
    FOREIGN KEY (turnier_id) REFERENCES turnier(id) ON DELETE CASCADE
){{OPTS}};

CREATE TABLE kampfrichter (
    id {{PK}},
    turnier_id {{FK}} NOT NULL,
    tatami_id {{FK}} NULL,
    funktion VARCHAR(20) NOT NULL DEFAULT 'kampfrichter',
    vorname VARCHAR(100) NOT NULL,
    nachname VARCHAR(100) NOT NULL,
    verein VARCHAR(200) NOT NULL DEFAULT '',
    lizenz VARCHAR(100) NOT NULL DEFAULT '',
    email VARCHAR(190) NULL,
    telefon VARCHAR(50) NULL,
    anschrift VARCHAR(300) NULL,
    bemerkung VARCHAR(500) NULL,
    betrag_cent INTEGER NULL,
    fahrtkosten_cent INTEGER NOT NULL DEFAULT 0,
    quittung_nr VARCHAR(40) NULL,
    ausgezahlt_am VARCHAR(19) NULL,
    ausgezahlt_von VARCHAR(100) NULL,
    erstellt_am VARCHAR(19) NOT NULL,
    FOREIGN KEY (turnier_id) REFERENCES turnier(id) ON DELETE CASCADE,
    FOREIGN KEY (tatami_id) REFERENCES tatami(id) ON DELETE SET NULL
){{OPTS}};
CREATE INDEX idx_kampfrichter_turnier ON kampfrichter(turnier_id, tatami_id);
