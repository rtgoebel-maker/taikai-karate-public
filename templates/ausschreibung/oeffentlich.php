<?php
/**
 * Öffentliche Ausschreibung über den Anmeldelink (nur wenn freigegeben; die Turnierleitung sieht sie vorab als Vorschau).
 * @var array<string, mixed> $turnier
 * @var array<string, mixed> $a
 * @var callable(string): string $bild
 * @var string $anmelden
 * @var bool $vorschau
 */
?><!doctype html>
<html lang="<?= e(sprache()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= te('Ausschreibung') ?> · <?= e($turnier['name']) ?></title>
    <link rel="stylesheet" href="<?= e(asset('druck.css')) ?>">
    <script src="<?= e(asset('verhalten.js')) ?>" defer></script>
</head>
<body>
<div class="werkzeug">
    <strong><?= te('Ausschreibung') ?></strong>
    <button type="button" data-drucken><?= te('Drucken / als PDF speichern') ?></button>
    <a href="<?= e($anmelden) ?>"><?= te('Zur Anmeldung') ?></a>
    <?php if ($vorschau): ?><span class="aus-vorschau"><?= te('Vorschau – noch nicht veröffentlicht') ?></span><?php endif; ?>
</div>
<?= $this->teil('ausschreibung/blatt', ['a' => $a, 'bild' => $bild]) ?>
</body>
</html>
