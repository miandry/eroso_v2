<?php

namespace Drupal\mz_eroso_v2\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\mz_eroso_v2\Traits\RevisionLogTrait;
use Drupal\node\Entity\Node;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * JSON API for order_commande (liste, filtres, recherche produit).
 */
class OrderCommandeApiController extends ControllerBase {

  use RevisionLogTrait;

  /**
   * Liste paginée des commandes sur commande.
   *
   * Query:
   * - offset : taille de page (défaut 20)
   * - pager : index de page depuis 0
   * - sort[val], sort[op] : tri (défaut created DESC)
   * - filters[field_status_commande][val] : filtre statut (valeur machine)
   * - search : ≥ 2 car. — titre, field_info, nom du client (field_client), nom ou SKU produit (lignes panier)
   * - date_from, date_to : Y-m-d (optionnel) — filtre sur created (timezone site)
   *
   * Réponse : { "rows": [ ... entity_parser node ... ], "total": int }
   */
  public function list(Request $request) {
    try {
      $pager = (int) $request->query->get('pager', 0);
      $offset = (int) $request->query->get('offset', 20);
      if ($offset < 1) {
        $offset = 20;
      }
      if ($pager < 0) {
        $pager = 0;
      }

      $query_params = $request->query->all();
      $sort = isset($query_params['sort']) && is_array($query_params['sort']) ? $query_params['sort'] : [];
      $sort_field = isset($sort['val']) ? (string) $sort['val'] : 'created';
      $sort_dir = isset($sort['op']) ? strtoupper((string) $sort['op']) : 'DESC';
      if (!in_array($sort_field, ['created', 'changed', 'nid', 'title'], TRUE)) {
        $sort_field = 'created';
      }
      if (!in_array($sort_dir, ['ASC', 'DESC'], TRUE)) {
        $sort_dir = 'DESC';
      }

      $filters = isset($query_params['filters']) && is_array($query_params['filters']) ? $query_params['filters'] : [];
      $status = '';
      if (isset($filters['field_status_commande']['val'])) {
        $status = trim((string) $filters['field_status_commande']['val']);
      }

      $search = trim((string) $request->query->get('search', ''));

      $date_from = $this->normalizeDateParam($request->query->get('date_from'));
      $date_to = $this->normalizeDateParam($request->query->get('date_to'));
      $created_min = $date_from ? $this->dayStartTimestamp($date_from) : NULL;
      $created_max = $date_to ? $this->dayEndTimestamp($date_to) : NULL;
      if ($created_min !== NULL && $created_max !== NULL && $created_min > $created_max) {
        $tmp = $created_min;
        $created_min = $created_max;
        $created_max = $tmp;
      }

      $query_count = \Drupal::entityQuery('node')->accessCheck(FALSE);
      $this->applyListConditions($query_count, $status, $search, $created_min, $created_max);
      $total = (int) $query_count->count()->execute();

      $query_list = \Drupal::entityQuery('node')->accessCheck(FALSE);
      $this->applyListConditions($query_list, $status, $search, $created_min, $created_max);
      $nids = $query_list
        ->sort($sort_field, $sort_dir)
        ->range($pager * $offset, $offset)
        ->execute();

      $results = [];
      $parser = \Drupal::service('entity_parser.manager');
      foreach ($nids as $nid) {
        $nid = (int) $nid;
        if ($nid < 1) {
          continue;
        }
        try {
          $row = $parser->loader_entity_by_type($nid, 'node');
          if (!is_array($row)) {
            $row = [];
          }
          if (!isset($row['nid']) && !isset($row['id'])) {
            $row['nid'] = $nid;
          }
          $results[] = $row;
        }
        catch (\Throwable $e) {
          \Drupal::logger('mz_eroso_v2')->warning('order_commande list parse nid @nid: @msg', [
            '@nid' => $nid,
            '@msg' => $e->getMessage(),
          ]);
        }
      }

      return new JsonResponse([
        'rows' => array_values($results),
        'total' => $total,
      ]);
    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('order_commande list: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse([
        'message' => 'Erreur liste commandes',
        'status' => 'error',
      ], 500);
    }
  }

  /**
   * Statistiques des commandes correspondant aux filtres de la liste.
   *
   * Réponse : { "total": int, "revenue": float, "by_status": { status: int } }
   * Le revenu exclut les commandes annulées.
   */
  public function stats(Request $request) {
    try {
      $query_params = $request->query->all();
      $filters = isset($query_params['filters']) && is_array($query_params['filters']) ? $query_params['filters'] : [];
      $status = isset($filters['field_status_commande']['val']) ? trim((string) $filters['field_status_commande']['val']) : '';
      $search = trim((string) $request->query->get('search', ''));

      $date_from = $this->normalizeDateParam($request->query->get('date_from'));
      $date_to = $this->normalizeDateParam($request->query->get('date_to'));
      $created_min = $date_from ? $this->dayStartTimestamp($date_from) : NULL;
      $created_max = $date_to ? $this->dayEndTimestamp($date_to) : NULL;
      if ($created_min !== NULL && $created_max !== NULL && $created_min > $created_max) {
        [$created_min, $created_max] = [$created_max, $created_min];
      }

      $query = \Drupal::entityQuery('node')->accessCheck(FALSE);
      $this->applyListConditions($query, $status, $search, $created_min, $created_max);
      $nids = array_values($query->execute());

      $by_status = [];
      $revenue = 0.0;
      $storage = \Drupal::entityTypeManager()->getStorage('node');
      foreach (array_chunk($nids, 200) as $chunk) {
        foreach ($storage->loadMultiple($chunk) as $node) {
          $node_status = $node->hasField('field_status_commande')
            ? (string) ($node->get('field_status_commande')->value ?? '')
            : '';
          $by_status[$node_status] = ($by_status[$node_status] ?? 0) + 1;
          if ($node_status !== 'annuler' && $node->hasField('field_total')) {
            $revenue += (float) ($node->get('field_total')->value ?? 0);
          }
        }
        $storage->resetCache($chunk);
      }

      return new JsonResponse([
        'total' => count($nids),
        'revenue' => $revenue,
        'by_status' => $by_status,
      ]);
    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('order_commande stats: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['message' => 'Erreur statistiques commandes', 'status' => 'error'], 500);
    }
  }

  /**
   * Conditions EntityQuery pour le bundle order_commande.
   */
  private function applyListConditions($query, $status, $search, $created_min = NULL, $created_max = NULL) {
    $query->condition('type', 'order_commande');

    if ($created_min !== NULL) {
      $query->condition('created', $created_min, '>=');
    }
    if ($created_max !== NULL) {
      $query->condition('created', $created_max, '<=');
    }

    if ($status !== '') {
      $query->condition('field_status_commande.value', $status, '=');
    }

    if (strlen($search) >= 2) {
      $or = $query->orConditionGroup();
      $or->condition('title', $search, 'CONTAINS');
      $or->condition('field_info', $search, 'CONTAINS');

      // Nom du client (nœud référencé par field_client).
      $client_ids = \Drupal::entityQuery('node')->accessCheck(FALSE)
        ->condition('type', 'client')
        ->condition('title', $search, 'CONTAINS')
        ->range(0, 500)
        ->execute();
      if (!empty($client_ids)) {
        $or->condition('field_client', array_values($client_ids), 'IN');
      }

      $pq = \Drupal::entityQuery('node')->accessCheck(FALSE)
        ->condition('type', 'product_commande');
      $p_or = $pq->orConditionGroup();
      $p_or->condition('title', $search, 'CONTAINS');
      $p_or->condition('field_sku', $search, 'CONTAINS');
      $pq->condition($p_or);
      $pids = $pq->execute();

      if (!empty($pids)) {
        $pids = array_values($pids);
        $cq = \Drupal::entityQuery('node')->accessCheck(FALSE)
          ->condition('type', 'cart_commande')
          ->condition('field_product_id', $pids, 'IN');
        $cart_ids = $cq->execute();
        if (!empty($cart_ids)) {
          $or->condition('field_carts', array_values($cart_ids), 'IN');
        }
      }

      $query->condition($or);
    }
  }

  /**
   * Valide Y-m-d et retour la chaîne ou NULL.
   */
  private function normalizeDateParam($value): ?string {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    $s = trim((string) $value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
      return NULL;
    }
    $parts = explode('-', $s);
    if (!checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
      return NULL;
    }
    return $s;
  }

  /**
   * Début de journée (timezone Drupal) en timestamp Unix.
   */
  private function dayStartTimestamp(string $ymd): ?int {
    try {
      $tz_name = \Drupal::config('system.date')->get('timezone.default') ?: @date_default_timezone_get() ?: 'UTC';
      $tz = new \DateTimeZone($tz_name);
      $d = new \DateTimeImmutable($ymd . ' 00:00:00', $tz);
      return $d->getTimestamp();
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * Fin de journée (timezone Drupal) en timestamp Unix.
   */
  private function dayEndTimestamp(string $ymd): ?int {
    try {
      $tz_name = \Drupal::config('system.date')->get('timezone.default') ?: @date_default_timezone_get() ?: 'UTC';
      $tz = new \DateTimeZone($tz_name);
      $d = new \DateTimeImmutable($ymd . ' 23:59:59', $tz);
      return $d->getTimestamp();
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * Met à jour le prix unitaire d'une ligne cart_commande (admin only).
   * Recalcule le total ligne et le total order_commande.
   *
   * POST JSON: order_nid, cart_nid, prix_unitaire, token?
   */
  public function updateCartPrice(Request $request) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => FALSE, 'message' => 'POST required'], 405);
    }

    $body = json_decode($request->getContent(), TRUE);
    if (empty($body) || empty($body['order_nid']) || empty($body['cart_nid']) || !isset($body['prix_unitaire'])) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'order_nid, cart_nid et prix_unitaire sont requis',
      ], 400);
    }

    $user = $this->authenticateTransferRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    $roles = $user->getRoles();
    if (!in_array('administrator', $roles, TRUE) && !in_array('content_editor', $roles, TRUE)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Accès non autorisé pour modifier le prix.',
      ], 403);
    }

    $prix_unitaire = (float) $body['prix_unitaire'];
    if ($prix_unitaire < 0) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Le prix unitaire doit être positif ou nul.',
      ], 422);
    }

    $prix_achat = NULL;
    if (isset($body['prix_achat']) && $body['prix_achat'] !== '') {
      if (!is_numeric($body['prix_achat']) || (float) $body['prix_achat'] < 0) {
        return new JsonResponse([
          'status' => FALSE,
          'message' => 'Le prix d’achat doit être positif ou nul.',
        ], 422);
      }
      $prix_achat = (float) $body['prix_achat'];
    }

    $order = Node::load((int) $body['order_nid']);
    if (!$order || $order->bundle() !== 'order_commande') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable'], 404);
    }

    $order_status = $order->hasField('field_status_commande')
      ? (string) ($order->get('field_status_commande')->value ?? '')
      : '';
    if ($order_status === 'annuler') {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Commande annulée : édition impossible.',
      ], 422);
    }

    $cart_nid = (int) $body['cart_nid'];
    $cart = Node::load($cart_nid);
    if (!$cart || $cart->bundle() !== 'cart_commande') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Ligne panier introuvable'], 404);
    }

    $cart_ids = [];
    if ($order->hasField('field_carts')) {
      foreach ($order->get('field_carts') as $ref) {
        $target = (int) ($ref->target_id ?? 0);
        if ($target > 0) {
          $cart_ids[] = $target;
        }
      }
    }
    if (!in_array($cart_nid, $cart_ids, TRUE)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Cette ligne n’appartient pas à la commande spécifiée.',
      ], 422);
    }

    $product = NULL;
    if ($cart->hasField('field_product_id') && !$cart->get('field_product_id')->isEmpty()) {
      $candidate = $cart->get('field_product_id')->entity;
      if ($candidate instanceof Node && $candidate->bundle() === 'product_commande') {
        $product = $candidate;
      }
    }
    if ($prix_achat !== NULL && !$product) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Produit sur commande introuvable pour cette ligne : prix d’achat non modifiable.',
      ], 422);
    }

    $quantity = 1;
    if ($cart->hasField('field_quantite')) {
      $quantity = max(1, (int) ($cart->get('field_quantite')->value ?? 1));
    }
    $line_total = $prix_unitaire * $quantity;

    try {
      if ($cart->hasField('field_prix_unitaire')) {
        $cart->set('field_prix_unitaire', $prix_unitaire);
      }
      if ($cart->hasField('field_price')) {
        $cart->set('field_price', $prix_unitaire);
      }
      if ($cart->hasField('field_total')) {
        $cart->set('field_total', $line_total);
      }
      $this->saveNodeRevision(
        $cart,
        'API order_commande : mise à jour prix unitaire ligne #' . $cart_nid . ' → ' . $prix_unitaire . ' Ar',
        (int) $user->id(),
      );

      if ($prix_achat !== NULL && $product && $product->hasField('field_price')) {
        $product->set('field_price', $prix_achat);
        $this->saveNodeRevision(
          $product,
          'API order_commande : prix d’achat product_commande #' . $product->id() . ' → ' . $prix_achat . ' Ar (commande #' . $order->id() . ')',
          (int) $user->id(),
        );
      }

      $this->recomputeOrderCommandeTotal($order);
      $order_total = $order->hasField('field_total')
        ? (float) ($order->get('field_total')->value ?? 0)
        : $line_total;
      $this->saveNodeRevision(
        $order,
        'API order_commande : recalcul total #' . $order->id() . ' → ' . $order_total . ' Ar',
        (int) $user->id(),
      );
    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('Update order_commande cart price: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Erreur serveur: ' . $e->getMessage(),
      ], 500);
    }

    return new JsonResponse([
      'status' => TRUE,
      'message' => 'Prix mis à jour.',
      'cart_nid' => $cart_nid,
      'order_nid' => (int) $order->id(),
      'prix_unitaire' => $prix_unitaire,
      'product_nid' => $product ? (int) $product->id() : NULL,
      'prix_achat' => $product && $product->hasField('field_price') && !$product->get('field_price')->isEmpty()
        ? (float) $product->get('field_price')->value
        : NULL,
      'quantite' => $quantity,
      'field_total' => $line_total,
      'order_total' => $order_total,
    ]);
  }

  /**
   * Met à jour la quantité d'une ligne cart_commande (admin / content_editor).
   * Recalcule le total ligne (prix unitaire × qté) et le total order_commande.
   *
   * POST JSON: order_nid, cart_nid, quantite (entier ≥ 1), token?
   */
  public function updateCartQuantity(Request $request) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => FALSE, 'message' => 'POST required'], 405);
    }

    $body = json_decode($request->getContent(), TRUE);
    if (empty($body) || empty($body['order_nid']) || empty($body['cart_nid']) || !isset($body['quantite'])) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'order_nid, cart_nid et quantite sont requis',
      ], 400);
    }

    $user = $this->authenticateTransferRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    $roles = $user->getRoles();
    if (!in_array('administrator', $roles, TRUE) && !in_array('content_editor', $roles, TRUE)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Accès non autorisé pour modifier la quantité.',
      ], 403);
    }

    $raw_qty = $body['quantite'];
    if (!is_numeric($raw_qty) || (float) $raw_qty != (int) $raw_qty || (int) $raw_qty < 1) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'La quantité doit être un nombre entier supérieur ou égal à 1.',
      ], 422);
    }
    $quantity = (int) $raw_qty;

    $order = Node::load((int) $body['order_nid']);
    if (!$order || $order->bundle() !== 'order_commande') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable'], 404);
    }
    $order_status = $order->hasField('field_status_commande')
      ? (string) ($order->get('field_status_commande')->value ?? '')
      : '';
    if ($order_status === 'annuler') {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Commande annulée : édition impossible.',
      ], 422);
    }

    $cart_nid = (int) $body['cart_nid'];
    $cart = Node::load($cart_nid);
    if (!$cart || $cart->bundle() !== 'cart_commande') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Ligne panier introuvable'], 404);
    }
    $cart_ids = [];
    if ($order->hasField('field_carts')) {
      foreach ($order->get('field_carts') as $ref) {
        $target = (int) ($ref->target_id ?? 0);
        if ($target > 0) {
          $cart_ids[] = $target;
        }
      }
    }
    if (!in_array($cart_nid, $cart_ids, TRUE)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Cette ligne n’appartient pas à la commande spécifiée.',
      ], 422);
    }

    $old_qty = $cart->hasField('field_quantite')
      ? max(1, (int) ($cart->get('field_quantite')->value ?? 1))
      : 1;
    $old_line_total = $cart->hasField('field_total') ? (float) ($cart->get('field_total')->value ?? 0) : 0.0;

    // Prix unitaire : field_prix_unitaire, sinon field_price, sinon total / qté.
    $unit = NULL;
    foreach (['field_prix_unitaire', 'field_price'] as $field) {
      if ($cart->hasField($field) && !$cart->get($field)->isEmpty()) {
        $unit = (float) $cart->get($field)->value;
        break;
      }
    }
    if ($unit === NULL) {
      $unit = $old_line_total / $old_qty;
    }
    $line_total = $unit * $quantity;

    // Refuser si le nouveau total passe sous l'avance déjà versée.
    $current_total = $order->hasField('field_total') ? (float) ($order->get('field_total')->value ?? 0) : 0.0;
    $new_order_total = $current_total - $old_line_total + $line_total;
    $avance = $order->hasField('field_avance') ? (float) ($order->get('field_avance')->value ?? 0) : 0.0;
    if ($avance > 0 && $new_order_total < $avance) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => sprintf(
          'Impossible : le nouveau total (%s Ar) serait inférieur à l’avance déjà versée (%s Ar). Modifiez d’abord l’avance.',
          number_format($new_order_total, 0, ',', ' '),
          number_format($avance, 0, ',', ' ')
        ),
      ], 422);
    }

    try {
      if ($cart->hasField('field_quantite')) {
        $cart->set('field_quantite', $quantity);
      }
      if ($cart->hasField('field_total')) {
        $cart->set('field_total', $line_total);
      }
      $title = (string) $cart->getTitle();
      if (preg_match('/\sx\d+$/', $title)) {
        $cart->setTitle(preg_replace('/\sx\d+$/', ' x' . $quantity, $title));
      }
      $this->saveNodeRevision(
        $cart,
        'API order_commande : quantité ligne #' . $cart_nid . ' ' . $old_qty . ' → ' . $quantity,
        (int) $user->id(),
      );

      $this->recomputeOrderCommandeTotal($order);
      $order_total = $order->hasField('field_total')
        ? (float) ($order->get('field_total')->value ?? 0)
        : $line_total;
      if ($avance > 0 && $order_total < $avance) {
        throw new \RuntimeException('total inférieur à l’avance après recalcul');
      }
      $this->saveNodeRevision(
        $order,
        'API order_commande : recalcul total #' . $order->id() . ' → ' . $order_total . ' Ar (quantité ligne #' . $cart_nid . ')',
        (int) $user->id(),
      );
    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('Update order_commande cart quantity: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Erreur serveur: ' . $e->getMessage(),
      ], 500);
    }

    return new JsonResponse([
      'status' => TRUE,
      'message' => 'Quantité mise à jour.',
      'cart_nid' => $cart_nid,
      'order_nid' => (int) $order->id(),
      'quantite' => $quantity,
      'prix_unitaire' => $unit,
      'field_total' => $line_total,
      'order_total' => $order_total,
      'title' => (string) $cart->getTitle(),
    ]);
  }

  /**
   * Supprime une ligne cart_commande d'une commande (admin / content_editor).
   *
   * POST JSON: order_nid, cart_nid, token?
   */
  public function deleteCartLine(Request $request) {
    $ctx = $this->loadEditableOrderCommande($request, ['order_nid', 'cart_nid'], 'supprimer un article');
    if ($ctx instanceof JsonResponse) {
      return $ctx;
    }
    [$order, $user, $body] = $ctx;

    $cart_nid = (int) $body['cart_nid'];
    $cart = Node::load($cart_nid);
    if (!$cart || $cart->bundle() !== 'cart_commande') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Ligne panier introuvable'], 404);
    }
    $cart_ids = $this->orderCartIds($order);
    if (!in_array($cart_nid, $cart_ids, TRUE)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Cette ligne n’appartient pas à la commande spécifiée.',
      ], 422);
    }
    if (count($cart_ids) < 2) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Impossible de supprimer le dernier article. Utilisez « Supprimer la commande » si besoin.',
      ], 422);
    }

    $line_total = $cart->hasField('field_total') ? (float) ($cart->get('field_total')->value ?? 0) : 0.0;
    $current_total = $order->hasField('field_total') ? (float) ($order->get('field_total')->value ?? 0) : 0.0;
    if ($refusal = $this->refuseBelowAvance($order, $current_total - $line_total)) {
      return $refusal;
    }

    try {
      $label = (string) $cart->getTitle();
      $remaining = array_values(array_filter($cart_ids, static fn ($id) => $id !== $cart_nid));
      $order->set('field_carts', $remaining);
      $this->recomputeOrderCommandeTotal($order);
      $order_total = $order->hasField('field_total') ? (float) ($order->get('field_total')->value ?? 0) : 0.0;
      $this->saveNodeRevision(
        $order,
        'API order_commande : suppression ligne #' . $cart_nid . ' « ' . $label . ' » → total ' . $order_total . ' Ar',
        (int) $user->id(),
      );
      $cart->delete();
    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('Delete order_commande cart line: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => 'Erreur serveur: ' . $e->getMessage()], 500);
    }

    return new JsonResponse([
      'status' => TRUE,
      'message' => 'Article supprimé.',
      'order_nid' => (int) $order->id(),
      'cart_nid' => $cart_nid,
      'order_total' => $order_total,
    ]);
  }

  /**
   * Déplace les lignes sélectionnées dans une nouvelle commande.
   */
  public function splitCartLines(Request $request): JsonResponse {
    $ctx = $this->loadEditableOrderCommande($request, ['order_nid', 'cart_nids'], 'scinder une commande');
    if ($ctx instanceof JsonResponse) {
      return $ctx;
    }
    [$order, $user, $body] = $ctx;
    $selected = $body['cart_nids'];
    if (!is_array($selected) || array_filter($selected, static fn ($id) => !is_int($id) || $id < 1)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Sélectionnez des lignes valides.'], 400);
    }

    $lock = \Drupal::lock();
    $key = 'mz_eroso_v2.split_order.' . $order->id();
    if (!$lock->acquire($key)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Une séparation est déjà en cours.'], 409);
    }
    try {
      $order = \Drupal::entityTypeManager()->getStorage('node')->loadUnchanged($order->id());
      if (!$order) {
        return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable.'], 404);
      }
      $status = (string) ($order->get('field_status_commande')->value ?? '');
      if (in_array($status, ['annuler', 'payer_recue'], TRUE)) {
        return new JsonResponse(['status' => FALSE, 'message' => 'Une commande annulée ou payée ne peut pas être scindée.'], 422);
      }
      $cart_ids = $this->orderCartIds($order);
      $moved = array_values(array_intersect($cart_ids, $selected));
      $remaining = array_values(array_diff($cart_ids, $selected));
      if (array_diff($selected, $moved)) {
        return new JsonResponse(['status' => FALSE, 'message' => 'La sélection a changé. Actualisez la commande.'], 409);
      }
      if (!$remaining) {
        return new JsonResponse(['status' => FALSE, 'message' => 'Gardez au moins un article dans la commande d’origine.'], 422);
      }
      $carts = Node::loadMultiple($moved);
      if (array_diff($moved, array_keys($carts))) {
        return new JsonResponse(['status' => FALSE, 'message' => 'Un article sélectionné est introuvable.'], 409);
      }
      foreach ($carts as $cart) {
        if ($cart->bundle() !== 'cart_commande' || ($cart->hasField('field_status_cart_commande') && $cart->get('field_status_cart_commande')->value === 'transfer_vers_boutique')) {
          return new JsonResponse(['status' => FALSE, 'message' => 'La sélection contient un article non déplaçable.'], 422);
        }
      }

      $order->set('field_carts', $remaining);
      $this->recomputeOrderCommandeTotal($order);
      if ($refusal = $this->refuseBelowAvance($order, (float) $order->get('field_total')->value)) {
        return $refusal;
      }
      $new_order = Node::create([
        'type' => 'order_commande',
        'title' => 'Commande séparée de #' . $order->id(),
        'uid' => $user->id(),
        'field_carts' => $moved,
        'field_status_commande' => $status === 'avance_payer' ? 'draft' : ($status ?: 'draft'),
      ]);
      foreach (['field_client', 'field_info'] as $field) {
        $this->copyNodeField($order, $new_order, $field);
      }
      if ($new_order->hasField('field_date')) {
        $new_order->set('field_date', date('Y-m-d'));
      }
      $this->recomputeOrderCommandeTotal($new_order);

      $transaction = \Drupal::database()->startTransaction();
      try {
        $this->saveNodeRevision($new_order, 'Articles déplacés depuis la commande #' . $order->id(), (int) $user->id());
        $this->saveNodeRevision($order, 'Articles déplacés vers la commande #' . $new_order->id(), (int) $user->id());
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
      unset($transaction);

      return new JsonResponse(['status' => TRUE, 'order_nid' => (int) $new_order->id()], 201);
    }
    catch (\Throwable $e) {
      \Drupal::logger('mz_eroso_v2')->error('Split order_commande: @message', ['@message' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => 'Impossible de créer la nouvelle commande.'], 500);
    }
    finally {
      $lock->release($key);
    }
  }

  /**
   * Ajoute une ligne cart_commande à une commande (admin / content_editor).
   *
   * POST JSON: order_nid, product_nid, quantite (entier ≥ 1),
   *   prix_unitaire? (défaut : prix de la valeur d'attribut, sinon field_prix_vente),
   *   attributes? ({nom: valeur}), token?
   */
  public function addCartLine(Request $request) {
    $ctx = $this->loadEditableOrderCommande($request, ['order_nid', 'product_nid'], 'ajouter un article');
    if ($ctx instanceof JsonResponse) {
      return $ctx;
    }
    [$order, $user, $body] = $ctx;

    $raw_qty = $body['quantite'] ?? 1;
    if (!is_numeric($raw_qty) || (float) $raw_qty != (int) $raw_qty || (int) $raw_qty < 1) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'La quantité doit être un nombre entier supérieur ou égal à 1.',
      ], 422);
    }
    $quantity = (int) $raw_qty;

    $product = Node::load((int) $body['product_nid']);
    if (!$product || $product->bundle() !== 'product_commande') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Produit sur commande introuvable'], 404);
    }

    $selection = $this->normalizeAttributeSelection($body['attributes'] ?? [], $product);
    $missing = $this->missingAttributeNames($product, $selection);
    if ($missing) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Choisir ' . implode(', ', $missing) . ' pour ' . $product->getTitle(),
      ], 422);
    }

    if (isset($body['prix_unitaire']) && $body['prix_unitaire'] !== '' && $body['prix_unitaire'] !== NULL) {
      if (!is_numeric($body['prix_unitaire']) || (float) $body['prix_unitaire'] < 0) {
        return new JsonResponse([
          'status' => FALSE,
          'message' => 'Le prix unitaire doit être positif ou nul.',
        ], 422);
      }
      $prix_unitaire = (float) $body['prix_unitaire'];
    }
    else {
      $prix_unitaire = $this->priceForSelection($product, $selection);
    }
    $line_total = $prix_unitaire * $quantity;

    try {
      $selection_label = $selection ? ' (' . implode(', ', array_values($selection)) . ')' : '';
      $cart = Node::create([
        'type' => 'cart_commande',
        'title' => mb_substr($product->getTitle() . $selection_label . ' x' . $quantity, 0, 255),
        'uid' => $user->id(),
      ]);
      if ($selection && $cart->hasField('field_attributs')) {
        $cart->set('field_attributs', json_encode($selection, JSON_UNESCAPED_UNICODE));
      }
      if ($cart->hasField('field_product_id')) {
        $cart->set('field_product_id', $product->id());
      }
      if ($cart->hasField('field_quantite')) {
        $cart->set('field_quantite', $quantity);
      }
      if ($cart->hasField('field_prix_unitaire')) {
        $cart->set('field_prix_unitaire', $prix_unitaire);
      }
      if ($cart->hasField('field_price')) {
        $cart->set('field_price', $prix_unitaire);
      }
      if ($cart->hasField('field_total')) {
        $cart->set('field_total', $line_total);
      }
      if ($cart->hasField('field_status_cart_commande')) {
        $cart->set('field_status_cart_commande', 'process');
      }
      $this->saveNodeRevision(
        $cart,
        'API order_commande : ajout ligne « ' . $product->getTitle() . ' » (qté ' . $quantity . ') à la commande #' . $order->id(),
        (int) $user->id(),
      );

      $cart_ids = $this->orderCartIds($order);
      $cart_ids[] = (int) $cart->id();
      $order->set('field_carts', $cart_ids);
      $this->recomputeOrderCommandeTotal($order);
      $order_total = $order->hasField('field_total') ? (float) ($order->get('field_total')->value ?? 0) : $line_total;
      $this->saveNodeRevision(
        $order,
        'API order_commande : ajout ligne #' . $cart->id() . ' « ' . $cart->getTitle() . ' » → total ' . $order_total . ' Ar',
        (int) $user->id(),
      );
    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('Add order_commande cart line: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => 'Erreur serveur: ' . $e->getMessage()], 500);
    }

    return new JsonResponse([
      'status' => TRUE,
      'message' => 'Article ajouté.',
      'order_nid' => (int) $order->id(),
      'cart_nid' => (int) $cart->id(),
      'quantite' => $quantity,
      'prix_unitaire' => $prix_unitaire,
      'field_total' => $line_total,
      'order_total' => $order_total,
    ]);
  }

  /**
   * Contrôles communs (POST, champs requis, auth, rôle, commande non annulée).
   *
   * @return array|\Symfony\Component\HttpFoundation\JsonResponse
   *   [order, user, body] ou la réponse d'erreur.
   */
  private function loadEditableOrderCommande(Request $request, array $required, string $action) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => FALSE, 'message' => 'POST required'], 405);
    }
    $body = json_decode($request->getContent(), TRUE);
    foreach ($required as $key) {
      if (!is_array($body) || empty($body[$key])) {
        return new JsonResponse([
          'status' => FALSE,
          'message' => implode(', ', $required) . ' sont requis',
        ], 400);
      }
    }
    $user = $this->authenticateTransferRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    $roles = $user->getRoles();
    if (!in_array('administrator', $roles, TRUE) && !in_array('content_editor', $roles, TRUE)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Accès non autorisé pour ' . $action . '.',
      ], 403);
    }
    $order = Node::load((int) $body['order_nid']);
    if (!$order || $order->bundle() !== 'order_commande' || !$order->hasField('field_carts')) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable'], 404);
    }
    $status = $order->hasField('field_status_commande')
      ? (string) ($order->get('field_status_commande')->value ?? '')
      : '';
    if ($status === 'annuler') {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Commande annulée : édition impossible.',
      ], 422);
    }
    return [$order, $user, $body];
  }

  /**
   * Ids des lignes (field_carts) d'une commande.
   */
  private function orderCartIds(Node $order): array {
    $ids = [];
    foreach ($order->get('field_carts') as $ref) {
      $target = (int) ($ref->target_id ?? 0);
      if ($target > 0) {
        $ids[] = $target;
      }
    }
    return $ids;
  }

  /**
   * Réponse 422 si le total passe sous l'avance déjà versée, sinon NULL.
   */
  private function refuseBelowAvance(Node $order, float $new_total): ?JsonResponse {
    $avance = $order->hasField('field_avance') ? (float) ($order->get('field_avance')->value ?? 0) : 0.0;
    if ($avance > 0 && $new_total < $avance - 0.01) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => sprintf(
          'Impossible : le nouveau total (%s Ar) serait inférieur à l’avance déjà versée (%s Ar). Modifiez d’abord l’avance.',
          number_format($new_total, 0, ',', ' '),
          number_format($avance, 0, ',', ' ')
        ),
      ], 422);
    }
    return NULL;
  }

  /**
   * Attributs du produit (field_attributs JSON) : [{name, values, details}].
   */
  private function getProductAttributes(Node $product): array {
    if (!$product->hasField('field_attributs') || $product->get('field_attributs')->isEmpty()) {
      return [];
    }
    $data = json_decode((string) $product->get('field_attributs')->value, TRUE);
    return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
  }

  /**
   * Garde seulement les paires nom => valeur existant sur le produit
   * (même logique que OrderLocalController::normalizeAttributeSelection).
   */
  private function normalizeAttributeSelection($raw, Node $product): array {
    if (!is_array($raw) || !$raw) {
      return [];
    }
    $out = [];
    foreach ($this->getProductAttributes($product) as $attr) {
      $name = trim((string) ($attr['name'] ?? ''));
      if ($name === '' || !isset($raw[$name])) {
        continue;
      }
      $wanted = trim((string) $raw[$name]);
      foreach ((array) ($attr['values'] ?? []) as $value) {
        if ((string) $value === $wanted) {
          $out[$name] = $wanted;
          break;
        }
      }
    }
    return $out;
  }

  /**
   * Noms d'attributs (avec valeurs) non choisis.
   */
  private function missingAttributeNames(Node $product, array $selection): array {
    $missing = [];
    foreach ($this->getProductAttributes($product) as $attr) {
      $name = trim((string) ($attr['name'] ?? ''));
      if ($name !== '' && !empty($attr['values']) && !isset($selection[$name])) {
        $missing[] = $name;
      }
    }
    return $missing;
  }

  /**
   * Prix : 1er prix propre à une valeur choisie, sinon field_prix_vente / field_price.
   */
  private function priceForSelection(Node $product, array $selection): float {
    foreach ($this->getProductAttributes($product) as $attr) {
      $name = trim((string) ($attr['name'] ?? ''));
      if (isset($selection[$name]) && isset($attr['details'][$selection[$name]]['price']) && is_numeric($attr['details'][$selection[$name]]['price'])) {
        return (float) $attr['details'][$selection[$name]]['price'];
      }
    }
    foreach (['field_prix_vente', 'field_price'] as $field) {
      if ($product->hasField($field) && !$product->get($field)->isEmpty()) {
        return (float) $product->get($field)->value;
      }
    }
    return 0.0;
  }

  /**
   * Transfère des lignes cart_commande vers le catalogue product (+ stock in).
   *
   * POST JSON:
   * - token (optionnel si cookie / Bearer)
   * - order_nid (int)
   * - lines (array) — [{ cart_nid, quantity }] quantité à transférer par ligne
   * - cart_nids (int[], legacy) — transfère la quantité restante de chaque ligne
   *
   * Pour chaque ligne : product_commande → product (match SKU ou création),
   * entrée stock boutique, sortie stock product_commande si applicable,
   * décrémente la quantité cart ; supprime cart / product_commande si qty = 0.
   */
  public function transferCartLinesToBoutique(Request $request) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => FALSE, 'message' => 'POST required'], 405);
    }

    $body = json_decode($request->getContent(), TRUE);
    if (!is_array($body) || empty($body['order_nid'])) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'order_nid est requis',
      ], 400);
    }

    $transfer_lines = $this->parseTransferLinesRequest($body);
    if (empty($transfer_lines)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'lines ou cart_nids (tableau) est requis',
      ], 400);
    }

    $user = $this->authenticateTransferRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }

    $roles = $user->getRoles();
    if (!in_array('administrator', $roles, TRUE) && !in_array('content_editor', $roles, TRUE)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Accès non autorisé'], 403);
    }

    $order = Node::load((int) $body['order_nid']);
    if (!$order || $order->bundle() !== 'order_commande') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable'], 404);
    }

    $order_status = $order->hasField('field_status_commande')
      ? (string) ($order->get('field_status_commande')->value ?? '')
      : '';
    if ($order_status === 'annuler') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande annulée'], 422);
    }

    $allowed_cart_nids = [];
    if ($order->hasField('field_carts') && !$order->get('field_carts')->isEmpty()) {
      foreach ($order->get('field_carts') as $item) {
        if (!empty($item->target_id)) {
          $allowed_cart_nids[(int) $item->target_id] = TRUE;
        }
      }
    }

    $results = [];
    $errors = [];
    $order_dirty = FALSE;

    foreach ($transfer_lines as $line_request) {
      $cart_nid = (int) ($line_request['cart_nid'] ?? 0);
      $requested_qty = (int) ($line_request['quantity'] ?? 0);
      if ($cart_nid < 1) {
        continue;
      }

      if (empty($allowed_cart_nids[$cart_nid])) {
        $errors[] = "Ligne $cart_nid : n'appartient pas à cette commande";
        continue;
      }

      $cart = Node::load($cart_nid);
      if (!$cart || $cart->bundle() !== 'cart_commande') {
        $errors[] = "Ligne $cart_nid : cart_commande introuvable";
        continue;
      }

      $line_status = $cart->hasField('field_status_cart_commande')
        ? (string) ($cart->get('field_status_cart_commande')->value ?? '')
        : '';
      if ($line_status === 'transfer_vers_boutique') {
        $results[] = [
          'cart_nid' => $cart_nid,
          'skipped' => TRUE,
          'message' => 'Déjà entièrement transféré',
        ];
        continue;
      }

      $line_qty = 0;
      if ($cart->hasField('field_quantite')) {
        $line_qty = (int) ($cart->get('field_quantite')->value ?? 0);
      }
      if ($line_qty <= 0) {
        $errors[] = "Ligne $cart_nid : quantité restante nulle";
        continue;
      }

      $transfer_qty = $requested_qty > 0 ? $requested_qty : $line_qty;
      if ($transfer_qty > $line_qty) {
        $errors[] = "Ligne $cart_nid : quantité demandée ($transfer_qty) supérieure au reste ($line_qty)";
        continue;
      }
      if ($transfer_qty <= 0) {
        $errors[] = "Ligne $cart_nid : quantité de transfert invalide";
        continue;
      }

      $pc_nid = NULL;
      if ($cart->hasField('field_product_id') && !$cart->get('field_product_id')->isEmpty()) {
        $pc_nid = (int) $cart->get('field_product_id')->target_id;
      }
      if (!$pc_nid) {
        $errors[] = "Ligne $cart_nid : product_commande manquant";
        continue;
      }

      $pc = Node::load($pc_nid);
      if (!$pc || $pc->bundle() !== 'product_commande') {
        $errors[] = "Ligne $cart_nid : product_commande $pc_nid introuvable";
        continue;
      }

      $unit_price = 0.0;
      if ($cart->hasField('field_prix_unitaire') && !$cart->get('field_prix_unitaire')->isEmpty()) {
        $unit_price = (float) $cart->get('field_prix_unitaire')->value;
      }
      elseif ($cart->hasField('field_price') && !$cart->get('field_price')->isEmpty()) {
        $unit_price = (float) $cart->get('field_price')->value;
      }
      elseif ($pc->hasField('field_prix_vente') && !$pc->get('field_prix_vente')->isEmpty()) {
        $unit_price = (float) $pc->get('field_prix_vente')->value;
      }

      $purchase_price = $unit_price;
      if ($pc->hasField('field_price') && (float) ($pc->get('field_price')->value ?? 0) > 0) {
        $purchase_price = (float) $pc->get('field_price')->value;
      }

      $transfer_total = $purchase_price * $transfer_qty;
      $remaining_qty = $line_qty - $transfer_qty;
      $pc_title = $pc->getTitle();

      try {
        $product_result = $this->findOrCreateProductFromProductCommande($pc, $user);
        $product = $product_result['node'];
        $this->createStockInMovement(
          $product,
          $transfer_qty,
          $purchase_price,
          $unit_price,
          $transfer_total,
          $user,
          'Transfert commande sur commande #' . $order->id() . ' (ligne #' . $cart_nid . ')'
        );

        $pc_deleted = FALSE;
        if ($pc->hasField('field_quantite_disponible')) {
          $pc_qty = (int) ($pc->get('field_quantite_disponible')->value ?? 0);
          if ($pc_qty > 0) {
            $out_qty = min($transfer_qty, $pc_qty);
            $this->createStockOutMovement(
              $pc,
              $out_qty,
              $user,
              'Transfert vers boutique — commande #' . $order->id()
            );
            $pc = Node::load($pc_nid);
            if ($pc && $pc->hasField('field_quantite_disponible')) {
              $pc_remaining = (int) ($pc->get('field_quantite_disponible')->value ?? 0);
              if ($pc_remaining <= 0) {
                $pc->delete();
                $pc_deleted = TRUE;
              }
            }
          }
        }

        $cart_removed = FALSE;
        if ($remaining_qty <= 0) {
          if ($cart->hasField('field_status_cart_commande')) {
            $cart->set('field_status_cart_commande', 'transfer_vers_boutique');
          }
          $this->saveNodeRevision(
            $cart,
            'API transfert boutique : ligne cart_commande #' . $cart_nid . ' entièrement transférée (statut transfer_vers_boutique)',
            (int) $user->id(),
          );
          $this->removeCartFromOrder($order, $cart_nid);
          $cart->delete();
          unset($allowed_cart_nids[$cart_nid]);
          $cart_removed = TRUE;
          $order_dirty = TRUE;
        }
        else {
          if ($cart->hasField('field_quantite')) {
            $cart->set('field_quantite', $remaining_qty);
          }
          $remaining_total = $unit_price * $remaining_qty;
          if ($cart->hasField('field_total')) {
            $cart->set('field_total', $remaining_total);
          }
          if ($cart->hasField('field_price')) {
            $cart->set('field_price', $unit_price);
          }
          $cart->setTitle($pc_title . ' x' . $remaining_qty);
          $this->saveNodeRevision(
            $cart,
            'API transfert boutique : transfert partiel ' . $transfer_qty . ' unité(s) sur ligne #' . $cart_nid . ', reste ' . $remaining_qty,
            (int) $user->id(),
          );
          $order_dirty = TRUE;
        }

        $product = Node::load($product->id());
        $stock_after = $product && $product->hasField('field_quantite_disponible')
          ? (int) ($product->get('field_quantite_disponible')->value ?? 0)
          : NULL;

        $results[] = [
          'cart_nid' => $cart_nid,
          'product_commande_nid' => $pc_nid,
          'product_commande_deleted' => $pc_deleted,
          'product_nid' => (int) $product->id(),
          'product_title' => $product->getTitle(),
          'quantity_transferred' => $transfer_qty,
          'quantity_remaining' => $remaining_qty,
          'cart_removed' => $cart_removed,
          'stock_after' => $stock_after,
          'created_product' => $product_result['created'],
        ];
      }
      catch (\Throwable $e) {
        $errors[] = "Ligne $cart_nid : " . $e->getMessage();
        \Drupal::logger('mz_eroso_v2')->error('transfer-to-boutique cart @cid: @msg', [
          '@cid' => $cart_nid,
          '@msg' => $e->getMessage(),
        ]);
      }
    }

    if ($order_dirty) {
      $this->recomputeOrderCommandeTotal($order);
      $this->saveNodeRevision(
        $order,
        'API transfert boutique : recalcul total order_commande #' . $order->id(),
        (int) $user->id(),
      );
    }

    if (empty($results) && !empty($errors)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Aucune ligne transférée',
        'errors' => $errors,
      ], 422);
    }

    return new JsonResponse([
      'status' => TRUE,
      'message' => count($results) . ' ligne(s) transférée(s) vers la boutique',
      'results' => $results,
      'errors' => $errors,
    ], empty($errors) ? 200 : 207);
  }

  /**
   * Normalise lines[] ou cart_nids[] en [{ cart_nid, quantity }].
   */
  private function parseTransferLinesRequest(array $body) : array {
    $lines = [];
    if (!empty($body['lines']) && is_array($body['lines'])) {
      foreach ($body['lines'] as $item) {
        if (!is_array($item) || empty($item['cart_nid'])) {
          continue;
        }
        $lines[] = [
          'cart_nid' => (int) $item['cart_nid'],
          'quantity' => isset($item['quantity']) ? (int) $item['quantity'] : 0,
        ];
      }
      return $lines;
    }
    if (!empty($body['cart_nids']) && is_array($body['cart_nids'])) {
      foreach ($body['cart_nids'] as $raw_cart_nid) {
        $lines[] = [
          'cart_nid' => (int) $raw_cart_nid,
          'quantity' => 0,
        ];
      }
    }
    return $lines;
  }

  /**
   * Retire une ligne cart de la commande order_commande.
   */
  private function removeCartFromOrder(Node $order, int $cart_nid) : void {
    if (!$order->hasField('field_carts')) {
      return;
    }
    $values = [];
    foreach ($order->get('field_carts') as $item) {
      $target = (int) ($item->target_id ?? 0);
      if ($target > 0 && $target !== $cart_nid) {
        $values[] = ['target_id' => $target];
      }
    }
    $order->set('field_carts', $values);
  }

  /**
   * Recalcule field_total de order_commande depuis ses cart_commande.
   */
  private function recomputeOrderCommandeTotal(Node $order) : void {
    if (!$order->hasField('field_total') || !$order->hasField('field_carts')) {
      return;
    }
    $order_total = 0.0;
    foreach ($order->get('field_carts') as $ref) {
      $cid = (int) ($ref->target_id ?? 0);
      if ($cid < 1) {
        continue;
      }
      $line = Node::load($cid);
      if (!$line) {
        continue;
      }
      if ($line->hasField('field_total') && !$line->get('field_total')->isEmpty()) {
        $order_total += (float) $line->get('field_total')->value;
      }
      elseif ($line->hasField('field_prix_unitaire') && $line->hasField('field_quantite')) {
        $order_total += (float) $line->get('field_prix_unitaire')->value
          * (int) $line->get('field_quantite')->value;
      }
    }
    $order->set('field_total', $order_total);
  }

  /**
   * Auth token (cookie, Bearer, body) — même contrat que OrderLocalController.
   */
  private function authenticateTransferRequest(Request $request, $body = NULL) {
    $token = $request->cookies->get('auth_token');
    if (!$token) {
      $auth_header = $request->headers->get('Authorization');
      if ($auth_header && preg_match('/Bearer\s+(.+)/i', $auth_header, $matches)) {
        $token = trim($matches[1]);
      }
    }
    if (!$token && is_array($body)) {
      $token = $body['token'] ?? NULL;
    }
    if (!$token) {
      return NULL;
    }
    if (!\Drupal::hasService('api_solutions.api_crud')) {
      return NULL;
    }
    return \Drupal::service('api_solutions.api_crud')->validateBearerToken($token);
  }

  /**
   * Trouve un product par SKU ou crée depuis product_commande.
   *
   * @return array{node: \Drupal\node\Entity\Node, created: bool}
   */
  private function findOrCreateProductFromProductCommande(Node $pc, $user) {
    $sku = $pc->hasField('field_sku') ? trim((string) ($pc->get('field_sku')->value ?? '')) : '';
    if ($sku !== '') {
      $nids = \Drupal::entityQuery('node')
        ->condition('type', 'product')
        ->condition('field_sku', $sku)
        ->accessCheck(FALSE)
        ->range(0, 1)
        ->execute();
      if (!empty($nids)) {
        $existing = Node::load((int) reset($nids));
        if ($existing) {
          return ['node' => $existing, 'created' => FALSE];
        }
      }
    }

    $product = Node::create([
      'type' => 'product',
      'title' => $pc->getTitle(),
      'uid' => $user->id(),
      'status' => 1,
    ]);

    $copy_fields = [
      'field_sku',
      'field_category',
      'field_description',
      'field_prix_vente',
      'field_price',
      'field_media_image',
      'field_images',
      'field_produits_attribute',
    ];
    foreach ($copy_fields as $field_name) {
      $this->copyNodeField($pc, $product, $field_name);
    }

    if ($product->hasField('field_quantite_disponible')) {
      $product->set('field_quantite_disponible', 0);
    }
    if ($product->hasField('field_status')) {
      $product->set('field_status', 'dispo');
    }

    $this->saveNodeRevision(
      $product,
      'API transfert boutique : création product depuis product_commande #' . $pc->id(),
      (int) $user->id(),
    );
    return ['node' => $product, 'created' => TRUE];
  }

  /**
   * Copie la valeur d'un champ entre deux nœuds si présent des deux côtés.
   */
  private function copyNodeField(Node $from, Node $to, string $field_name) : void {
    if (!$from->hasField($field_name) || !$to->hasField($field_name)) {
      return;
    }
    if ($from->get($field_name)->isEmpty()) {
      return;
    }
    $to->set($field_name, $from->get($field_name)->getValue());
  }

  /**
   * Crée un mouvement stock « in » (hook met à jour field_quantite_disponible).
   */
  private function createStockInMovement(Node $product, int $quantity, float $purchase_price, float $sale_price, float $line_total, $user, string $reason) : void {
    $stock = Node::create([
      'type' => 'stock',
      'title' => 'Entrée - Transfert sur commande - ' . $product->getTitle(),
      'uid' => $user->id(),
    ]);
    if ($stock->hasField('field_type')) {
      $stock->set('field_type', 'in');
    }
    if ($stock->hasField('field_product_id')) {
      $stock->set('field_product_id', $product->id());
    }
    if ($stock->hasField('field_quantite')) {
      $stock->set('field_quantite', $quantity);
    }
    if ($stock->hasField('field_prix_de_vente') && $sale_price > 0) {
      $stock->set('field_prix_de_vente', $sale_price);
    }
    if ($stock->hasField('field_price') && $purchase_price > 0) {
      $stock->set('field_price', $purchase_price);
    }
    if ($stock->hasField('field_total_price') && $line_total > 0) {
      $stock->set('field_total_price', $line_total);
    }
    if ($stock->hasField('field_date_entree')) {
      $stock->set('field_date_entree', date('Y-m-d'));
    }
    if ($stock->hasField('field_raison')) {
      $stock->set('field_raison', $reason);
    }
    $this->saveNodeRevision(
      $stock,
      'API transfert boutique : entrée stock product #' . $product->id() . ' (qté ' . $quantity . ')',
      (int) $user->id(),
    );
  }

  /**
   * Crée un mouvement stock « out » sur product (ou product_commande).
   */
  private function createStockOutMovement(Node $product, int $quantity, $user, string $reason) : void {
    $stock = Node::create([
      'type' => 'stock',
      'title' => 'Sortie - Transfert vers boutique - ' . $product->getTitle(),
      'uid' => $user->id(),
    ]);
    if ($stock->hasField('field_type')) {
      $stock->set('field_type', 'out');
    }
    if ($stock->hasField('field_product_id')) {
      $stock->set('field_product_id', $product->id());
    }
    if ($stock->hasField('field_quantite')) {
      $stock->set('field_quantite', $quantity);
    }
    if ($stock->hasField('field_date_entree')) {
      $stock->set('field_date_entree', date('Y-m-d'));
    }
    if ($stock->hasField('field_raison')) {
      $stock->set('field_raison', $reason);
    }
    $this->saveNodeRevision(
      $stock,
      'API transfert boutique : sortie stock ' . $product->bundle() . ' #' . $product->id() . ' (qté ' . $quantity . ')',
      (int) $user->id(),
    );
  }

}
