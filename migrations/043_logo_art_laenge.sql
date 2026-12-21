-- Art des Turnierbildes war auf 20 Zeichen begrenzt, "ausschreibung_hintergrund" hat 25: MySQL (strikter Modus)
-- lehnte das Hintergrundbild der Ausschreibung mit Fehler 500 ab. SQLite prüft die Länge nicht.
{{NUR_MYSQL}}ALTER TABLE turnier_logo MODIFY art VARCHAR(40) NOT NULL;
