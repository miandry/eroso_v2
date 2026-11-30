<?php

namespace Drupal\mz_eroso_v2\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Contrôles d'anomalies : commandes, stock et catalogue.
 *
 * GET /api_solutions/api/v2/mz_eroso/finance/anomalies
 *
 * Chaque groupe : {id, label, severity (critical|warning|info), description,
 * count, amount, items[]}. Les items sont limités à ITEM_LIMIT par groupe,
 * count reste le total réel.
 */
class AnomalyController extends FinanceDashboardController {

  private const ITEM_LIMIT = 50;

  private const ORDER_SPACES = [
    'boutique' => [
      'bundle' => 'order_local',
      'status_field' => 'field_status_local',
      'cart_bundle' => 'cart',
      'cancelled' => ['annuler', 'annule'],
    ],
    'commande' => [
      'bundle' => 'order_commande',
      'status_field' => 'field_status_commande',
      'cart_bundle' => 'cart_commande',
      'cancelled' => ['annuler'],
    ],
  ];

  /**
   * Statuts « en attente » : nombre de jours sans mise à jour avant alerte.
   */
  private const STALE_STATUSES = [
    'boutique' => [
      'livre_np' => 7,
      'no_payer' => 7,
      'sortie' => 3,
      'en_cours' => 3,
      'envoi_livreur' => 3,
      'en_livraison' => 3,
    ],
    'commande' => [
      'draft' => 7,
      'avance_payer' => 14,
      'process_achat' => 14,
      'transport_vers_mada' => 45,
      'recue_a_mada' => 14,
      'en_livraison' => 7,
    ],
  ];

  private const UNPAID_STATUSES = ['livre_np', 'no_payer'];

  public function anomalies(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessAdmin($request)) {
      return $denied;
    }

    try {
      $groups = array_merge($this->orderChecks(), $this->catalogueChecks());
    }
    catch (\Throwable $e) {
      $this->getLogger('mz_eroso_v2')->error('anomalies: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => 'Erreur lors du contrôle des anomalies.'], 500);
    }

    $summary = ['critical' => 0, 'warning' => 0, 'info' => 0];
    foreach ($groups as &$group) {
      $summary[$group['severity']] += $group['count'];
      $group['amount'] = round($group['amount'], 2);
      $group['items'] = array_slice($group['items'], 0, self::ITEM_LIMIT);
    }
    unset($group);

    $order = ['critical' => 0, 'warning' => 1, 'info' => 2];
    usort($groups, static fn($a, $b) => $order[$a['severity']] <=> $order[$b['severity']] ?: $b['count'] <=> $a['count']);

    return new JsonResponse([
      'status' => TRUE,
      'generated_at' => date('c'),
      'summary' => $summary,
      'groups' => $groups,
    ]);
  }

