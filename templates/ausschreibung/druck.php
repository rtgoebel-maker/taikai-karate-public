<?php
/**
 * Ausschreibung zum Drucken bzw. als PDF speichern (Druckcenter).
 * @var array<string, mixed> $turnier
 * @var array<string, mixed> $a
 * @var callable(string): string $bild
 * @var string $zusatz
 */
$this->layout('druck/layout', ['titel' => t('Ausschreibung'), 'turnier' => $turnier, 'zusatz' => $zusatz]);
?>
<?= $this->teil('ausschreibung/blatt', ['a' => $a, 'bild' => $bild]) ?>
