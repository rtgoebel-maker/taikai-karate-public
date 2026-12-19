<?php

declare(strict_types=1);

use Wettkampf\Ausschreibung\Http\AusschreibungController;
use Wettkampf\Kern\Http\Router;

/*
 * Routen des Moduls Ausschreibung: bearbeiten und drucken (Turnierleitung), öffentliche Ansicht über den Anmeldelink
 * (nur wenn freigegeben).
 */
return static function (Router $r): void {
    $r->get('/turnier/{id}/ausschreibung', [AusschreibungController::class, 'bearbeiten'], 'turnier');
    $r->post('/turnier/{id}/ausschreibung', [AusschreibungController::class, 'speichern'], 'turnier');
    $r->get('/turnier/{id}/ausschreibung/vorschau', [AusschreibungController::class, 'vorschau'], 'turnier');
    $r->post('/turnier/{id}/ausschreibung/vorschau', [AusschreibungController::class, 'vorschau'], 'turnier');
    $r->get('/turnier/{id}/druck/ausschreibung', [AusschreibungController::class, 'druck'], 'turnier');
    $r->get('/melden/{schluessel}/ausschreibung', [AusschreibungController::class, 'oeffentlich'], 'oeffentlich');
    $r->get('/melden/{schluessel}/ausschreibung/bild/{art}', [AusschreibungController::class, 'bild'], 'oeffentlich');
};
