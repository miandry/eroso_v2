<?php

/**
 * Caisse : champ « Statut » (En cours / Reçue / Annulée) sur le type caisse.
 *
 * Même effet que mz_eroso_v2_update_10026 (préférer /update.php quand c'est
 * possible). À coller dans /devel/php ou : drush php:script devel-caisse-statut.php
 * Idempotent : peut être relancé sans risque.
 */

$name = 'field_caisse_status';
$allowed = [
  'en_confirmation' => 'En cours',
  'payement_recue' => 'Reçue',
  'cancel' => 'Annulée',
];

if (!\Drupal::entityTypeManager()->getStorage('node_type')->load('caisse')) {
  echo "! Type caisse absent : lancer d'abord la mise à jour 10025.\n";
  return;
}

$storage = \Drupal\field\Entity\FieldStorageConfig::loadByName('node', $name);
if (!$storage) {
  $storage = \Drupal\field\Entity\FieldStorageConfig::create([
    'field_name' => $name,
    'entity_type' => 'node',
    'type' => 'list_string',
    'settings' => ['allowed_values' => $allowed],
    'cardinality' => 1,
  ]);
  $storage->save();
  echo "+ stockage $name créé\n";
}
else {
  // Libellés à jour (les clés ne changent pas).
  $current = $storage->getSetting('allowed_values');
  if ($current != $allowed) {
    $storage->setSetting('allowed_values', $allowed);
    $storage->save();
    echo "+ libellés $name mis à jour\n";
  }
  else {
    echo "= stockage $name déjà présent\n";
  }
}

if (!\Drupal\field\Entity\FieldConfig::loadByName('node', 'caisse', $name)) {
  \Drupal\field\Entity\FieldConfig::create([
    'field_storage' => $storage,
    'bundle' => 'caisse',
    'label' => 'Statut',
    'required' => FALSE,
    'default_value' => [['value' => 'en_confirmation']],
  ])->save();
  $repo = \Drupal::service('entity_display.repository');
  $repo->getFormDisplay('node', 'caisse', 'default')
    ->setComponent($name, ['type' => 'options_select', 'weight' => 0])->save();
  $repo->getViewDisplay('node', 'caisse', 'default')
    ->setComponent($name, ['type' => 'list_default', 'label' => 'above', 'weight' => 0])->save();
  echo "+ champ $name ajouté au type caisse\n";
}
else {
  echo "= champ $name déjà sur caisse\n";
}

// Lignes existantes sans statut → En cours.
$node_storage = \Drupal::entityTypeManager()->getStorage('node');
$ids = \Drupal::entityQuery('node')->accessCheck(FALSE)
  ->condition('type', 'caisse')
  ->notExists($name)
  ->execute();
$n = 0;
foreach (array_chunk(array_values($ids), 100) as $chunk) {
  foreach ($node_storage->loadMultiple($chunk) as $entry) {
    $entry->set($name, 'en_confirmation');
    $entry->setNewRevision(FALSE);
    $entry->save();
    $n++;
  }
}
echo ($n ? '+' : '=') . " $n ligne(s) caisse mises « En cours »\n";

drupal_flush_all_caches();
echo "= caches vidés\n";
