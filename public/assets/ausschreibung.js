/*
 * Ausschreibung:
 * 1. Seiten: verteilt die Blöcke eines Blatts [data-ausschreibung] auf A4-Seiten gleicher Größe (Bildschirm wie Druck).
 *    Tabellen werden zeilenweise geteilt (Kopfzeile wiederholt, mindestens 3 Zeilen am Anfang), Blöcke mit data-mit-naechstem
 *    bleiben beim folgenden Block. Kopf- und Fußzeile stehen auf jeder Seite (Kopfzeile „ab Seite 2“ per CSS über
 *    .aus-folgeseite), die Seitenzahlen trägt das Skript nach dem Verteilen ein.
 * 2. Live-Vorschau beim Bearbeiten: form[data-aus-vorschau] schickt die Eingaben (ohne Datei-Upload) an die Vorschau-Adresse
 *    und zeigt die Antwort im Rahmen rechts (srcdoc) – gespeichert wird erst mit dem Knopf.
 */
'use strict';

(() => {
    const passt = (inhalt) => inhalt.scrollHeight <= inhalt.clientHeight + 1;

    const paginieren = (blatt) => {
        const inhalt = blatt.querySelector('.aus-inhalt');
        if (!inhalt || blatt.dataset.seiten) { return; }
        blatt.dataset.seiten = '1';
        const bloecke = Array.from(inhalt.children);
        bloecke.forEach((b) => b.remove());
        blatt.classList.add('aus-seite');
        const vorlage = blatt.cloneNode(true);
        let seite = blatt;
        let ziel = inhalt;
        const seiten = [blatt];

        const neueSeite = () => {
            const neu = vorlage.cloneNode(true);
            neu.classList.add('aus-folgeseite');
            seite.after(neu);
            seiten.push(neu);
            seite = neu;
            ziel = neu.querySelector('.aus-inhalt');
            return ziel;
        };
        // Überschriften u. Ä. am Seitenende auf die neue Seite mitnehmen
        const mitnehmen = (alt, neu) => {
            const mit = [];
            while (alt.children.length > 1 && alt.lastElementChild.hasAttribute('data-mit-naechstem')) {
                mit.unshift(alt.lastElementChild);
                alt.lastElementChild.remove();
            }
            neu.prepend(...mit);
        };
        const leereTabelle = (block) => {
            const kopie = block.cloneNode(true);
            kopie.querySelector('tbody').replaceChildren();
            return kopie;
        };

        for (const block of bloecke) {
            ziel.appendChild(block);
            if (passt(ziel)) { continue; }
            const zeilen = Array.from(block.querySelectorAll('tbody > tr'));
            if (zeilen.length > 1) {
                // Tabelle zeilenweise verteilen
                block.remove();
                let teil = leereTabelle(block);
                ziel.appendChild(teil);
                // Anfang nicht mit einer einzelnen Zeile am Seitenende: mindestens 3 Zeilen, sonst ganz auf die neue Seite
                const mindest = Math.min(3, zeilen.length);
                zeilen.slice(0, mindest).forEach((zeile) => teil.querySelector('tbody').appendChild(zeile));
                if (!passt(ziel) && ziel.children.length > 1) {
                    teil.remove();
                    const alt = ziel;
                    neueSeite();
                    mitnehmen(alt, ziel);
                    ziel.appendChild(teil);
                }
                for (const zeile of zeilen.slice(mindest)) {
                    teil.querySelector('tbody').appendChild(zeile);
                    if (passt(ziel)) { continue; }
                    zeile.remove();
                    const alt = ziel;
                    if (!teil.querySelector('tbody').children.length) { teil.remove(); }
                    neueSeite();
                    if (alt.children.length) { mitnehmen(alt, ziel); }
                    teil = leereTabelle(block);
                    ziel.appendChild(teil);
                    teil.querySelector('tbody').appendChild(zeile);
                }
                continue;
            }
            if (ziel.children.length > 1) {
                block.remove();
                const alt = ziel;
                neueSeite();
                mitnehmen(alt, ziel);
                ziel.appendChild(block);
            }
            // ein einzelner Block größer als eine Seite bleibt allein auf seiner Seite
        }
        // Fußzeile: „Seite x von n“
        seiten.forEach((s, i) => {
            s.querySelectorAll('[data-seite-nr]').forEach((nr) => { nr.textContent = String(i + 1); });
            s.querySelectorAll('[data-seiten]').forEach((n) => { n.textContent = String(seiten.length); });
        });
    };

    const alleSeiten = () => document.querySelectorAll('[data-ausschreibung]').forEach(paginieren);
    // erst wenn Bilder (Logos) und Schriften geladen sind – beide ändern die Höhe
    window.addEventListener('load', () => {
        if (document.fonts && document.fonts.ready) {
            document.fonts.ready.then(alleSeiten);
        } else {
            alleSeiten();
        }
    });

    document.addEventListener('DOMContentLoaded', () => {
        const formular = document.querySelector('form[data-aus-vorschau]');
        let rahmen = document.querySelector('iframe[name="aus-vorschau"]');
        if (!formular || !rahmen) { return; }
        // neuer Rahmen je Aktualisierung, nach dem Laden getauscht: kein Flackern, Scrollstand bleibt, kein Verlaufseintrag
        const zeigen = (html) => {
            const neu = rahmen.cloneNode(false);
            neu.removeAttribute('src');
            neu.style.position = 'absolute';
            neu.style.visibility = 'hidden';
            neu.addEventListener('load', () => {
                const stand = rahmen.contentWindow ? rahmen.contentWindow.scrollY : 0;
                neu.style.position = '';
                neu.style.visibility = '';
                rahmen.replaceWith(neu);
                rahmen = neu;
                // Seiten werden erst nach Schriften/Bildern verteilt – Scrollstand danach setzen
                setTimeout(() => { if (neu.contentWindow) { neu.contentWindow.scrollTo(0, stand); } }, 150);
            }, { once: true });
            neu.srcdoc = html;
            rahmen.after(neu);
        };
        let warten = null;
        let laufend = null;
        // per fetch statt Formular-Navigation: kein Eintrag im Browserverlauf je Änderung; ohne Datei-Upload
        const aktualisieren = () => {
            const daten = new FormData(formular);
            formular.querySelectorAll('input[type=file]').forEach((d) => daten.delete(d.name));
            if (laufend) { laufend.abort(); }
            laufend = new AbortController();
            fetch(formular.dataset.ausVorschau, { method: 'POST', body: daten, credentials: 'same-origin', signal: laufend.signal })
                .then((antwort) => antwort.text())
                .then(zeigen)
                .catch(() => {});
        };
        ['input', 'change'].forEach((art) => formular.addEventListener(art, (ereignis) => {
            if (ereignis.target.type === 'file') { return; }
            clearTimeout(warten);
            warten = setTimeout(aktualisieren, 500);
        }));
        // Deckkraft-Anzeige am Schieberegler mitführen
        formular.querySelectorAll('input[type=range][data-anzeige]').forEach((regler) => {
            const anzeige = document.getElementById(regler.dataset.anzeige);
            regler.addEventListener('input', () => { if (anzeige) { anzeige.textContent = regler.value; } });
        });
    });
})();