  /**
   * Contrôles sur les commandes non annulées (toutes dates).
   */
  private function orderChecks(): array {
    $groups = [
      'loss_lines' => $this->group('loss_lines', 'Vente à perte', 'critical', "Lignes vendues en dessous du prix d'achat du produit."),
      'unpaid_delivered' => $this->group('unpaid_delivered', 'Livrées non payées', 'critical', 'Commandes livrées mais non payées depuis plus de 7 jours.'),
      'stale_orders' => $this->group('stale_orders', 'Commandes bloquées', 'warning', 'Commandes restées trop longtemps dans le même statut sans mise à jour.'),
      'total_mismatch' => $this->group('total_mismatch', 'Total incohérent', 'warning', 'Le total de la commande ne correspond pas à la somme de ses lignes.'),
      'empty_orders' => $this->group('empty_orders', 'Commandes vides ou à 0 Ar', 'warning', 'Commandes sans ligne ou avec un total nul.'),
      'missing_status' => $this->group('missing_status', 'Commandes sans statut', 'info', "Commandes dont le statut n'est pas renseigné."),
      'deleted_products' => $this->group('deleted_products', 'Lignes avec produit supprimé', 'info', "Lignes dont le produit n'existe plus (catégorie et coût inconnus)."),
    ];

    $now = \Drupal::time()->getRequestTime();
    foreach (self::ORDER_SPACES as $space => $def) {
      foreach ($this->loadOrdersWithLines($def) as $order) {
        $status = $order['status'];
        $base = [
          'type' => 'order',
          'space' => $space,
          'nid' => $order['nid'],
          'title' => $order['title'],
          'status' => $status,
          'created' => $order['created'],
          'changed' => $order['changed'],
          'amount' => $order['total'],
        ];
        $days_idle = (int) floor(($now - $order['changed']) / 86400);

        $loss = 0.0;
        $loss_lines = [];
        $lines_total = 0.0;
        $deleted = 0;
        foreach ($order['lines'] as $line) {
          $lines_total += $line['revenue'];
          if (!$line['product_exists']) {
            $deleted++;
            continue;
          }
          if ($line['unit_cost'] > 0 && $line['unit_sale'] > 0 && $line['unit_sale'] < $line['unit_cost']) {
            $loss += ($line['unit_cost'] - $line['unit_sale']) * $line['qty'];
            $loss_lines[] = sprintf('%s : vendu %s Ar, acheté %s Ar', $line['product_title'], $this->money($line['unit_sale']), $this->money($line['unit_cost']));
          }
        }

        if ($loss > 0) {
          $this->addItem($groups['loss_lines'], $base + [
            'amount' => round($loss, 2),
            'detail' => 'Perte ' . $this->money($loss) . ' Ar — ' . implode(' ; ', array_slice($loss_lines, 0, 3)),
          ], $loss);
        }

        if (in_array($status, self::UNPAID_STATUSES, TRUE) && $days_idle > 7) {
          $this->addItem($groups['unpaid_delivered'], $base + [
            'detail' => sprintf('Livrée il y a %d jours, %s Ar à encaisser', $days_idle, $this->money($order['total'])),
          ], $order['total']);
        }
        elseif (isset(self::STALE_STATUSES[$space][$status]) && $days_idle > self::STALE_STATUSES[$space][$status]) {
          $this->addItem($groups['stale_orders'], $base + [
            'detail' => sprintf('Aucune mise à jour depuis %d jours (seuil %d j)', $days_idle, self::STALE_STATUSES[$space][$status]),
          ], $order['total']);
        }

        if (empty($order['lines']) || $order['total'] <= 0) {
          $this->addItem($groups['empty_orders'], $base + [
            'detail' => empty($order['lines']) ? 'Aucune ligne' : 'Total à 0 Ar pour ' . count($order['lines']) . ' ligne(s)',
          ]);
        }
        elseif ($deleted === 0 && abs($order['total'] - $lines_total) > 1) {
          $diff = $order['total'] - $lines_total;
          $this->addItem($groups['total_mismatch'], $base + [
            'detail' => sprintf('Total %s Ar, lignes %s Ar (écart %s%s Ar)', $this->money($order['total']), $this->money($lines_total), $diff > 0 ? '+' : '', $this->money($diff)),
          ], abs($diff));
        }

        if ($status === '') {
          $this->addItem($groups['missing_status'], $base + ['detail' => 'Statut vide']);
        }

        if ($deleted > 0) {
          $this->addItem($groups['deleted_products'], $base + [
            'detail' => $deleted . ' ligne(s) sur ' . count($order['lines']),
          ]);
        }
      }
    }

    foreach ($groups as &$group) {
      usort($group['items'], static fn($a, $b) => $b['amount'] <=> $a['amount'] ?: $b['created'] <=> $a['created']);
    }
    unset($group);

    return array_values($groups);
  }

