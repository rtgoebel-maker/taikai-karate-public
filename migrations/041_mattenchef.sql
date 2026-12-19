-- Kampfgericht: Mattenchef je Tatami (eigene Funktion mit eigenem Satz) und „Obmann im Wechsel“ – bei vielen Vereinen gibt es
-- keinen festen Obmann, die Kampfrichter übernehmen ihn reihum. Bestehende Kampfgerichte bleiben wie eingerichtet (fester Obmann,
-- kein Mattenchef); neue starten mit 1 Mattenchef + 6 Kampfrichter, Obmann im Wechsel (KampfgerichtService).
ALTER TABLE kampfgericht ADD COLUMN soll_mattenchef INTEGER NOT NULL DEFAULT 0;
ALTER TABLE kampfgericht ADD COLUMN satz_mattenchef_cent INTEGER NOT NULL DEFAULT 0;
ALTER TABLE kampfgericht ADD COLUMN obmann_wechsel INTEGER NOT NULL DEFAULT 0;
