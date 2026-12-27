-- Letzte erfolgreiche Anmeldung je Konto (Benutzerverwaltung). Die IP-Adresse wird nach Konten::IP_TAGE gelöscht.
ALTER TABLE benutzer ADD COLUMN letzte_anmeldung_am VARCHAR(19) NULL;
ALTER TABLE benutzer ADD COLUMN letzte_anmeldung_ip VARCHAR(45) NULL;
