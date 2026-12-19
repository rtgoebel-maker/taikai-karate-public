<?php
/**
 * Live-Vorschau der Ausschreibung im Rahmen rechts neben dem Formular (verkleinert, ohne Werkzeugleiste).
 * @var array<string, mixed> $turnier
 * @var array<string, mixed> $a
 * @var callable(string): string $bild
 */
?><!doctype html>
<html lang="<?= e(sprache()) ?>">
<head>
    <meta charset="utf-8">
    <base target="_blank"><!-- Links (Anmeldung, Datenschutz) nicht im Vorschaurahmen öffnen -->
    <title><?= te('Ausschreibung') ?> · <?= e($turnier['name']) ?></title>
    <link rel="stylesheet" href="<?= e(asset('druck.css')) ?>">
</head>
<body class="aus-vorschau-rahmen">
<?= $this->teil('ausschreibung/blatt', ['a' => $a, 'bild' => $bild]) ?>
</body>
</html>