  /**
   * Contrôles stock (product) et prix catalogue (product + product_commande).
   */
  private function catalogueChecks(): array {
    $groups = [
      'negative_stock' => $this->group('negative_stock', 'Stock négatif', 'critical', 'Produits boutique avec une quantité disponible inférieure à 0.'),
      'sale_below_cost' => $this->group('sale_below_cost', "Prix de vente ≤ prix d'achat", 'critical', "Produits dont le prix de vente ne couvre pas le prix d'achat."),
      'low_stock' => $this->group('low_stock', 'Rupture de stock', 'warning', 'Produits boutique publiés dont le stock est épuisé.'),
      'missing_sale_price' => $this->group('missing_sale_price', 'Sans prix de vente', 'warning', 'Produits publiés sans prix de vente.'),
      'missing_cost' => $this->group('missing_cost', "Sans prix d'achat", 'info', "Produits publiés sans prix d'achat (field_price) : la marge est faussée."),
      'missing_category' => $this->group('missing_category', 'Sans catégorie', 'info', 'Produits publiés sans catégorie.'),
    ];

    $db = \Drupal::database();
    $query = $db->select('node_field_data', 'n');
    $query->leftJoin('node__field_price', 'pa', 'pa.entity_id = n.nid AND pa.deleted = 0');
    $query->leftJoin('node__field_prix_vente', 'pv', 'pv.entity_id = n.nid AND pv.deleted = 0');
    $query->leftJoin('node__field_quantite_disponible', 'qd', 'qd.entity_id = n.nid AND qd.deleted = 0');
    $query->leftJoin('node__field_category', 'cat', 'cat.entity_id = n.nid AND cat.deleted = 0');
    $query->leftJoin('node__field_sku', 'sku', 'sku.entity_id = n.nid AND sku.deleted = 0');
    $query->fields('n', ['nid', 'type', 'title', 'status', 'created', 'changed']);
    $query->addField('pa', 'field_price_value', 'cost');
    $query->addField('pv', 'field_prix_vente_value', 'sale');
    $query->addField('qd', 'field_quantite_disponible_value', 'stock');
    $query->addField('cat', 'field_category_target_id', 'tid');
    $query->addField('sku', 'field_sku_value', 'sku');
    $query->condition('n.type', ['product', 'product_commande'], 'IN');
    $query->condition('n.default_langcode', 1);

    foreach ($query->execute() as $row) {
      $space = $row->type === 'product' ? 'boutique' : 'commande';
      $cost = (float) ($row->cost ?? 0);
      $sale = (float) ($row->sale ?? 0);
      $published = (int) $row->status === 1;
      $base = [
        'type' => 'product',
        'space' => $space,
        'nid' => (int) $row->nid,
        'title' => (string) $row->title,
        'sku' => $row->sku !== NULL ? (string) $row->sku : NULL,
        'created' => (int) $row->created,
        'changed' => (int) $row->changed,
        'amount' => $sale,
      ];

      if ($space === 'boutique' && $row->stock !== NULL) {
        $stock = (float) $row->stock;
        if ($stock < 0) {
          $this->addItem($groups['negative_stock'], $base + [
            'amount' => $stock,
            'detail' => 'Stock : ' . $this->qty($stock),
          ]);
        }
        elseif ($published && $stock == 0) {
          $this->addItem($groups['low_stock'], $base + [
            'amount' => $stock,
            'detail' => 'Stock : 0',
          ]);
        }
      }

      if ($cost > 0 && $sale > 0 && $sale <= $cost) {
        $this->addItem($groups['sale_below_cost'], $base + [
          'amount' => $cost - $sale,
          'detail' => sprintf('Vente %s Ar, achat %s Ar', $this->money($sale), $this->money($cost)),
        ], $cost - $sale);
      }

      if (!$published) {
        continue;
      }
      if ($sale <= 0) {
        $this->addItem($groups['missing_sale_price'], $base + ['detail' => 'Prix de vente vide']);
      }
      if ($cost <= 0) {
        $this->addItem($groups['missing_cost'], $base + [
          'detail' => $sale > 0 ? 'Vendu ' . $this->money($sale) . " Ar, prix d'achat vide" : "Prix d'achat vide",
        ]);
      }
      if (empty($row->tid)) {
        $this->addItem($groups['missing_category'], $base + ['detail' => 'Catégorie vide']);
      }
    }

    usort($groups['negative_stock']['items'], static fn($a, $b) => $a['amount'] <=> $b['amount']);
    usort($groups['low_stock']['items'], static fn($a, $b) => $a['amount'] <=> $b['amount']);
    usort($groups['sale_below_cost']['items'], static fn($a, $b) => $b['amount'] <=> $a['amount']);
    foreach (['missing_sale_price', 'missing_cost', 'missing_category'] as $id) {
      usort($groups[$id]['items'], static fn($a, $b) => $b['changed'] <=> $a['changed']);
    }

    return array_values($groups);
  }

