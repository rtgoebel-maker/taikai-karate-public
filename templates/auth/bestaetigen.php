<?php
/**
 * E-Mail-Adresse bestätigen (Link aus der Mail). Erst der Knopf bestätigt: Virenscanner öffnen Links von selbst.
 * @var string $email
 * @var list<string> $punkte was bestätigt wird
 * @var string $ziel
 */
$this->layout('layout_einfach', ['titel' => t('E-Mail-Adresse bestätigen')]);
?>
<h1><?= te('E-Mail-Adresse bestätigen') ?></h1>
<p><?= th('Gehört <strong>{email}</strong> Ihnen? Mit dem Knopf bestätigen Sie:', ['email' => $email]) ?></p>
<ul>
    <?php foreach ($punkte as $punkt): ?><li><?= e($punkt) ?></li><?php endforeach; ?>
</ul>
<form method="post" action="<?= e($ziel) ?>">
    <?= csrf_feld() ?>
    <button class="knopf primaer" type="submit"><?= te('Bestätigen') ?></button>
</form>
<p class="hilfe"><?= te('Sie haben das nicht veranlasst? Dann schließen Sie diese Seite einfach.') ?></p>
