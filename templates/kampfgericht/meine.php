<?php
/**
 * Einstieg des Hauptkampfrichters mit mehreren Turnieren.
 * @var list<array<string, mixed>> $turniere
 */
$this->layout('layout', ['titel' => t('Kampfgericht'), 'aktiv' => 'kampfgericht']);
?>
<h1><?= te('Kampfgericht') ?></h1>
<?php if (!$turniere): ?>
    <p class="leise"><?= te('Dieses Konto ist für kein Turnier als Hauptkampfrichter eingetragen.') ?></p>
<?php else: ?>
    <ul class="hinweisliste">
        <?php foreach ($turniere as $t): ?>
            <li><a href="<?= e(url("turnier/{$t['id']}/kampfgericht")) ?>"><strong><?= e($t['name']) ?></strong></a> · <?= e(datum_de($t['datum'])) ?><?= $t['ort'] ? ' · ' . e($t['ort']) : '' ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