  /**
   * Commandes non annulées avec leurs lignes (prix unitaires de vente et d'achat).
   */
  private function loadOrdersWithLines(array $def): array {
    $db = \Drupal::database();
    $status_col = $def['status_field'] . '_value';

    $query = $db->select('node_field_data', 'o');
    $query->leftJoin('node__field_total', 't', 't.entity_id = o.nid AND t.deleted = 0');
    $query->leftJoin('node__' . $def['status_field'], 's', 's.entity_id = o.nid AND s.deleted = 0');
    $query->fields('o', ['nid', 'title', 'created', 'changed']);
    $query->addField('t', 'field_total_value', 'total');
    $query->addField('s', $status_col, 'status');
    $query->condition('o.type', $def['bundle']);
    $query->condition('o.default_langcode', 1);
    $not_cancelled = $query->orConditionGroup()
      ->isNull('s.' . $status_col)
      ->condition('s.' . $status_col, $def['cancelled'], 'NOT IN');
    $query->condition($not_cancelled);

    $orders = [];
    foreach ($query->execute() as $row) {
      $orders[(int) $row->nid] = [
        'nid' => (int) $row->nid,
        'title' => (string) $row->title,
        'created' => (int) $row->created,
        'changed' => (int) $row->changed,
        'total' => (float) ($row->total ?? 0),
        'status' => (string) ($row->status ?? ''),
        'lines' => [],
      ];
    }
    if (empty($orders)) {
      return [];
    }

    $is_boutique = $def['cart_bundle'] === 'cart';
    foreach (array_chunk(array_keys($orders), 500) as $chunk) {
      $query = $db->select('node__field_carts', 'oc');
      $query->innerJoin('node_field_data', 'c', 'c.nid = oc.field_carts_target_id AND c.type = :cart_bundle', [':cart_bundle' => $def['cart_bundle']]);
      $query->leftJoin('node__field_quantite', 'q', 'q.entity_id = c.nid AND q.deleted = 0');
      $query->leftJoin('node__field_total', 'lt', 'lt.entity_id = c.nid AND lt.deleted = 0');
      $query->leftJoin('node__field_price', 'cp', 'cp.entity_id = c.nid AND cp.deleted = 0');
      $query->leftJoin('node__field_product_id', 'p', 'p.entity_id = c.nid AND p.deleted = 0');
      $query->leftJoin('node_field_data', 'pf', 'pf.nid = p.field_product_id_target_id AND pf.default_langcode = 1');
      $query->leftJoin('node__field_price', 'pp', 'pp.entity_id = p.field_product_id_target_id AND pp.deleted = 0');
      $query->addField('oc', 'entity_id', 'order_nid');
      $query->addField('q', 'field_quantite_value', 'qty');
      $query->addField('lt', 'field_total_value', 'line_total');
      $query->addField('cp', 'field_price_value', 'line_price');
      $query->addField('pf', 'nid', 'product_nid');
      $query->addField('pf', 'title', 'product_title');
      $query->addField('pp', 'field_price_value', 'product_price');
      $query->condition('oc.entity_id', $chunk, 'IN');
      $query->condition('oc.deleted', 0);

      foreach ($query->execute() as $row) {
        $qty = $row->qty !== NULL ? (float) $row->qty : 1.0;
        $line_total = (float) ($row->line_total ?? 0);
        $line_price = (float) ($row->line_price ?? 0);
        $product_price = (float) ($row->product_price ?? 0);

        if ($is_boutique) {
          $unit_sale = $qty > 0 ? $line_total / $qty : 0.0;
          $unit_cost = $line_price > 0 ? $line_price : $product_price;
          $revenue = $line_total;
        }
        else {
          $unit_sale = $line_price > 0 ? $line_price : ($qty > 0 ? $line_total / $qty : 0.0);
          $unit_cost = $product_price;
          $revenue = $line_total > 0 ? $line_total : $line_price * $qty;
        }

        $orders[(int) $row->order_nid]['lines'][] = [
          'qty' => $qty,
          'revenue' => $revenue,
          'unit_sale' => $unit_sale,
          'unit_cost' => $unit_cost,
          'product_exists' => $row->product_nid !== NULL,
          'product_title' => (string) ($row->product_title ?? ''),
        ];
      }
    }

    return array_values($orders);
  }

  private function group(string $id, string $label, string $severity, string $description): array {
    return [
      'id' => $id,
      'label' => $label,
      'severity' => $severity,
      'description' => $description,
      'count' => 0,
      'amount' => 0.0,
      'items' => [],
    ];
  }

  private function addItem(array &$group, array $item, float $amount = 0.0): void {
    $group['count']++;
    $group['amount'] += $amount;
    $group['items'][] = $item;
  }

  private function money(float $value): string {
    return number_format(round($value), 0, ',', ' ');
  }

  private function qty(float $value): string {
    return floor($value) == $value ? (string) (int) $value : rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
  }

}
