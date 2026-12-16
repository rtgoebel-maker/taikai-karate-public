<?php

declare(strict_types=1);

use Wettkampf\Kampfgericht\Http\KampfgerichtController;
use Wettkampf\Kern\Http\Router;

/*
 * Routen des Moduls Kampfgericht. Zugang siehe Router::ZUGANG: 'kampfgericht' = Leitung oder Hauptkampfrichter des Turniers,
 * 'turnier' = nur Leitung (Einschalten, Hauptkampfrichter, Abrechnung, Quittungen).
 * Online geführt: die POST-Routen stehen in Sync\Http\FuehrungPruefung::AUSNAHMEN.
 */
return static function (Router $r): void {
    $r->get('/kampfgericht', [KampfgerichtController::class, 'meine'], 'konto');
    $r->get('/turnier/{id}/kampfgericht', [KampfgerichtController::class, 'index'], 'kampfgericht');
    $r->post('/turnier/{id}/kampfgericht/einschalten', [KampfgerichtController::class, 'einschalten'], 'turnier');
    $r->post('/turnier/{id}/kampfgericht/soll', [KampfgerichtController::class, 'soll'], 'kampfgericht');
    $r->post('/turnier/{id}/kampfgericht/person', [KampfgerichtController::class, 'anlegen'], 'kampfgericht');
    $r->get('/turnier/{id}/kampfgericht/person/{pid}', [KampfgerichtController::class, 'bearbeiten'], 'kampfgericht');
    $r->post('/turnier/{id}/kampfgericht/person/{pid}', [KampfgerichtController::class, 'speichern'], 'kampfgericht');
    $r->post('/turnier/{id}/kampfgericht/person/{pid}/einteilen', [KampfgerichtController::class, 'einteilen'], 'kampfgericht');
    $r->post('/turnier/{id}/kampfgericht/person/{pid}/loeschen', [KampfgerichtController::class, 'loeschen'], 'kampfgericht');
    $r->get('/turnier/{id}/kampfgericht/uebernehmen', [KampfgerichtController::class, 'uebernehmenFormular'], 'kampfgericht');
    $r->post('/turnier/{id}/kampfgericht/uebernehmen', [KampfgerichtController::class, 'uebernehmen'], 'kampfgericht');
    $r->get('/turnier/{id}/kampfgericht/aushang', [KampfgerichtController::class, 'aushang'], 'kampfgericht');
    $r->post('/turnier/{id}/kampfgericht/hauptkampfrichter', [KampfgerichtController::class, 'hauptkampfrichterHinzufuegen'], 'turnier');
    $r->post('/turnier/{id}/kampfgericht/hauptkampfrichter/{benutzerid}/entfernen', [KampfgerichtController::class, 'hauptkampfrichterEntfernen'], 'turnier');
    $r->get('/turnier/{id}/kampfgericht/abrechnung', [KampfgerichtController::class, 'abrechnung'], 'turnier');
    $r->post('/turnier/{id}/kampfgericht/abrechnung', [KampfgerichtController::class, 'abrechnungSpeichern'], 'turnier');
    $r->post('/turnier/{id}/kampfgericht/person/{pid}/betrag', [KampfgerichtController::class, 'betrag'], 'turnier');
    $r->post('/turnier/{id}/kampfgericht/person/{pid}/auszahlung', [KampfgerichtController::class, 'auszahlung'], 'turnier');
    $r->post('/turnier/{id}/kampfgericht/quittungen', [KampfgerichtController::class, 'quittungenErstellen'], 'turnier');
    $r->get('/turnier/{id}/kampfgericht/quittungen', [KampfgerichtController::class, 'quittungen'], 'turnier');
};
