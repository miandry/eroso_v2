<?php

namespace Drupal\mz_eroso_v2\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Récapitulatif financier boutique (order_local) + sur commande (order_commande).
 *
 * GET /api_solutions/api/v2/mz_eroso/finance/summary
 *   ?period=week|month|year
 *   &date_from=Y-m-d&date_to=Y-m-d (optionnels, défaut selon la période)
 *   &client=texte (optionnel, ≥ 2 car.) : boutique → notes (field_info) ;
 *     sur commande → nom du client (field_client) ou notes.
 *
 * Chiffre d'affaires = total des commandes non annulées.
 * Encaissé = commandes payées (boutique : Livré P ; sur commande : Payé reçu).
 * Reste à encaisser = commandes en attente de paiement
 *   (boutique : Sortie ; sur commande : En livraison).
 * Coût = prix d'achat (field_price) × quantité des lignes.
 */
class FinanceDashboardController extends ControllerBase {

  private const SPACES = [
    'boutique' => [
      'bundle' => 'order_local',
      'status_field' => 'field_status_local',
      'cart_bundle' => 'cart',
      'paid' => ['livre_p', 'payer', 'finalisee'],
      'pending' => ['sortie'],
      'cancelled' => ['annuler', 'annule'],
      // Demandes web pas encore confirmées : hors chiffres.
      'excluded' => ['demande_web'],
      'status_aliases' => [
        'payer' => 'livre_p',
        'finalisee' => 'livre_p',
        'en_livraison' => 'envoi_livreur',
        'no_payer' => 'livre_np',
        'en_cours' => 'sortie',
        'annule' => 'annuler',
      ],
    ],
    'commande' => [
      'bundle' => 'order_commande',
      'status_field' => 'field_status_commande',
      'cart_bundle' => 'cart_commande',
      'paid' => ['payer_recue'],
      'pending' => ['en_livraison'],
      'cancelled' => ['annuler'],
      'excluded' => ['demande_web'],
      'status_aliases' => [],
    ],
  ];

  private const DEFAULT_BUCKETS = ['week' => 12, 'month' => 12, 'year' => 5];

  public function summary(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessAdmin($request)) {
      return $denied;
    }

    $period = (string) $request->query->get('period', 'month');
    if (!isset(self::DEFAULT_BUCKETS[$period])) {
      $period = 'month';
    }

    $tz = new \DateTimeZone(date_default_timezone_get());
    [$from, $to] = $this->resolveRange($request, $period, $tz);

    $client = $this->clientParam($request);
    $buckets = $this->buildBuckets($period, $from, $to);
    $totals = [];
    $by_status = [];

    try {
      foreach (self::SPACES as $space => $def) {
        $totals[$space] = $this->emptyMetrics();
        $by_status[$space] = [];
        foreach ($this->loadOrders($def, $from->getTimestamp(), $to->getTimestamp(), $client) as $order) {
          $status = $def['status_aliases'][$order['status']] ?? $order['status'];
          $by_status[$space][$status] = $by_status[$space][$status] ?? ['count' => 0, 'amount' => 0.0];
          $by_status[$space][$status]['count']++;
          $by_status[$space][$status]['amount'] += $order['total'];

          $key = $this->bucketKey($period, (new \DateTimeImmutable('@' . $order['created']))->setTimezone($tz));
          if (!isset($buckets[$key])) {
            continue;
          }
          $this->addOrder($buckets[$key][$space], $order, $def);
          $this->addOrder($totals[$space], $order, $def);
        }
      }
    }
    catch (\Throwable $e) {
      $this->getLogger('mz_eroso_v2')->error('finance summary: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => 'Erreur lors du calcul du récapitulatif.'], 500);
    }

    $series = [];
    foreach ($buckets as $key => $bucket) {
      $bucket['total'] = $this->sumMetrics($bucket['boutique'], $bucket['commande']);
      foreach (['boutique', 'commande', 'total'] as $space) {
        $bucket[$space] = $this->finalizeMetrics($bucket[$space]);
      }
      $series[] = ['key' => $key] + $bucket;
    }

    $totals['total'] = $this->sumMetrics($totals['boutique'], $totals['commande']);
    foreach ($totals as $space => $metrics) {
      $totals[$space] = $this->finalizeMetrics($metrics);
    }

    return new JsonResponse([
      'status' => TRUE,
      'period' => $period,
      'date_from' => $from->format('Y-m-d'),
      'date_to' => $to->format('Y-m-d'),
      'client' => $client,
      'totals' => $totals,
      'series' => $series,
      'by_status' => $by_status,
    ]);
  }

  /**
   * Liste combinée des commandes boutique + sur commande, plus récentes d'abord.
   *
   * GET /api_solutions/api/v2/mz_eroso/finance/orders
   *   ?space=total|boutique|commande
   *   &client=texte (≥ 2 car.) : boutique → notes (field_info) ;
   *     sur commande → nom du client (field_client) ou notes.
   *   &products=12,34 (optionnel) : commandes contenant au moins une ligne
   *     de panier (field_carts → field_product_id) vers l'un de ces produits.
   *   &page=0&limit=30
   */
  public function orders(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessAdmin($request)) {
      return $denied;
    }

