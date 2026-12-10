<?php

/**
 * Doublons de commandes : boutique (order_local) et sur commande (order_commande).
 *
 * LECTURE SEULE : n'écrit et ne supprime rien.
 * Même analyse que la page admin /admin/eroso/order-doubles (tableau HTML avec
 * boutons « Supprimer ») ; /devel/php échappe le HTML, d'où la sortie texte ici.
 * Nécessite le module mz_eroso_v2 à jour (classe DuplicateOrderFinder).
 *
 * À coller dans /devel/php (sans la ligne « <?php ») ou :
 *   drush php:script modules/custom/mz_eroso_v2/scripts/devel-check-order-doubles.php
 *
 * Détecte :
 *  [ENTRE ESPACES] même vente en boutique ET en sur commande ;
 *  [DOUBLE]        mêmes articles + même total (+ même client), même espace ;
 *  [PROBABLE]      même client + même total, articles différents ;
 *  [PANIER]        ligne de panier rattachée à plusieurs commandes.
 */

// --- Réglages -------------------------------------------------------------
$window_hours = 48;          // Écart maximum entre deux commandes « doubles ».
$include_cancelled = FALSE;  // TRUE : inclure annulées et demandes web.
// --------------------------------------------------------------------------

$finder = new \Drupal\mz_eroso_v2\DuplicateOrderFinder();
$data = $finder->find($window_hours, $include_cancelled);
$pairs = $finder->crossPairs($window_hours);

$describe = static function (array $o) {
  $who = $o['client'] !== '' ? $o['client'] : ($o['author'] ?: '—');
  return '#' . $o['nid'] . ' (' . date('d/m/Y H:i', $o['created']) . ', ' . $o['status'] . ', '
    . number_format($o['total'], 0, ',', ' ') . ' Ar'
    . ($o['avance'] > 0 ? ', avance ' . number_format($o['avance'], 0, ',', ' ') . ' Ar' : '')
    . ', ' . $who . ')';
};
$link = static fn (array $o) => ' → /admin/eroso/order-delete/' . $o['space'] . '/' . $o['nid'];

echo "\n===== ENTRE ESPACES (boutique ↔ sur commande) =====\n";
foreach ($pairs as $k => $pair) {
  echo '[ENTRE ESPACES] paire #' . ($k + 1) . ' — ' . $pair['reason'] . "\n";
  foreach (['boutique' => 'boutique    ', 'commande' => 'sur commande'] as $space => $label) {
    $o = $pair[$space];
    echo "   $label " . $describe($o) . ' : ' . (implode(' ; ', array_values($o['labels'])) ?: '—') . $link($o) . "\n";
  }
}

foreach ($data as $space => $info) {
  echo "\n===== " . strtoupper($space) . " =====\n";
  foreach ($info['shared'] as $cart_nid => $order_nids) {
    echo "[PANIER] ligne #$cart_nid rattachée aux commandes #" . implode(', #', $order_nids) . "\n";
  }
  foreach ($info['groups'] as $group) {
    if ($group['type'] === 'double') {
      echo "[DOUBLE] $space — articles : " . implode(' ; ', $group['articles']) . "\n";
    }
    else {
      echo "[PROBABLE] $space — même client et même total :\n";
    }
    foreach ($group['orders'] as $i => $o) {
      echo '   ' . ($i === 0 ? 'à garder              ' : 'suggestion : supprimer') . ' ' . $describe($o) . $link($o) . "\n";
    }
  }
}

echo "\n===== RÉSUMÉ (fenêtre {$window_hours} h" . ($include_cancelled ? ', annulées incluses' : ', annulées exclues') . ") =====\n";
echo 'entre espaces : ' . count($pairs) . " paire(s) boutique ↔ sur commande\n";
foreach ($data as $space => $info) {
  $doubles = array_filter($info['groups'], static fn ($g) => $g['type'] === 'double');
  echo "$space : {$info['orders']} commande(s) analysée(s), " . count($doubles) . ' groupe(s) DOUBLE, '
    . (count($info['groups']) - count($doubles)) . ' PROBABLE, ' . count($info['shared']) . " ligne(s) panier partagée(s)\n";
}
echo "Aucune modification effectuée.\n";
echo "Tableau avec boutons « Supprimer » : /admin/eroso/order-doubles?hours={$window_hours}\n";
