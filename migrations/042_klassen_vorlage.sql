-- Eigene Klassen-Vorlagen: die Klassen eines Turniers (inkl. rundenabhängiger Regeln) als Vorlage für künftige Turniere.
-- Installationsweit für alle Turnierleitungen sichtbar (neben den eingebauten Vorlagen); enthält nur Klassendefinitionen,
-- keine Personenangaben. Vorlagen von Demo-Zugängen (demo = 1) sieht nur ihr Ersteller.
-- Löschen dürfen Ersteller und Admin. daten = JSON-Liste der Klassen (Felder der Tabelle klasse + 'regeln').
CREATE TABLE klassen_vorlage (
    id {{PK}},
    name VARCHAR(100) NOT NULL,
    anzahl INTEGER NOT NULL,
    daten {{GROSSTEXT}} NOT NULL,
    demo INTEGER NOT NULL DEFAULT 0,
    erstellt_von {{FK}} NULL,
    erstellt_am VARCHAR(19) NOT NULL,
    FOREIGN KEY (erstellt_von) REFERENCES benutzer(id) ON DELETE SET NULL
){{OPTS}};