    $space = (string) $request->query->get('space', 'total');
    $spaces = isset(self::SPACES[$space]) ? [$space] : array_keys(self::SPACES);
    $client = $this->clientParam($request);
    $products = $this->productsParam($request);
    $limit = max(1, min(100, (int) $request->query->get('limit', 30)));
    $page = max(0, (int) $request->query->get('page', 0));
    $offset = $page * $limit;

    try {
      // Paniers par espace contenant les produits filtrés (NULL = pas de filtre).
      $cart_ids = [];
      foreach (self::SPACES as $space_id => $def) {
        $cart_ids[$space_id] = $products ? $this->cartIdsForProducts($def['cart_bundle'], $products) : NULL;
      }

      $counts = [];
      foreach (self::SPACES as $space_id => $def) {
        $counts[$space_id] = $this->countListOrders($def, $client, $cart_ids[$space_id]);
      }

      $merged = [];
      foreach ($spaces as $space_id) {
        foreach ($this->loadListOrders(self::SPACES[$space_id], $client, $offset + $limit, $cart_ids[$space_id]) as $row) {
          $row['space'] = $space_id;
          $merged[] = $row;
        }
      }
      usort($merged, static fn ($a, $b) => [$b['created'], $b['nid']] <=> [$a['created'], $a['nid']]);
      $rows = array_slice($merged, $offset, $limit);
    }
    catch (\Throwable $e) {
      $this->getLogger('mz_eroso_v2')->error('finance orders: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => 'Erreur lors du chargement des commandes.'], 500);
    }

    $total = 0;
    foreach ($spaces as $space_id) {
      $total += $counts[$space_id];
    }

    return new JsonResponse([
      'status' => TRUE,
      'client' => $client,
      'products' => $products ? $this->productSummaries($products) : [],
      'space' => count($spaces) === 1 ? $spaces[0] : 'total',
      'page' => $page,
      'limit' => $limit,
      'total' => $total,
      'counts' => $counts + ['total' => array_sum($counts)],
      'rows' => $rows,
    ]);
  }

  /**
   * Requête de base de la liste.
   *
   * @param array|null $cart_ids
   *   NULL : pas de filtre produit ; sinon ids des paniers autorisés
   *   (jamais vide : l'appelant court-circuite le cas « aucun panier »).
   */
  private function listQuery(array $def, string $client, ?array $cart_ids = NULL) {
    $db = \Drupal::database();
    $query = $db->select('node_field_data', 'n');
    $query->condition('n.type', $def['bundle']);
    $query->condition('n.default_langcode', 1);
    $this->applyClientFilter($query, 'n', $def, $client);
    if ($cart_ids !== NULL) {
      $by_cart = $db->select('node__field_carts', 'oc');
      $by_cart->addField('oc', 'entity_id');
      $by_cart->condition('oc.bundle', $def['bundle']);
      $by_cart->condition('oc.deleted', 0);
      $by_cart->condition('oc.field_carts_target_id', $cart_ids, 'IN');
      $query->condition('n.nid', $by_cart, 'IN');
    }
    return $query;
  }

  private function countListOrders(array $def, string $client, ?array $cart_ids = NULL): int {
    if ($cart_ids === []) {
      return 0;
    }
    $query = $this->listQuery($def, $client, $cart_ids);
    $query->addExpression('COUNT(n.nid)', 'cnt');
    return (int) $query->execute()->fetchField();
  }

