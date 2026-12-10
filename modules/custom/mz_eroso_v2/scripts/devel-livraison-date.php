<?php

/**
 * Livraison : champ « Date de livraison » (field_date_livraison, date seule).
 *
 * Idempotent : ne fait rien si le champ existe déjà. Même traitement que
 * mz_eroso_v2_update_10027. À coller dans /devel/php (sans la ligne « <?php »)
 * ou : drush php:script modules/custom/mz_eroso_v2/scripts/devel-livraison-date.php
 * Les livraisons existantes restent sans date (l'appli affiche alors leur date de création).
 */

$name = 'field_date_livraison';
if (!\Drupal::entityTypeManager()->getStorage('node_type')->load('livraison')) {
  echo "Type livraison absent : rien à faire.\n";
  return;
}
$storage = \Drupal\field\Entity\FieldStorageConfig::loadByName('node', $name);
if (!$storage) {
  $storage = \Drupal\field\Entity\FieldStorageConfig::create([
    'field_name' => $name,
    'entity_type' => 'node',
    'type' => 'datetime',
    'settings' => ['datetime_type' => 'date'],
    'cardinality' => 1,
  ]);
  $storage->save();
  echo "+ stockage $name créé\n";
}
else {
  echo "= stockage $name déjà présent\n";
}
if (!\Drupal\field\Entity\FieldConfig::loadByName('node', 'livraison', $name)) {
  \Drupal\field\Entity\FieldConfig::create([
    'field_storage' => $storage,
    'bundle' => 'livraison',
    'label' => 'Date de livraison',
    'required' => FALSE,
  ])->save();
  $repo = \Drupal::service('entity_display.repository');
  $repo->getFormDisplay('node', 'livraison', 'default')
    ->setComponent($name, ['type' => 'datetime_default', 'weight' => 1])->save();
  $repo->getViewDisplay('node', 'livraison', 'default')
    ->setComponent($name, ['type' => 'datetime_default', 'label' => 'inline', 'weight' => 1, 'settings' => ['format_type' => 'html_date']])->save();
  echo "+ champ $name ajouté au type livraison\n";
}
else {
  echo "= champ $name déjà sur le type livraison\n";
}
drupal_flush_all_caches();
echo "Terminé.\n";