  /**
   * Commandes (plus récentes d'abord) avec total, statut, notes et client.
   */
  private function loadListOrders(array $def, string $client, int $max, ?array $cart_ids = NULL): array {
    if ($cart_ids === []) {
      return [];
    }
    $db = \Drupal::database();
    $schema = $db->schema();
    $query = $this->listQuery($def, $client, $cart_ids);
    $query->leftJoin('node__field_total', 't', 't.entity_id = n.nid AND t.deleted = 0');
    $query->leftJoin('node__' . $def['status_field'], 's', 's.entity_id = n.nid AND s.deleted = 0');
    $query->addField('n', 'nid');
    $query->addField('n', 'title');
    $query->addField('n', 'created');
    $query->addField('t', 'field_total_value', 'total');
    $query->addField('s', $def['status_field'] . '_value', 'status');
    if ($schema->tableExists('node__field_info')) {
      $query->leftJoin('node__field_info', 'fi', 'fi.entity_id = n.nid AND fi.deleted = 0');
      $query->addField('fi', 'field_info_value', 'notes');
    }
    if ($schema->tableExists('node__field_date_paiement')) {
      $query->leftJoin('node__field_date_paiement', 'dp', 'dp.entity_id = n.nid AND dp.deleted = 0');
      $query->addField('dp', 'field_date_paiement_value', 'date_paiement');
    }
    if ($def['bundle'] === 'order_commande' && $schema->tableExists('node__field_client')) {
      $query->leftJoin('node__field_client', 'fc', 'fc.entity_id = n.nid AND fc.deleted = 0');
      $query->leftJoin('node_field_data', 'cn', 'cn.nid = fc.field_client_target_id AND cn.default_langcode = 1');
      $query->addField('cn', 'title', 'client_name');
    }
    $query->orderBy('n.created', 'DESC');
    $query->orderBy('n.nid', 'DESC');
    $query->range(0, $max);

    $rows = [];
    $seen = [];
    foreach ($query->execute() as $row) {
      $nid = (int) $row->nid;
      if (isset($seen[$nid])) {
        continue;
      }
      $seen[$nid] = TRUE;
      $status = (string) ($row->status ?? '');
      $rows[] = [
        'nid' => $nid,
        'title' => (string) ($row->title ?? ''),
        'created' => (int) $row->created,
        'total' => (float) ($row->total ?? 0),
        'status' => $def['status_aliases'][$status] ?? $status,
        'notes' => isset($row->notes) ? (string) $row->notes : '',
        'client_name' => isset($row->client_name) ? (string) $row->client_name : '',
        'date_paiement' => isset($row->date_paiement) ? substr((string) $row->date_paiement, 0, 10) : '',
      ];
    }
    return $rows;
  }

  /**
   * Mise à jour groupée des notes et de la date de paiement.
   *
   * POST /api_solutions/api/v2/mz_eroso/finance/orders/bulk_update
   * {
   *   "items": [{"space": "boutique"|"commande", "nid": 123}, …],
   *   "notes": "texte" (optionnel), "notes_mode": "append"|"replace",
   *   "date_paiement": "Y-m-d" (optionnel), "clear_date_paiement": false
   * }
   * Le statut est changé côté front via les API existantes (annulation
   * boutique = remise en stock).
   */
  public function bulkUpdate(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessAdmin($request)) {
      return $denied;
    }
    $user = $this->authenticate($request);

    $body = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($body) || empty($body['items']) || !is_array($body['items'])) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Aucune commande sélectionnée.'], 400);
    }

    $notes = isset($body['notes']) ? trim((string) $body['notes']) : '';
    $notes_mode = ($body['notes_mode'] ?? 'append') === 'replace' ? 'replace' : 'append';
    $date = trim((string) ($body['date_paiement'] ?? ''));
    $clear_date = !empty($body['clear_date_paiement']);
    if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Date de paiement invalide.'], 400);
    }
    $touch_notes = $notes !== '';
    $touch_date = $date !== '' || $clear_date;
    if (!$touch_notes && !$touch_date) {
      return new JsonResponse(['status' => TRUE, 'updated' => [], 'errors' => []]);
    }

    $storage = $this->entityTypeManager()->getStorage('node');
    $updated = [];
    $errors = [];
    foreach (array_slice($body['items'], 0, 200) as $item) {
      $space = (string) ($item['space'] ?? '');
      $nid = (int) ($item['nid'] ?? 0);
      $def = self::SPACES[$space] ?? NULL;
      $node = $def && $nid ? $storage->load($nid) : NULL;
      if (!$node || $node->bundle() !== $def['bundle']) {
        $errors[] = ['nid' => $nid, 'space' => $space, 'message' => 'Commande introuvable'];
        continue;
      }

      $changes = [];
      if ($touch_notes && $node->hasField('field_info')) {
        $current = (string) ($node->get('field_info')->value ?? '');
        $new = $notes_mode === 'replace' || $current === '' ? $notes : $current . "\n" . $notes;
        if ($new !== $current) {
          $node->set('field_info', $new);
          $changes[] = 'notes';
        }
      }
      if ($touch_date) {
        if ($node->hasField('field_date_paiement')) {
          $node->set('field_date_paiement', $date !== '' ? $date : NULL);
          $changes[] = 'date de paiement';
        }
        else {
          $errors[] = ['nid' => $nid, 'space' => $space, 'message' => 'Champ date de paiement absent (lancer drush updb).'];
        }
      }

      if (!$changes) {
        continue;
      }
      try {
        if ($node->getEntityType()->isRevisionable()) {
          $node->setNewRevision(TRUE);
          $node->setRevisionLogMessage('Dashboard commandes : mise à jour groupée (' . implode(', ', $changes) . ')');
          if ($user) {
            $node->setRevisionUserId((int) $user->id());
          }
        }
        $node->save();
        $updated[] = ['nid' => $nid, 'space' => $space];
      }
      catch (\Throwable $e) {
        $this->getLogger('mz_eroso_v2')->error('bulk update @nid: @msg', ['@nid' => $nid, '@msg' => $e->getMessage()]);
        $errors[] = ['nid' => $nid, 'space' => $space, 'message' => "Erreur à l'enregistrement"];
      }
    }

    return new JsonResponse([
      'status' => empty($errors),
      'updated' => $updated,
      'errors' => $errors,
    ]);
  }

  /**
   * Ventes par catégorie (lignes des commandes non annulées).
   *
   * GET /api_solutions/api/v2/mz_eroso/finance/categories
   *   ?space=total|boutique|commande&period=week|month|year&date_from&date_to
   */
  public function categories(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessAdmin($request)) {
      return $denied;
    }

    $period = (string) $request->query->get('period', 'month');
    if (!isset(self::DEFAULT_BUCKETS[$period])) {
      $period = 'month';
    }
    $space = (string) $request->query->get('space', 'total');
    $spaces = isset(self::SPACES[$space]) ? [$space] : array_keys(self::SPACES);
    if (!isset(self::SPACES[$space])) {
      $space = 'total';
    }

    $tz = new \DateTimeZone(date_default_timezone_get());
    [$from, $to] = $this->resolveRange($request, $period, $tz);

    $client = $this->clientParam($request);
    $categories = [];
    $totals = ['quantity' => 0.0, 'revenue' => 0.0, 'cost' => 0.0, 'lines' => 0];
    try {
      foreach ($spaces as $space_id) {
        foreach ($this->loadSoldLines(self::SPACES[$space_id], $from->getTimestamp(), $to->getTimestamp(), $client) as $line) {
          $tid = $line['tid'];
          if (!isset($categories[$tid])) {
            $categories[$tid] = [
              'tid' => $tid,
              'quantity' => 0.0,
              'revenue' => 0.0,
              'cost' => 0.0,
              'lines' => 0,
              'lines_without_cost' => 0,
              'orders' => [],
              'by_space' => [],
              'products' => [],
            ];
          }
          $cat = &$categories[$tid];
          $cat['quantity'] += $line['quantity'];
          $cat['revenue'] += $line['revenue'];
          $cat['cost'] += $line['cost'];
          $cat['lines']++;
          $cat['lines_without_cost'] += $line['cost'] > 0 ? 0 : 1;
          $cat['orders'][$space_id . ':' . $line['order_nid']] = TRUE;
          $cat['by_space'][$space_id] = $cat['by_space'][$space_id] ?? ['quantity' => 0.0, 'revenue' => 0.0];
          $cat['by_space'][$space_id]['quantity'] += $line['quantity'];
          $cat['by_space'][$space_id]['revenue'] += $line['revenue'];

          $pkey = $space_id . ':' . $line['product_nid'];
          $cat['products'][$pkey] = $cat['products'][$pkey] ?? [
            'nid' => $line['product_nid'],
            'title' => $line['product_title'],
            'space' => $space_id,
            'quantity' => 0.0,
            'revenue' => 0.0,
          ];
          $cat['products'][$pkey]['quantity'] += $line['quantity'];
          $cat['products'][$pkey]['revenue'] += $line['revenue'];
          unset($cat);

          $totals['quantity'] += $line['quantity'];
          $totals['revenue'] += $line['revenue'];
          $totals['cost'] += $line['cost'];
          $totals['lines']++;
        }
      }
    }
    catch (\Throwable $e) {
      $this->getLogger('mz_eroso_v2')->error('finance categories: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => 'Erreur lors du calcul des ventes par catégorie.'], 500);
    }

    $names = $this->loadCategoryNames(array_filter(array_keys($categories)));
    $rows = [];
    foreach ($categories as $tid => $cat) {
      usort($cat['products'], static fn($a, $b) => $b['quantity'] <=> $a['quantity'] ?: $b['revenue'] <=> $a['revenue']);
      $margin = $cat['revenue'] - $cat['cost'];
      $rows[] = [
        'tid' => $tid ?: NULL,
        'name' => $tid ? ($names[$tid]['name'] ?? ('Catégorie #' . $tid)) : 'Sans catégorie',
        'parent' => $tid ? ($names[$tid]['parent'] ?? NULL) : NULL,
        'quantity' => $cat['quantity'],
        'orders' => count($cat['orders']),
        'lines' => $cat['lines'],
        'lines_without_cost' => $cat['lines_without_cost'],
        'revenue' => round($cat['revenue'], 2),
        'cost' => round($cat['cost'], 2),
        'margin' => round($margin, 2),
        'margin_rate' => $cat['revenue'] > 0 ? round(100 * $margin / $cat['revenue'], 1) : NULL,
        'share_revenue' => $totals['revenue'] > 0 ? round(100 * $cat['revenue'] / $totals['revenue'], 1) : 0,
        'share_quantity' => $totals['quantity'] > 0 ? round(100 * $cat['quantity'] / $totals['quantity'], 1) : 0,
        'by_space' => $cat['by_space'],
        'top_products' => array_slice(array_map(static function ($p) {
          $p['revenue'] = round($p['revenue'], 2);
          return $p;
        }, $cat['products']), 0, 5),
      ];
    }
    usort($rows, static fn($a, $b) => $b['quantity'] <=> $a['quantity'] ?: $b['revenue'] <=> $a['revenue']);

    $totals['margin'] = round($totals['revenue'] - $totals['cost'], 2);
    $totals['revenue'] = round($totals['revenue'], 2);
    $totals['cost'] = round($totals['cost'], 2);
    $totals['categories'] = count($rows);

    return new JsonResponse([
      'status' => TRUE,
      'space' => $space,
      'period' => $period,
      'date_from' => $from->format('Y-m-d'),
      'date_to' => $to->format('Y-m-d'),
      'client' => $client,
      'totals' => $totals,
      'categories' => $rows,
    ]);
  }

  /**
   * Lignes vendues (commandes non annulées) avec produit, catégorie, CA et coût.
   *
   * CA ligne = field_total de la ligne, sinon prix de vente × quantité
   * (boutique : field_prix_vente du produit ; sur commande : field_price de
   * la ligne cart_commande).
   */
  private function loadSoldLines(array $def, int $from, int $to, string $client = ''): array {
    $db = \Drupal::database();
    $is_boutique = $def['cart_bundle'] === 'cart';

    $query = $db->select('node_field_data', 'o');
    $query->leftJoin('node__' . $def['status_field'], 's', 's.entity_id = o.nid AND s.deleted = 0');
    $query->innerJoin('node__field_carts', 'oc', 'oc.entity_id = o.nid AND oc.deleted = 0');
    $query->innerJoin('node_field_data', 'c', 'c.nid = oc.field_carts_target_id AND c.type = :cart_bundle', [':cart_bundle' => $def['cart_bundle']]);
    $query->leftJoin('node__field_quantite', 'q', 'q.entity_id = c.nid AND q.deleted = 0');
    $query->leftJoin('node__field_total', 'lt', 'lt.entity_id = c.nid AND lt.deleted = 0');
    $query->leftJoin('node__field_price', 'cp', 'cp.entity_id = c.nid AND cp.deleted = 0');
    $query->leftJoin('node__field_product_id', 'p', 'p.entity_id = c.nid AND p.deleted = 0');
    $query->leftJoin('node_field_data', 'pf', 'pf.nid = p.field_product_id_target_id AND pf.default_langcode = 1');
    $query->leftJoin('node__field_price', 'pp', 'pp.entity_id = p.field_product_id_target_id AND pp.deleted = 0');
    $query->leftJoin('node__field_category', 'cat', 'cat.entity_id = p.field_product_id_target_id AND cat.deleted = 0');
    $query->addField('o', 'nid', 'order_nid');
    $query->addField('q', 'field_quantite_value', 'qty');
    $query->addField('lt', 'field_total_value', 'line_total');
    $query->addField('cp', 'field_price_value', 'line_price');
    $query->addField('p', 'field_product_id_target_id', 'product_nid');
    $query->addField('pf', 'title', 'product_title');
    $query->addField('pp', 'field_price_value', 'product_price');
    $query->addField('cat', 'field_category_target_id', 'tid');
    if ($is_boutique) {
      $query->leftJoin('node__field_prix_vente', 'pv', 'pv.entity_id = p.field_product_id_target_id AND pv.deleted = 0');
      $query->addField('pv', 'field_prix_vente_value', 'product_sale_price');
    }
    $query->condition('o.type', $def['bundle']);
    $query->condition('o.default_langcode', 1);
    $query->condition('o.created', [$from, $to], 'BETWEEN');
    $not_cancelled = $query->orConditionGroup()
      ->isNull('s.' . $def['status_field'] . '_value')
      ->condition('s.' . $def['status_field'] . '_value', array_merge($def['cancelled'], $def['excluded'] ?? []), 'NOT IN');
    $query->condition($not_cancelled);
    $this->applyClientFilter($query, 'o', $def, $client);

    $lines = [];
    foreach ($query->execute() as $row) {
      $qty = $row->qty !== NULL ? (float) $row->qty : 1.0;
      $line_total = (float) ($row->line_total ?? 0);
      $line_price = (float) ($row->line_price ?? 0);
      $product_price = (float) ($row->product_price ?? 0);

      if ($is_boutique) {
        $revenue = $line_total > 0 ? $line_total : (float) ($row->product_sale_price ?? 0) * $qty;
        $unit_cost = $line_price > 0 ? $line_price : $product_price;
      }
      else {
        $revenue = $line_total > 0 ? $line_total : $line_price * $qty;
        $unit_cost = $product_price;
      }

      $lines[] = [
        'order_nid' => (int) $row->order_nid,
        'product_nid' => $row->product_nid !== NULL ? (int) $row->product_nid : NULL,
        'product_title' => (string) ($row->product_title ?? 'Produit supprimé'),
        'tid' => (int) ($row->tid ?? 0),
        'quantity' => $qty,
        'revenue' => $revenue,
        'cost' => $unit_cost * $qty,
      ];
    }
    return $lines;
  }

  /**
   * @return array<int, array{name: string, parent: ?string}>
   */
  private function loadCategoryNames(array $tids): array {
    if (empty($tids)) {
      return [];
    }
    $db = \Drupal::database();
    $query = $db->select('taxonomy_term_field_data', 't');
    $query->leftJoin('taxonomy_term__parent', 'tp', 'tp.entity_id = t.tid');
    $query->leftJoin('taxonomy_term_field_data', 'pt', 'pt.tid = tp.parent_target_id AND pt.default_langcode = 1');
    $query->addField('t', 'tid');
    $query->addField('t', 'name');
    $query->addField('pt', 'name', 'parent');
    $query->condition('t.tid', $tids, 'IN');
    $query->condition('t.default_langcode', 1);

    $names = [];
    foreach ($query->execute() as $row) {
      $names[(int) $row->tid] = ['name' => (string) $row->name, 'parent' => $row->parent !== NULL ? (string) $row->parent : NULL];
    }
    return $names;
  }

  /**
   * Commandes de la période avec total, statut et coût d'achat des lignes.
   *
   * @return array<int, array{nid: int, created: int, total: float, status: string, cost: float, lines_without_cost: int}>
   */
  private function loadOrders(array $def, int $from, int $to, string $client = ''): array {
    $db = \Drupal::database();

    $query = $db->select('node_field_data', 'n');
    $query->leftJoin('node__field_total', 't', 't.entity_id = n.nid AND t.deleted = 0');
    $query->leftJoin('node__' . $def['status_field'], 's', 's.entity_id = n.nid AND s.deleted = 0');
    $query->addField('n', 'nid');
    $query->addField('n', 'created');
    $query->addField('t', 'field_total_value', 'total');
    $query->addField('s', $def['status_field'] . '_value', 'status');
    $query->condition('n.type', $def['bundle']);
    $query->condition('n.default_langcode', 1);
    $query->condition('n.created', [$from, $to], 'BETWEEN');
    $this->applyClientFilter($query, 'n', $def, $client);
    $rows = $query->execute()->fetchAllAssoc('nid', \PDO::FETCH_ASSOC);
    if (empty($rows)) {
      return [];
    }

    $costs = $this->loadOrderCosts($def['cart_bundle'], array_keys($rows));

    $orders = [];
    foreach ($rows as $nid => $row) {
      $orders[] = [
        'nid' => (int) $nid,
        'created' => (int) $row['created'],
        'total' => (float) ($row['total'] ?? 0),
        'status' => (string) ($row['status'] ?? ''),
        'cost' => $costs[$nid]['cost'] ?? 0.0,
        'lines_without_cost' => $costs[$nid]['missing'] ?? 0,
      ];
    }
    return $orders;
  }

  /**
   * Coût d'achat par commande = Σ prix d'achat × quantité.
   *
   * Boutique : field_price de la ligne cart (prix d'achat au moment de la
   * vente), sinon field_price du produit. Sur commande : field_price du
   * product_commande (la ligne cart_commande stocke le prix de vente).
   *
   * @return array<int, array{cost: float, missing: int}>
   */
  private function loadOrderCosts(string $cart_bundle, array $order_nids): array {
    $db = \Drupal::database();
    $costs = [];
    foreach (array_chunk($order_nids, 500) as $chunk) {
      $query = $db->select('node__field_carts', 'oc');
      $query->innerJoin('node_field_data', 'c', 'c.nid = oc.field_carts_target_id AND c.type = :cart_bundle', [':cart_bundle' => $cart_bundle]);
      $query->leftJoin('node__field_quantite', 'q', 'q.entity_id = c.nid AND q.deleted = 0');
      $query->leftJoin('node__field_product_id', 'p', 'p.entity_id = c.nid AND p.deleted = 0');
      $query->leftJoin('node__field_price', 'pp', 'pp.entity_id = p.field_product_id_target_id AND pp.deleted = 0');
      $query->addField('oc', 'entity_id', 'order_nid');
      $query->addField('q', 'field_quantite_value', 'qty');
      $query->addField('pp', 'field_price_value', 'product_price');
      if ($cart_bundle === 'cart') {
        $query->leftJoin('node__field_price', 'cp', 'cp.entity_id = c.nid AND cp.deleted = 0');
        $query->addField('cp', 'field_price_value', 'line_price');
      }
      $query->condition('oc.entity_id', $chunk, 'IN');
      $query->condition('oc.deleted', 0);

      foreach ($query->execute() as $row) {
        $qty = $row->qty !== NULL ? (float) $row->qty : 1.0;
        $line_price = isset($row->line_price) && $row->line_price !== NULL ? (float) $row->line_price : NULL;
        $unit_cost = $line_price !== NULL && $line_price > 0 ? $line_price : (float) ($row->product_price ?? 0);
        $order_nid = (int) $row->order_nid;
        $costs[$order_nid] = $costs[$order_nid] ?? ['cost' => 0.0, 'missing' => 0];
        $costs[$order_nid]['cost'] += $unit_cost * $qty;
        if ($unit_cost <= 0) {
          $costs[$order_nid]['missing']++;
        }
      }
    }
    return $costs;
  }

  /**
   * Ids produits (?products=1,2,3) : entiers positifs uniques, 50 max.
   */
  private function productsParam(Request $request): array {
    $raw = $request->query->get('products', '');
    $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
    $ids = [];
    foreach ($parts as $part) {
      $id = (int) trim((string) $part);
      if ($id > 0) {
        $ids[$id] = $id;
      }
    }
    return array_slice(array_values($ids), 0, 50);
  }

  /**
   * Ids des paniers du bundle donné dont field_product_id ∈ $product_ids.
   */
  private function cartIdsForProducts(string $cart_bundle, array $product_ids): array {
    $ids = $this->entityTypeManager()->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $cart_bundle)
      ->condition('field_product_id', $product_ids, 'IN')
      ->execute();
    return array_values(array_map('intval', $ids));
  }

  /**
   * Titre et catalogue des produits filtrés (pour l'affichage des puces).
   */
  private function productSummaries(array $product_ids): array {
    $nodes = $this->entityTypeManager()->getStorage('node')->loadMultiple($product_ids);
    $out = [];
    foreach ($product_ids as $id) {
      $node = $nodes[$id] ?? NULL;
      $out[] = [
        'nid' => $id,
        'title' => $node ? (string) $node->label() : '',
        'bundle' => $node ? $node->bundle() : '',
      ];
    }
    return $out;
  }

  /**
   * Texte de recherche client (≥ 2 caractères), sinon chaîne vide.
   */
  private function clientParam(Request $request): string {
    $client = trim((string) $request->query->get('client', ''));
    return mb_strlen($client) >= 2 ? mb_substr($client, 0, 100) : '';
  }

  /**
   * Restreint les commandes à un client.
   *
   * Boutique : le nom du client est dans les notes (field_info).
   * Sur commande : nom du nœud client (field_client) ou notes (field_info).
   */
  private function applyClientFilter($query, string $alias, array $def, string $client): void {
    if ($client === '') {
      return;
    }
    $db = \Drupal::database();
    $schema = $db->schema();
    $like = '%' . $db->escapeLike($client) . '%';
    $or = $query->orConditionGroup();
    $has_condition = FALSE;

    if ($schema->tableExists('node__field_info')) {
      $info = $db->select('node__field_info', 'fi');
      $info->addField('fi', 'entity_id');
      $info->condition('fi.bundle', $def['bundle']);
      $info->condition('fi.deleted', 0);
      $info->condition('fi.field_info_value', $like, 'LIKE');
      $or->condition($alias . '.nid', $info, 'IN');
      $has_condition = TRUE;
    }

    if ($def['bundle'] === 'order_commande' && $schema->tableExists('node__field_client')) {
      $by_client = $db->select('node__field_client', 'fc');
      $by_client->innerJoin('node_field_data', 'cn', 'cn.nid = fc.field_client_target_id AND cn.default_langcode = 1');
      $by_client->addField('fc', 'entity_id');
      $by_client->condition('fc.bundle', $def['bundle']);
      $by_client->condition('fc.deleted', 0);
      $by_client->condition('cn.title', $like, 'LIKE');
      $or->condition($alias . '.nid', $by_client, 'IN');
      $has_condition = TRUE;
    }

    if ($has_condition) {
      $query->condition($or);
    }
    else {
      $query->where('1 = 0');
    }
  }

  private function addOrder(array &$metrics, array $order, array $def): void {
    $status = $order['status'];
    if (in_array($status, $def['excluded'] ?? [], TRUE)) {
      return;
    }
    if (in_array($status, $def['cancelled'], TRUE)) {
      $metrics['cancelled_count']++;
      $metrics['cancelled_amount'] += $order['total'];
      return;
    }
    $metrics['orders']++;
    $metrics['revenue'] += $order['total'];
    $metrics['cost'] += $order['cost'];
    $metrics['lines_without_cost'] += $order['lines_without_cost'];
    if (in_array($status, $def['paid'], TRUE)) {
      $metrics['paid_count']++;
      $metrics['paid'] += $order['total'];
    }
    $normalized = $def['status_aliases'][$status] ?? $status;
    if (in_array($normalized, $def['pending'], TRUE)) {
      $metrics['pending_count']++;
      $metrics['pending'] += $order['total'];
    }
  }

  private function emptyMetrics(): array {
    return [
      'orders' => 0,
      'revenue' => 0.0,
      'paid' => 0.0,
      'paid_count' => 0,
      'pending' => 0.0,
      'pending_count' => 0,
      'cost' => 0.0,
      'lines_without_cost' => 0,
      'cancelled_count' => 0,
      'cancelled_amount' => 0.0,
    ];
  }

  private function sumMetrics(array $a, array $b): array {
    $sum = [];
    foreach ($this->emptyMetrics() as $key => $zero) {
      $sum[$key] = ($a[$key] ?? $zero) + ($b[$key] ?? $zero);
    }
    return $sum;
  }

  private function finalizeMetrics(array $m): array {
    $m['margin'] = $m['revenue'] - $m['cost'];
    $m['margin_rate'] = $m['revenue'] > 0 ? round(100 * $m['margin'] / $m['revenue'], 1) : NULL;
    $m['average_order'] = $m['orders'] > 0 ? round($m['revenue'] / $m['orders']) : 0;
    foreach (['revenue', 'paid', 'cost', 'cancelled_amount', 'pending', 'margin'] as $key) {
      $m[$key] = round($m[$key], 2);
    }
    return $m;
  }

  /**
   * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
   */
  private function resolveRange(Request $request, string $period, \DateTimeZone $tz): array {
    $parse = static function ($value) use ($tz): ?\DateTimeImmutable {
      $value = trim((string) $value);
      if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return NULL;
      }
      $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);
      return $date ?: NULL;
    };

    $to = $parse($request->query->get('date_to'));
    $to = ($to ?? new \DateTimeImmutable('today', $tz))->setTime(23, 59, 59);

    $from = $parse($request->query->get('date_from'));
    if (!$from) {
      $count = self::DEFAULT_BUCKETS[$period] - 1;
      $from = match ($period) {
        'week' => $to->modify('monday this week')->modify("-{$count} weeks"),
        'year' => $to->setDate((int) $to->format('Y') - $count, 1, 1),
        default => $to->modify('first day of this month')->modify("-{$count} months"),
      };
    }
    $from = $from->setTime(0, 0, 0);

    if ($from > $to) {
      [$from, $to] = [$to->setTime(0, 0, 0), $from->setTime(23, 59, 59)];
    }
    return [$from, $to];
  }

  /**
   * Toutes les tranches de la période (vides incluses), dans l'ordre.
   */
  private function buildBuckets(string $period, \DateTimeImmutable $from, \DateTimeImmutable $to): array {
    $buckets = [];
    $cursor = match ($period) {
      'week' => $from->modify('monday this week'),
      'year' => $from->setDate((int) $from->format('Y'), 1, 1),
      default => $from->modify('first day of this month'),
    };
    $step = ['week' => '+1 week', 'month' => '+1 month', 'year' => '+1 year'][$period];

    for ($i = 0; $cursor <= $to && $i < 520; $i++) {
      $key = $this->bucketKey($period, $cursor);
      $buckets[$key] = [
        'label' => $this->bucketLabel($period, $cursor),
        'start' => $cursor->format('Y-m-d'),
        'boutique' => $this->emptyMetrics(),
        'commande' => $this->emptyMetrics(),
      ];
      $cursor = $cursor->modify($step);
    }
    return $buckets;
  }

  private function bucketKey(string $period, \DateTimeImmutable $date): string {
    return match ($period) {
      'week' => $date->format('o-\WW'),
      'year' => $date->format('Y'),
      default => $date->format('Y-m'),
    };
  }

  private function bucketLabel(string $period, \DateTimeImmutable $date): string {
    $months = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
    return match ($period) {
      'week' => 'Sem. ' . $date->format('W') . ' (' . $date->format('d/m') . ')',
      'year' => $date->format('Y'),
      default => $months[(int) $date->format('n') - 1] . ' ' . $date->format('Y'),
    };
  }

  protected function denyUnlessAdmin(Request $request): ?JsonResponse {
    $user = $this->authenticate($request);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    if (!in_array('administrator', $user->getRoles(), TRUE)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Accès réservé aux administrateurs.'], 403);
    }
    return NULL;
  }

  /**
   * Bearer / X-Auth-Token / ?token= / cookie : premier jeton valide.
   */
  protected function authenticate(Request $request) {
    if (!\Drupal::hasService('api_solutions.api_crud')) {
      return NULL;
    }
    $candidates = [];
    $auth_header = (string) $request->headers->get('Authorization', '');
    if (preg_match('/Bearer\s+(.+)/i', $auth_header, $matches)) {
      $candidates[] = trim($matches[1]);
    }
    $candidates[] = (string) $request->headers->get('X-Auth-Token', '');
    $candidates[] = (string) $request->query->get('token', '');
    $candidates[] = (string) $request->cookies->get('auth_token', '');

    $crud = \Drupal::service('api_solutions.api_crud');
    foreach (array_unique(array_filter($candidates)) as $token) {
      $user = $crud->validateBearerToken($token);
      if ($user) {
        return $user;
      }
    }
    return NULL;
  }

}
