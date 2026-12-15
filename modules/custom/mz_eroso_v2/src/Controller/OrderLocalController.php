<?php

namespace Drupal\mz_eroso_v2\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\mz_eroso_v2\Traits\RevisionLogTrait;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\Entity\Node;

/**
 * Controller for Order Local API.
 */
class OrderLocalController extends ControllerBase {

  use RevisionLogTrait;

  /**
   * Authenticate request using token (cookie, header, or body).
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   * @param array|null $body
   *
   * @return \Drupal\user\Entity\User|null
   */
  private function authenticateRequest(Request $request, $body = NULL) {
    // 1. Cookie
    $token = $request->cookies->get('auth_token');

    // 2. Authorization header
    if (!$token) {
      $auth_header = $request->headers->get('Authorization');
      if ($auth_header && preg_match('/Bearer\s+(.+)/i', $auth_header, $matches)) {
        $token = trim($matches[1]);
      }
    }

    // 3. Body token
    if (!$token && $body) {
      $token = $body['token'] ?? NULL;
    }

    if (!$token) {
      return NULL;
    }

    $service = \Drupal::service('api_solutions.api_crud');
    return $service->validateBearerToken($token);
  }

  /**
   * Save order_local with cart items and update product stock.
   *
   * Expected POST body:
   * {
   *   "token": "...",
   *   "items": [
   *     { "product_nid": 123, "quantity": 2, "prix_unitaire": 5000 },
   *     ...
   *   ],
   *   "notes": "optional notes",
   *   "author": "username"
   * }
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   */
  public function saveOrderLocal(Request $request) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => false, 'message' => 'POST required'], 405);
    }

    $content = $request->getContent();
    $body = json_decode($content, TRUE);

    if (empty($body) || empty($body['items'])) {
      return new JsonResponse(['status' => false, 'message' => 'Données manquantes: items requis'], 400);
    }

    // Authenticate
    $user = $this->authenticateRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => false, 'message' => 'Token invalide ou session expirée'], 401);
    }

    $items = $body['items'];
    $notes = $body['notes'] ?? '';
    $author_name = $body['author'] ?? $user->getAccountName();
    // Caisse boutique : « Sortie » (défaut) ou « Avance payée » + montant.
    $status_local = isset($body['field_status_local']) ? trim((string) $body['field_status_local']) : 'sortie';
    if (!in_array($status_local, ['sortie', 'avance_payer'], TRUE)) {
      $status_local = 'sortie';
    }
    $avance = isset($body['avance']) && is_numeric($body['avance']) ? (float) $body['avance'] : 0.0;

    // Validate stock availability for all items first
    $stock_errors = [];
    $products_to_update = [];

    foreach ($items as $index => $item) {
      $product_nid = $item['product_nid'] ?? NULL;
      $quantity = (int) ($item['quantity'] ?? 0);

      if (!$product_nid || $quantity <= 0) {
        $stock_errors[] = "Item #$index: product_nid et quantity requis";
        continue;
      }

      $product = Node::load($product_nid);
      if (!$product || $product->bundle() !== 'product') {
        $stock_errors[] = "Item #$index: Produit $product_nid introuvable";
        continue;
      }

      $current_stock = (int) ($product->hasField('field_quantite_disponible')
        ? $product->get('field_quantite_disponible')->value
        : 0);

      if ($current_stock < $quantity) {
        $stock_errors[] = "Stock insuffisant pour " . $product->getTitle() . " (dispo: $current_stock, demandé: $quantity)";
        continue;
      }

      $selection = $this->normalizeAttributeSelection($item['attributes'] ?? [], $product);
      $missing = $this->missingAttributeNames($product, $selection);
      if ($missing) {
        $stock_errors[] = 'Choisir ' . implode(', ', $missing) . ' pour ' . $product->getTitle();
        continue;
      }

      $products_to_update[] = [
        'product' => $product,
        'quantity' => $quantity,
        'prix_unitaire' => $item['prix_unitaire'] ?? 0,
        'current_stock' => $current_stock,
        'attributes' => $selection,
      ];
    }

    // Stock total par produit (plusieurs lignes possibles : couleurs différentes)
    // et stock par valeur d'attribut quand il est renseigné.
    $qty_by_product = [];
    $qty_by_value = [];
    foreach ($products_to_update as $entry) {
      $nid = $entry['product']->id();
      $qty_by_product[$nid] = ($qty_by_product[$nid] ?? 0) + $entry['quantity'];
      foreach ($entry['attributes'] as $name => $value) {
        $k = $nid . '|' . $name . '|' . $value;
        $qty_by_value[$k] = ($qty_by_value[$k] ?? 0) + $entry['quantity'];
      }
    }
    foreach ($products_to_update as $entry) {
      $product = $entry['product'];
      $nid = $product->id();
      if ($qty_by_product[$nid] > $entry['current_stock']) {
        $stock_errors[$nid] = 'Stock insuffisant pour ' . $product->getTitle() . ' (dispo: ' . $entry['current_stock'] . ', demandé: ' . $qty_by_product[$nid] . ')';
      }
      $attrs = $this->getProductAttributes($product);
      foreach ($entry['attributes'] as $name => $value) {
        $value_stock = $this->findAttributeValueStock($attrs, $name, $value);
        $k = $nid . '|' . $name . '|' . $value;
        if ($value_stock !== NULL && $qty_by_value[$k] > $value_stock) {
          $stock_errors[$k] = 'Stock insuffisant pour ' . $product->getTitle() . ' — ' . $name . ' ' . $value . ' (dispo: ' . $value_stock . ', demandé: ' . $qty_by_value[$k] . ')';
        }
      }
    }
    $stock_errors = array_values($stock_errors);

    $expected_total = 0.0;
    foreach ($products_to_update as $entry) {
      $expected_total += (float) $entry['prix_unitaire'] * $entry['quantity'];
    }
    if ($avance < 0) {
      $stock_errors[] = "L'avance ne peut pas être négative";
    }
    elseif ($avance > $expected_total + 0.01) {
      $stock_errors[] = "L'avance (" . $avance . ' Ar) dépasse le total (' . $expected_total . ' Ar)';
    }
    if ($status_local === 'avance_payer' && $avance <= 0) {
      $stock_errors[] = "Saisir le montant de l'avance";
    }

    if (!empty($stock_errors)) {
      return new JsonResponse([
        'status' => false,
        'message' => 'Erreur de validation du stock',
        'errors' => $stock_errors,
      ], 422);
    }

    // All stock checks passed — proceed with saving
    $cart_ids = [];
    $total = 0;

    try {
      foreach ($products_to_update as $entry) {
        $product = $entry['product'];
        $quantity = $entry['quantity'];
        $prix_unitaire = (float) $entry['prix_unitaire'];
        $line_total = $prix_unitaire * $quantity;
        $total += $line_total;

        $selection = $entry['attributes'] ?? [];
        $selection_label = $selection ? ' (' . implode(', ', array_values($selection)) . ')' : '';

        // Create cart node (line item)
        $cart = Node::create([
          'type' => 'cart',
          'title' => $product->getTitle() . $selection_label . ' x' . $quantity,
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
        if ($cart->hasField('field_total')) {
          $cart->set('field_total', $line_total);
        }

        $this->saveNodeRevision(
          $cart,
          'API caisse locale : création ligne panier « ' . $product->getTitle() . ' » (qté ' . $quantity . ')',
          (int) $user->id(),
        );
        $cart_ids[] = $cart->id();


        // Record stock movement (out)
        $stock_node = Node::create([
          'type' => 'stock',
          'title' => 'Sortie - Vente locale - ' . $product->getTitle(),
          'uid' => $user->id(),
        ]);

        if ($stock_node->hasField('field_type')) {
          $stock_node->set('field_type', 'out');
        }
        if ($stock_node->hasField('field_product_id')) {
          $stock_node->set('field_product_id', $product->id());
        }
        if ($stock_node->hasField('field_quantite')) {
          $stock_node->set('field_quantite', $quantity);
        }
        if ($stock_node->hasField('field_prix_de_vente')) {
          $stock_node->set('field_prix_de_vente', $prix_unitaire);
        }
        if ($stock_node->hasField('field_total_price')) {
          $stock_node->set('field_total_price', $line_total);
        }
        if ($stock_node->hasField('field_date_entree')) {
          $stock_node->set('field_date_entree', date('Y-m-d'));
        }
        if ($stock_node->hasField('field_raison')) {
          $stock_node->set('field_raison', 'Vente locale');
        }

        $this->saveNodeRevision(
          $stock_node,
          'API caisse locale : mouvement stock sortie — « ' . $product->getTitle() . ' » (qté ' . $quantity . ')',
          (int) $user->id(),
        );

        if ($selection) {
          $this->adjustAttributeStock((int) $product->id(), $selection, -$quantity, (int) $user->id());
        }
      }

      // Create order_local node
      $order = Node::create([
        'type' => 'order_local',
        'title' => 'Vente locale - ' . date('d/m/Y H:i'),
        'uid' => $user->id(),
      ]);

      if ($order->hasField('field_date')) {
        $order->set('field_date', date('Y-m-d'));
      }
      if ($order->hasField('field_carts') && !empty($cart_ids)) {
        $order->set('field_carts', $cart_ids);
      }
      if ($order->hasField('field_total')) {
        $order->set('field_total', $total);
      }
      if ($order->hasField('field_info')) {
        $order->set('field_info', $notes);
      }
      if ($order->hasField('field_status_commande')) {
        $order->set('field_status_commande', 'payer_recue');
      }
      if ($order->hasField('field_etat_commande')) {
        $order->set('field_etat_commande', '');
      }
      if ($order->hasField('field_status_local')) {
        $order->set('field_status_local', $status_local);
      }
      if ($avance > 0 && $order->hasField('field_avance')) {
        $order->set('field_avance', $avance);
      }

      $this->saveNodeRevision(
        $order,
        'API caisse locale : création commande order_local (total ' . $total . ' Ar)',
        (int) $user->id(),
      );
      if ($avance > 0) {
        CaisseController::recordEntry($order, $avance, 'avance', $avance, 'Avance à la vente (caisse boutique)', (int) $user->id());
      }

      // Build response with updated stock info
      $updated_products = [];
      foreach ($products_to_update as $entry) {
        $p = $entry['product'];
        $updated_products[] = [
          'nid' => $p->id(),
          'title' => $p->getTitle(),
          'new_stock' => $entry['current_stock'] - $entry['quantity'],
        ];
      }

      return new JsonResponse([
        'status' => true,
        'message' => 'Vente locale enregistrée avec succès',
        'order_id' => $order->id(),
        'total' => $total,
        'cart_ids' => $cart_ids,
        'updated_products' => $updated_products,
      ]);

    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('Order local save error: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse([
        'status' => false,
        'message' => 'Erreur serveur: ' . $e->getMessage(),
      ], 500);
    }
  }

  /**
   * Update field_status_local on an order_local (admin only).
   *
   * Expected POST body:
   * {
   *   "token": "...",
   *   "nid": 123,
   *   "status": "payer"
   * }
   */
  public function updateStatusLocal(Request $request) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => false, 'message' => 'POST required'], 405);
    }

    $content = $request->getContent();
    $body = json_decode($content, TRUE);

    if (empty($body) || empty($body['nid']) || empty($body['status'])) {
      return new JsonResponse(['status' => false, 'message' => 'nid and status required'], 400);
    }

    $user = $this->authenticateRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => false, 'message' => 'Non autorisé'], 401);
    }

    $roles = $user->getRoles();
    $is_admin   = in_array('administrator', $roles, TRUE);
    $is_editor  = in_array('content_editor', $roles, TRUE);

    if (!$is_admin && !$is_editor) {
      return new JsonResponse(['status' => false, 'message' => 'Accès non autorisé'], 403);
    }

    $new_status = $body['status'];

    // content_editor : sortie, envoi livreur, annuler.
    $editor_statuses = ['sortie', 'avance_payer', 'envoi_livreur', 'annuler'];
    $admin_statuses  = ['sortie', 'avance_payer', 'envoi_livreur', 'livre_np', 'livre_p', 'annuler'];

    $allowed_statuses = $is_admin ? $admin_statuses : $editor_statuses;
    if (!in_array($new_status, $allowed_statuses, TRUE)) {
      return new JsonResponse(['status' => false, 'message' => 'Statut invalide ou non autorisé pour ce rôle'], 403);
    }

    $order = Node::load((int) $body['nid']);
    if (!$order || $order->bundle() !== 'order_local') {
      return new JsonResponse(['status' => false, 'message' => 'Commande introuvable'], 404);
    }

    $old_status = $order->hasField('field_status_local')
      ? (string) ($order->get('field_status_local')->value ?? '')
      : '';

    if ($order->hasField('field_status_local')) {
      $order->set('field_status_local', $new_status);
    }
    if ($order->hasField('field_status_commande')) {
      $commande_map = [
        'livre_p' => 'payer_recue',
        'livre_np' => 'no_payer',
        'envoi_livreur' => 'en_livraison',
        'annuler' => 'annuler',
        'sortie' => 'sortie',
      ];
      $order->set('field_status_commande', $commande_map[$new_status] ?? $new_status);
    }
    $this->saveNodeRevision(
      $order,
      'API order_local : statut « ' . $old_status . ' » → « ' . $new_status . ' »',
      (int) $user->id(),
    );

    return new JsonResponse([
      'status' => true,
      'message' => 'Statut mis à jour avec succès',
      'order_id' => $order->id(),
      'new_status' => $new_status,
    ]);
  }

  /**
   * Cancel an order_local and rollback stock.
   *
   * Expected POST body:
   * {
   *   "token": "...", // optional (cookie or Authorization header also supported)
   *   "nid": 123
   * }
   */
  public function cancelOrderLocal(Request $request) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => false, 'message' => 'POST required'], 405);
    }

    $content = $request->getContent();
    $body = json_decode($content, TRUE);

    if (empty($body) || empty($body['nid'])) {
      return new JsonResponse(['status' => false, 'message' => 'nid requis'], 400);
    }

    // Authenticate
    $user = $this->authenticateRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => false, 'message' => 'Token invalide ou session expirée'], 401);
    }

    $order_nid = (int) $body['nid'];
    $order = Node::load($order_nid);
    if (!$order || $order->bundle() !== 'order_local') {
      return new JsonResponse(['status' => false, 'message' => 'order_local introuvable'], 404);
    }

    $current_status = NULL;
    if ($order->hasField('field_status_commande')) {
      $current_status = $order->get('field_status_commande')->value;
    }

    if ($current_status === 'annuler') {
      return new JsonResponse(['status' => false, 'message' => 'Commande déjà annulée'], 422);
    }

    // Get cart ids from the order.
    $cart_ids = [];
    if ($order->hasField('field_carts')) {
      foreach ($order->get('field_carts')->getValue() as $item) {
        $cart_id = $item['target_id'] ?? $item['value'] ?? NULL;
        if ($cart_id) {
          $cart_ids[] = (int) $cart_id;
        }
      }
    }

    if (empty($cart_ids)) {
      return new JsonResponse(['status' => false, 'message' => 'Aucun cart associé à la commande'], 422);
    }

    $updated_products = [];
    $errors = [];

    // Rollback: for each cart item, increase product stock and record stock movement (in).
    foreach ($cart_ids as $cart_id) {
      $cart = Node::load($cart_id);
      if (!$cart || $cart->bundle() !== 'cart') {
        $errors[] = "Cart $cart_id introuvable";
        continue;
      }

      // Product
      $product_id = NULL;
      if ($cart->hasField('field_product_id')) {
        $product_id = $cart->get('field_product_id')->target_id ?? $cart->get('field_product_id')->value ?? NULL;
      }

      if (!$product_id) {
        $errors[] = "Cart $cart_id: field_product_id manquant";
        continue;
      }

      $product = Node::load((int) $product_id);
      if (!$product || $product->bundle() !== 'product') {
        $errors[] = "Produit $product_id introuvable";
        continue;
      }

      // Quantity
      $quantity = 0;
      if ($cart->hasField('field_quantite')) {
        $quantity = (int) ($cart->get('field_quantite')->value ?? 0);
      }
      if ($quantity <= 0) {
        $errors[] = "Cart $cart_id: quantité invalide";
        continue;
      }

      // Unit price (if available)
      $unit_price = 0;
      if ($cart->hasField('field_prix_unitaire')) {
        $unit_price = (float) ($cart->get('field_prix_unitaire')->value ?? 0);
      }

      // Totals
      $line_total = $unit_price * $quantity;
      if ($cart->hasField('field_total')) {
        $line_total = (float) ($cart->get('field_total')->value ?? $line_total);
      }

      // Do NOT directly update `field_quantite_disponible`.
      // Rollback is implemented by inserting a "stock in" movement node.
      // (Your system is expected to update product stock based on stock movements.)
      $current_stock = 0;
      if ($product->hasField('field_quantite_disponible')) {
        $current_stock = (int) ($product->get('field_quantite_disponible')->value ?? 0);
      }

      $new_stock = $current_stock + $quantity;
      $updated_products[] = [
        'nid' => $product->id(),
        'title' => $product->getTitle(),
        'new_stock' => $new_stock,
      ];

      // Restore per-value attribute stock (couleur, taille…) when set.
      if ($cart->hasField('field_attributs') && !$cart->get('field_attributs')->isEmpty()) {
        $cart_selection = json_decode((string) $cart->get('field_attributs')->value, TRUE);
        if (is_array($cart_selection) && $cart_selection) {
          $this->adjustAttributeStock((int) $product->id(), $cart_selection, $quantity, (int) $user->id());
        }
      }

      // Record stock movement (IN)
      $stock_node = Node::create([
        'type' => 'stock',
        'title' => 'Entrée - Annulation vente locale - ' . $product->getTitle(),
        'uid' => $user->id(),
      ]);

      if ($stock_node->hasField('field_type')) {
        $stock_node->set('field_type', 'in');
      }
      if ($stock_node->hasField('field_product_id')) {
        $stock_node->set('field_product_id', $product->id());
      }
      if ($stock_node->hasField('field_quantite')) {
        $stock_node->set('field_quantite', $quantity);
      }
      if ($stock_node->hasField('field_prix_de_vente')) {
        $stock_node->set('field_prix_de_vente', $unit_price);
      }
      if ($stock_node->hasField('field_total_price')) {
        $stock_node->set('field_total_price', $line_total);
      }
      if ($stock_node->hasField('field_date_entree')) {
        $stock_node->set('field_date_entree', date('Y-m-d'));
      }
      if ($stock_node->hasField('field_raison')) {
        $stock_node->set('field_raison', 'Annulation vente locale');
      }

      $this->saveNodeRevision(
        $stock_node,
        'API order_local : mouvement stock entrée (annulation) — « ' . $product->getTitle() . ' » (qté ' . $quantity . ')',
        (int) $user->id(),
      );
    }

    if (!empty($errors)) {
      // We still cancel the order if we rolled back what we could,
      // but return 422 to surface issues.
      foreach ($errors as $e) {
        \Drupal::logger('mz_eroso_v2')->warning('Cancel order rollback issue: @msg', ['@msg' => $e]);
      }
    }

    // Mark order as cancelled.
    if ($order->hasField('field_status_commande')) {
      $order->set('field_status_commande', 'annuler');
    }
    if ($order->hasField('field_status_local')) {
      $order->set('field_status_local', 'annuler');
    }
    if ($order->hasField('field_etat_commande')) {
      $order->set('field_etat_commande', '');
    }
    $this->saveNodeRevision(
      $order,
      'API order_local : annulation commande #' . $order->id(),
      (int) $user->id(),
    );

    if (!empty($errors)) {
      return new JsonResponse([
        'status' => false,
        'message' => 'Commande annulée avec des erreurs de rollback',
        'errors' => $errors,
        'order_id' => $order->id(),
        'updated_products' => $updated_products,
      ], 422);
    }

    return new JsonResponse([
      'status' => true,
      'message' => 'Commande annulée avec succès',
      'order_id' => $order->id(),
      'updated_products' => $updated_products,
    ]);
  }

  /**
   * Supprime définitivement une commande (administrateur uniquement).
   *
   * Body : { "space": "boutique"|"commande", "nid": 123, "restore_stock"?: bool }.
   * Boutique : si le stock était sorti (statut ni annulé ni demande web), il est
   * remis (mouvement « in » + stock par attribut). Supprime aussi les lignes
   * panier, les lignes de caisse liées et retire la commande des livraisons.
   */
  public function deleteOrder(Request $request) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => FALSE, 'message' => 'POST required'], 405);
    }
    $body = json_decode((string) $request->getContent(), TRUE) ?: [];
    $user = $this->authenticateRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Token invalide ou session expirée'], 401);
    }
    if (!in_array('administrator', $user->getRoles(), TRUE)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Suppression réservée aux administrateurs.'], 403);
    }

    $bundles = ['boutique' => 'order_local', 'commande' => 'order_commande'];
    $space = (string) ($body['space'] ?? '');
    $nid = (int) ($body['nid'] ?? 0);
    $order = $nid > 0 ? Node::load($nid) : NULL;
    if (!isset($bundles[$space]) || !$order || $order->bundle() !== $bundles[$space]) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable.'], 404);
    }

    $transaction = \Drupal::database()->startTransaction();
    try {
      $result = $this->deleteOrderNode($order, $space, $user, ($body['restore_stock'] ?? TRUE) === TRUE);
      unset($transaction);
      return new JsonResponse([
        'status' => TRUE,
        'message' => 'Commande supprimée.',
        'restored' => $result['restored'],
        'caisse_deleted' => $result['caisse_deleted'],
        'kept_carts' => $result['kept_carts'],
      ]);
    }
    catch (\Throwable $e) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      \Drupal::logger('mz_eroso_v2')->error('Delete order error: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => 'Erreur serveur: ' . $e->getMessage()], 500);
    }
  }

  /**
   * POST /api/v2/order/check-similar
   *
   * Avant d'enregistrer une commande : commandes semblables des dernières 48 h,
   * dans les deux espaces. Corps : {space, items[], client?, client_nid?, notes?}.
   * Lecture seule.
   */
  public function checkSimilarOrders(Request $request) {
    $body = json_decode((string) $request->getContent(), TRUE) ?: [];
    if (!$this->authenticateRequest($request, $body)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Token invalide ou session expirée'], 401);
    }
    $space = (string) ($body['space'] ?? '');
    if (!in_array($space, ['boutique', 'commande'], TRUE) || !is_array($body['items'] ?? NULL)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Paramètres invalides'], 422);
    }
    try {
      $client = $space === 'boutique' ? (string) ($body['notes'] ?? '') : (string) ($body['client'] ?? '');
      $matches = (new \Drupal\mz_eroso_v2\DuplicateOrderFinder())
        ->similarTo($space, $body['items'], $client, (int) ($body['client_nid'] ?? 0));
      return new JsonResponse(['status' => TRUE, 'matches' => $matches]);
    }
    catch (\Throwable $e) {
      \Drupal::logger('mz_eroso_v2')->error('check-similar: @m', ['@m' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'matches' => [], 'message' => $e->getMessage()], 500);
    }
  }

  /**
   * Supprime une commande (boutique / sur commande) et ses données liées.
   *
   * Partagé par l'API /api/v2/order/delete et la page de confirmation admin.
   * - boutique non annulée : stock (et stock des attributs) remis ;
   * - lignes de caisse liées supprimées ;
   * - commande retirée des livraisons ;
   * - lignes panier supprimées, SAUF celles encore utilisées par une autre
   *   commande (ni supprimées ni remises en stock).
   *
   * @return array
   *   ['restored' => string[], 'caisse_deleted' => int, 'kept_carts' => int[]]
   */
  public function deleteOrderNode(Node $order, string $space, AccountInterface $user, bool $restore_stock = TRUE): array {
    $nid = (int) $order->id();
    $node_storage = $this->entityTypeManager()->getStorage('node');
    $uid = (int) $user->id();
    $restored = [];

    $cart_ids = [];
    if ($order->hasField('field_carts')) {
      foreach ($order->get('field_carts')->getValue() as $item) {
        $id = $item['target_id'] ?? $item['value'] ?? NULL;
        if ($id) {
          $cart_ids[] = (int) $id;
        }
      }
    }
    // Lignes partagées avec une autre commande : on n'y touche pas.
    $kept_carts = [];
    if ($cart_ids) {
      $kept_carts = array_map('intval', \Drupal::database()->select('node__field_carts', 'oc')
        ->fields('oc', ['field_carts_target_id'])
        ->condition('oc.field_carts_target_id', $cart_ids, 'IN')
        ->condition('oc.entity_id', $nid, '<>')
        ->condition('oc.deleted', 0)
        ->distinct()
        ->execute()
        ->fetchCol());
    }
    $own_ids = array_values(array_diff($cart_ids, $kept_carts));
    $carts = $own_ids ? $node_storage->loadMultiple($own_ids) : [];

    // Boutique : remettre le stock sorti.
    $status = $order->hasField('field_status_local') ? (string) ($order->get('field_status_local')->value ?? '') : '';
    if ($restore_stock && $space === 'boutique' && !in_array($status, ['annuler', 'annule', 'demande_web'], TRUE)) {
      foreach ($carts as $cart) {
        if ($cart->bundle() !== 'cart') {
          continue;
        }
        $product_id = (int) ($cart->get('field_product_id')->target_id ?? $cart->get('field_product_id')->value ?? 0);
        $quantity = (int) ($cart->get('field_quantite')->value ?? 0);
        $product = $product_id ? Node::load($product_id) : NULL;
        if (!$product || $product->bundle() !== 'product' || $quantity <= 0) {
          continue;
        }
        $unit_price = $cart->hasField('field_prix_unitaire') ? (float) ($cart->get('field_prix_unitaire')->value ?? 0) : 0.0;
        $stock_node = Node::create([
          'type' => 'stock',
          'title' => 'Entrée - Suppression vente locale #' . $order->id() . ' - ' . $product->getTitle(),
          'uid' => $uid,
        ]);
        $values = [
          'field_type' => 'in',
          'field_product_id' => $product->id(),
          'field_quantite' => $quantity,
          'field_prix_de_vente' => $unit_price,
          'field_total_price' => $unit_price * $quantity,
          'field_date_entree' => date('Y-m-d'),
          'field_raison' => 'Suppression vente locale #' . $order->id(),
        ];
        foreach ($values as $field => $value) {
          if ($stock_node->hasField($field)) {
            $stock_node->set($field, $value);
          }
        }
        $this->saveNodeRevision($stock_node, 'API order_local : stock remis (suppression commande #' . $order->id() . ')', $uid);

        if ($cart->hasField('field_attributs') && !$cart->get('field_attributs')->isEmpty()) {
          $selection = json_decode((string) $cart->get('field_attributs')->value, TRUE);
          if (is_array($selection) && $selection) {
            $this->adjustAttributeStock((int) $product->id(), $selection, $quantity, $uid);
          }
        }
        $restored[] = $product->getTitle() . ' +' . $quantity;
      }
    }

    // Lignes de caisse liées.
    $caisse_deleted = 0;
    if ($this->entityTypeManager()->getStorage('node_type')->load('caisse')) {
      $caisse_ids = \Drupal::entityQuery('node')->accessCheck(FALSE)
        ->condition('type', 'caisse')
        ->condition('field_caisse_commande', $order->id())
        ->execute();
      if ($caisse_ids) {
        $node_storage->delete($node_storage->loadMultiple($caisse_ids));
        $caisse_deleted = count($caisse_ids);
      }
    }

    // Retirer la commande des livraisons.
    if ($this->entityTypeManager()->getStorage('node_type')->load('livraison')) {
      $liv_ids = \Drupal::entityQuery('node')->accessCheck(FALSE)
        ->condition('type', 'livraison')
        ->condition('field_livraison_orders', $order->id())
        ->execute();
      foreach ($node_storage->loadMultiple($liv_ids) as $liv) {
        $keep = array_values(array_filter(
          $liv->get('field_livraison_orders')->getValue(),
          static fn ($v) => (int) ($v['target_id'] ?? 0) !== (int) $order->id()
        ));
        $liv->set('field_livraison_orders', $keep);
        $this->saveNodeRevision($liv, 'Commande #' . $order->id() . ' supprimée : retirée de la livraison', $uid);
      }
    }

    $title = $order->label();
    if ($carts) {
      $node_storage->delete($carts);
    }
    $order->delete();
    \Drupal::logger('mz_eroso_v2')->notice('Commande @space #@nid « @title » supprimée par @user. Stock remis : @r', [
      '@space' => $space,
      '@nid' => $nid,
      '@title' => $title,
      '@user' => $user->getAccountName(),
      '@r' => $restored ? implode(', ', $restored) : 'aucun',
    ]);

    return [
      'restored' => $restored,
      'caisse_deleted' => $caisse_deleted,
      'kept_carts' => $kept_carts,
    ];
  }

  /**
   * Reads a product's field_attributs JSON as a list of {name, values, details}.
   */
  private function getProductAttributes(Node $product): array {
    if (!$product->hasField('field_attributs') || $product->get('field_attributs')->isEmpty()) {
      return [];
    }
    $data = json_decode((string) $product->get('field_attributs')->value, TRUE);
    return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
  }

  /**
   * Keeps only attribute name => value pairs that exist on the product.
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
   * Attribute names of the product that were not chosen.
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
   * Stock set on one attribute value, or NULL when not tracked.
   */
  private function findAttributeValueStock(array $attrs, string $name, string $value): ?int {
    foreach ($attrs as $attr) {
      if (trim((string) ($attr['name'] ?? '')) === $name && isset($attr['details'][$value]['stock']) && is_numeric($attr['details'][$value]['stock'])) {
        return (int) $attr['details'][$value]['stock'];
      }
    }
    return NULL;
  }

  /**
   * Adds $delta to the stock of each chosen value that tracks a stock.
   */
  private function adjustAttributeStock(int $product_nid, array $selection, int $delta, int $uid): void {
    $product = $this->entityTypeManager()->getStorage('node')->loadUnchanged($product_nid);
    if (!$product instanceof Node || !$product->hasField('field_attributs')) {
      return;
    }
    $attrs = $this->getProductAttributes($product);
    $changed = [];
    foreach ($attrs as &$attr) {
      $name = trim((string) ($attr['name'] ?? ''));
      if (!isset($selection[$name])) {
        continue;
      }
      $value = (string) $selection[$name];
      if (isset($attr['details'][$value]['stock']) && is_numeric($attr['details'][$value]['stock'])) {
        $attr['details'][$value]['stock'] = max(0, (int) $attr['details'][$value]['stock'] + $delta);
        $changed[] = $name . ' ' . $value . ' → ' . $attr['details'][$value]['stock'];
      }
    }
    unset($attr);
    if (!$changed) {
      return;
    }
    $product->set('field_attributs', json_encode($attrs, JSON_UNESCAPED_UNICODE));
    $this->saveNodeRevision(
      $product,
      'API caisse locale : stock attributs ' . implode(', ', $changed),
      $uid,
    );
  }

  /**
   * Save order_commande with cart_commande lines (product_commande).
   *
   * Pas de mouvement de stock ni de nœud stock : la vente sur commande ne décrémente pas
   * field_quantite_disponible (product_commande peut ne pas exposer ce champ).
   */
  public function saveOrderCommande(Request $request) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => false, 'message' => 'POST required'], 405);
    }

    $content = $request->getContent();
    $body = json_decode($content, TRUE);

    if (empty($body) || empty($body['items'])) {
      return new JsonResponse(['status' => false, 'message' => 'Données manquantes: items requis'], 400);
    }

    $user = $this->authenticateRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => false, 'message' => 'Token invalide ou session expirée'], 401);
    }

    $items = $body['items'];
    $notes = isset($body['notes']) ? trim((string) $body['notes']) : '';
    $client = isset($body['client']) ? trim((string) $body['client']) : '';
    $client_nid = isset($body['client_nid']) ? (int) $body['client_nid'] : 0;
    // Caisse sur commande : seuls draft et avance_payer depuis l’app (voir CaisseCommandePage.vue).
    $allowed_status_commande = ['draft', 'avance_payer'];
    $status_commande = isset($body['field_status_commande']) ? trim((string) $body['field_status_commande']) : 'draft';
    if (!in_array($status_commande, $allowed_status_commande, TRUE)) {
      $status_commande = 'draft';
    }

    $validation_errors = [];
    $products_to_update = [];

    foreach ($items as $index => $item) {
      $product_nid = $item['product_nid'] ?? NULL;
      $quantity = (int) ($item['quantity'] ?? 0);

      if (!$product_nid || $quantity <= 0) {
        $validation_errors[] = "Item #$index: product_nid et quantity requis";
        continue;
      }

      $product = Node::load($product_nid);
      if (!$product || $product->bundle() !== 'product_commande') {
        $validation_errors[] = "Item #$index: Produit sur commande $product_nid introuvable";
        continue;
      }

      $selection = $this->normalizeAttributeSelection($item['attributes'] ?? [], $product);
      $missing = $this->missingAttributeNames($product, $selection);
      if ($missing) {
        $validation_errors[] = 'Choisir ' . implode(', ', $missing) . ' pour ' . $product->getTitle();
        continue;
      }

      // Pas de stock / pas de field_quantite_disponible pour la vente sur commande.
      $products_to_update[] = [
        'product' => $product,
        'quantity' => $quantity,
        'prix_unitaire' => $item['prix_unitaire'] ?? 0,
        'attributes' => $selection,
      ];
    }

    // Montant avance (optionnel) : 0 ≤ avance ≤ total de la commande.
    $avance = isset($body['avance']) && is_numeric($body['avance']) ? (float) $body['avance'] : 0.0;
    $expected_total = 0.0;
    foreach ($products_to_update as $entry) {
      $expected_total += (float) $entry['prix_unitaire'] * $entry['quantity'];
    }
    if ($avance < 0) {
      $validation_errors[] = "L'avance ne peut pas être négative";
    }
    elseif ($avance > $expected_total + 0.01) {
      $validation_errors[] = "L'avance (" . $avance . ' Ar) dépasse le total (' . $expected_total . ' Ar)';
    }

    if (!empty($validation_errors)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Erreur de validation',
        'errors' => $validation_errors,
      ], 422);
    }

    $cart_ids = [];
    $total = 0;

    try {
      foreach ($products_to_update as $entry) {
        $product = $entry['product'];
        $quantity = $entry['quantity'];
        $prix_unitaire = (float) $entry['prix_unitaire'];
        $line_total = $prix_unitaire * $quantity;
        $total += $line_total;

        $selection = $entry['attributes'] ?? [];
        $selection_label = $selection ? ' (' . implode(', ', array_values($selection)) . ')' : '';

        $cart = Node::create([
          'type' => 'cart_commande',
          'title' => $product->getTitle() . $selection_label . ' x' . $quantity,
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
          'API caisse sur commande : création cart_commande « ' . $product->getTitle() . ' » (qté ' . $quantity . ')',
          (int) $user->id(),
        );
        $cart_ids[] = $cart->id();
      }

      // Titre sans nom / tél. client (référence field_client + field_info pour l’identité).
      $order_title = 'Vente sur commande - ' . date('d/m/Y H:i');
      if (function_exists('mb_substr')) {
        $order_title = mb_substr($order_title, 0, 255);
      }
      else {
        $order_title = substr($order_title, 0, 255);
      }

      $info_lines = [];
      if ($client !== '') {
        $info_lines[] = 'Client : ' . $client;
      }
      if ($notes !== '') {
        $info_lines[] = $notes;
      }
      $field_info_combined = implode("\n\n", $info_lines);

      $order = Node::create([
        'type' => 'order_commande',
        'title' => $order_title,
        'uid' => $user->id(),
      ]);

      if ($order->hasField('field_date')) {
        $order->set('field_date', date('Y-m-d'));
      }
      if ($order->hasField('field_carts') && !empty($cart_ids)) {
        $order->set('field_carts', $cart_ids);
      }
      if ($order->hasField('field_total')) {
        $order->set('field_total', $total);
      }
      if ($order->hasField('field_info')) {
        $order->set('field_info', $field_info_combined);
      }
      if ($avance > 0 && $order->hasField('field_avance')) {
        $order->set('field_avance', $avance);
      }
      if ($order->hasField('field_status_commande')) {
        $order->set('field_status_commande', $status_commande);
      }
      if ($order->hasField('field_etat_commande')) {
        $order->set('field_etat_commande', '');
      }
      if ($client_nid > 0 && $order->hasField('field_client')) {
        $client_node = Node::load($client_nid);
        if ($client_node && $client_node->bundle() === 'client') {
          $order->set('field_client', $client_nid);
        }
      }

      $this->saveNodeRevision(
        $order,
        'API caisse sur commande : création order_commande (statut « ' . $status_commande . ' », total ' . $total . ' Ar)',
        (int) $user->id(),
      );
      if ($avance > 0) {
        CaisseController::recordEntry($order, $avance, 'avance', $avance, 'Avance à la vente (caisse sur commande)', (int) $user->id());
      }

      return new JsonResponse([
        'status' => TRUE,
        'message' => 'Vente sur commande enregistrée avec succès',
        'order_id' => $order->id(),
        'total' => $total,
        'cart_ids' => $cart_ids,
        'updated_products' => [],
      ]);
    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('Order commande save error: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Erreur serveur: ' . $e->getMessage(),
      ], 500);
    }
  }

  /**
   * Update the unit price of a cart line belonging to an order_local, and
   * recompute the parent order's field_total. Administrator only.
   *
   * Expected POST body:
   * {
   *   "token": "...",
   *   "order_nid": 123,
   *   "cart_nid": 456,
   *   "prix_unitaire": 7500
   * }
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

    $user = $this->authenticateRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    if (!in_array('administrator', $user->getRoles(), TRUE)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Seuls les administrateurs peuvent modifier le prix d’un article.',
      ], 403);
    }

    $prix_unitaire = (float) $body['prix_unitaire'];
    if ($prix_unitaire < 0) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Le prix unitaire doit être positif.',
      ], 422);
    }

    $order = Node::load((int) $body['order_nid']);
    if (!$order || $order->bundle() !== 'order_local') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable'], 404);
    }

    $current_status = $order->hasField('field_status_commande')
      ? (string) ($order->get('field_status_commande')->value ?? '')
      : '';
    if ($current_status === 'annuler') {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Commande annulée : édition impossible.',
      ], 422);
    }

    $cart_nid = (int) $body['cart_nid'];
    $cart = Node::load($cart_nid);
    if (!$cart || $cart->bundle() !== 'cart') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Ligne panier introuvable'], 404);
    }

    // Make sure the cart actually belongs to this order.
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

    $quantity = 0;
    if ($cart->hasField('field_quantite')) {
      $quantity = (int) ($cart->get('field_quantite')->value ?? 0);
    }
    $line_total = $prix_unitaire * $quantity;

    try {
      if ($cart->hasField('field_prix_unitaire')) {
        $cart->set('field_prix_unitaire', $prix_unitaire);
      }
      if ($cart->hasField('field_total')) {
        $cart->set('field_total', $line_total);
      }
      $this->saveNodeRevision(
        $cart,
        'API order_local : mise à jour prix unitaire ligne panier #' . $cart_nid . ' → ' . $prix_unitaire . ' Ar',
        (int) $user->id(),
      );

      // Recompute the order total from all its carts.
      $order_total = 0.0;
      foreach ($cart_ids as $cid) {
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
      if ($order->hasField('field_total')) {
        $order->set('field_total', $order_total);
        $this->saveNodeRevision(
          $order,
          'API order_local : recalcul total commande #' . $order->id() . ' → ' . $order_total . ' Ar',
          (int) $user->id(),
        );
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('Update cart price error: @msg', ['@msg' => $e->getMessage()]);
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
      'field_total' => $line_total,
      'quantite' => $quantity,
      'order_total' => $order_total,
    ]);
  }

  /**
   * Update the order_local field_total (admin only).
   *
   * If the order has exactly one cart line, sync that line's unit price and
   * line total so the detail view stays consistent.
   *
   * Expected POST body:
   * {
   *   "token": "...",
   *   "order_nid": 123,
   *   "field_total": 35000
   * }
   */
  public function updateOrderTotal(Request $request) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => FALSE, 'message' => 'POST required'], 405);
    }

    $body = json_decode($request->getContent(), TRUE);
    if (empty($body) || empty($body['order_nid']) || !isset($body['field_total']) || !is_numeric($body['field_total'])) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'order_nid et field_total sont requis',
      ], 400);
    }

    $user = $this->authenticateRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    if (!in_array('administrator', $user->getRoles(), TRUE)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Seuls les administrateurs peuvent modifier le total.',
      ], 403);
    }

    $order_total = (float) $body['field_total'];
    if ($order_total < 0) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Le total doit être positif ou nul.',
      ], 422);
    }

    $order = Node::load((int) $body['order_nid']);
    if (!$order || $order->bundle() !== 'order_local') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable'], 404);
    }

    $current_status = $order->hasField('field_status_commande')
      ? (string) ($order->get('field_status_commande')->value ?? '')
      : '';
    if ($current_status === 'annuler') {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Commande annulée : édition impossible.',
      ], 422);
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

    $synced_cart = NULL;
    try {
      // Single-line sale: keep line unit price / line total aligned with order total.
      if (count($cart_ids) === 1) {
        $cart = Node::load($cart_ids[0]);
        if ($cart && $cart->bundle() === 'cart') {
          $quantity = 1;
          if ($cart->hasField('field_quantite')) {
            $quantity = max(1, (int) ($cart->get('field_quantite')->value ?? 1));
          }
          $unit_price = $quantity > 0 ? ($order_total / $quantity) : $order_total;
          if ($cart->hasField('field_prix_unitaire')) {
            $cart->set('field_prix_unitaire', $unit_price);
          }
          if ($cart->hasField('field_total')) {
            $cart->set('field_total', $order_total);
          }
          $this->saveNodeRevision(
            $cart,
            'API order_local : sync ligne #' . $cart->id() . ' après total commande → ' . $order_total . ' Ar',
            (int) $user->id(),
          );
          $synced_cart = [
            'cart_nid' => (int) $cart->id(),
            'quantite' => $quantity,
            'prix_unitaire' => $unit_price,
            'field_total' => $order_total,
          ];
        }
      }

      if ($order->hasField('field_total')) {
        $order->set('field_total', $order_total);
        $this->saveNodeRevision(
          $order,
          'API order_local : mise à jour total commande #' . $order->id() . ' → ' . $order_total . ' Ar',
          (int) $user->id(),
        );
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('Update order total error: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Erreur serveur: ' . $e->getMessage(),
      ], 500);
    }

    $response = [
      'status' => TRUE,
      'message' => 'Total mis à jour.',
      'order_nid' => (int) $order->id(),
      'order_total' => $order_total,
      'field_total' => $order_total,
    ];
    if ($synced_cart) {
      $response['synced_cart'] = $synced_cart;
    }
    return new JsonResponse($response);
  }

  /**
   * Update the purchase price of a cart line belonging to an order_local.
   * Administrator only. This does not change the order total.
   */
  public function updateCartPurchasePrice(Request $request) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => FALSE, 'message' => 'POST required'], 405);
    }

    $body = json_decode($request->getContent(), TRUE);
    if (empty($body) || empty($body['order_nid']) || empty($body['cart_nid']) || !isset($body['field_price']) || !is_numeric($body['field_price'])) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'order_nid, cart_nid et field_price sont requis',
      ], 400);
    }

    $user = $this->authenticateRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    if (!in_array('administrator', $user->getRoles(), TRUE)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Seuls les administrateurs peuvent modifier le prix d’achat.',
      ], 403);
    }

    $purchase_price = (float) $body['field_price'];
    if (!is_finite($purchase_price) || $purchase_price < 0) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Le prix d’achat doit être positif.',
      ], 422);
    }

    $order = Node::load((int) $body['order_nid']);
    if (!$order || $order->bundle() !== 'order_local') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable'], 404);
    }

    $current_status = $order->hasField('field_status_commande')
      ? (string) ($order->get('field_status_commande')->value ?? '')
      : '';
    if ($current_status === 'annuler') {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Commande annulée : édition impossible.',
      ], 422);
    }

    $cart_nid = (int) $body['cart_nid'];
    $cart = Node::load($cart_nid);
    if (!$cart || $cart->bundle() !== 'cart') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Ligne panier introuvable'], 404);
    }
    if (!$cart->hasField('field_price')) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Champ field_price indisponible'], 422);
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
      if ($candidate instanceof Node && $candidate->bundle() === 'product' && $candidate->hasField('field_price')) {
        $product = $candidate;
      }
    }

    try {
      $cart->set('field_price', $purchase_price);
      $this->saveNodeRevision(
        $cart,
        'API order_local : mise à jour prix d’achat ligne panier #' . $cart_nid . ' → ' . $purchase_price . ' Ar',
        (int) $user->id(),
      );
      if ($product) {
        $product->set('field_price', $purchase_price);
        $this->saveNodeRevision(
          $product,
          'API order_local : prix d’achat product #' . $product->id() . ' → ' . $purchase_price . ' Ar (commande #' . $order->id() . ')',
          (int) $user->id(),
        );
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('Update cart purchase price error: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Erreur serveur: ' . $e->getMessage(),
      ], 500);
    }

    return new JsonResponse([
      'status' => TRUE,
      'message' => 'Prix d’achat mis à jour.',
      'cart_nid' => $cart_nid,
      'order_nid' => (int) $order->id(),
      'product_nid' => $product ? (int) $product->id() : NULL,
      'field_price' => $purchase_price,
    ]);
  }

  /**
   * Update the quantity of a cart line belonging to an order_local.
   * The stock delta is recorded as an in/out movement.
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

    $user = $this->authenticateRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    if (!in_array('administrator', $user->getRoles(), TRUE)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Seuls les administrateurs peuvent modifier la quantité.',
      ], 403);
    }

    $new_quantity = filter_var($body['quantite'], FILTER_VALIDATE_INT);
    if ($new_quantity === FALSE || $new_quantity < 1) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'La quantité doit être un entier positif.',
      ], 422);
    }

    foreach (['prix_unitaire', 'field_price'] as $price_field) {
      if (array_key_exists($price_field, $body)
        && (!is_numeric($body[$price_field]) || !is_finite((float) $body[$price_field]) || (float) $body[$price_field] < 0)) {
        return new JsonResponse([
          'status' => FALSE,
          'message' => 'Les prix doivent être des nombres positifs ou nuls.',
        ], 422);
      }
    }

    $order = Node::load((int) $body['order_nid']);
    $cart_nid = (int) $body['cart_nid'];
    $cart = Node::load($cart_nid);
    if (!$order || $order->bundle() !== 'order_local') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable'], 404);
    }
    if (!$cart || $cart->bundle() !== 'cart') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Ligne panier introuvable'], 404);
    }
    if (array_key_exists('field_price', $body) && !$cart->hasField('field_price')) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Champ field_price indisponible'], 422);
    }

    $status_commande = $order->hasField('field_status_commande')
      ? (string) ($order->get('field_status_commande')->value ?? '')
      : '';
    $status_local = $order->hasField('field_status_local')
      ? (string) ($order->get('field_status_local')->value ?? '')
      : '';
    if ($status_commande === 'annuler' || $status_local === 'annuler') {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Commande annulée : édition impossible.',
      ], 422);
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

    $old_quantity = $cart->hasField('field_quantite')
      ? (int) ($cart->get('field_quantite')->value ?? 0)
      : 0;
    $delta = $new_quantity - $old_quantity;
    $product_id = $cart->hasField('field_product_id')
      ? ($cart->get('field_product_id')->target_id ?? $cart->get('field_product_id')->value ?? NULL)
      : NULL;
    $product = $product_id ? Node::load((int) $product_id) : NULL;
    if (!$product || $product->bundle() !== 'product') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Produit de la ligne introuvable'], 404);
    }

    $unit_price = $cart->hasField('field_prix_unitaire')
      ? (float) ($cart->get('field_prix_unitaire')->value ?? 0)
      : 0.0;
    if ($unit_price <= 0) {
      if ($product->hasField('field_prix_vente') && !$product->get('field_prix_vente')->isEmpty()) {
        $unit_price = (float) $product->get('field_prix_vente')->value;
      }
      elseif ($product->hasField('field_price') && !$product->get('field_price')->isEmpty()) {
        $unit_price = (float) $product->get('field_price')->value;
      }
    }
    if (array_key_exists('prix_unitaire', $body)) {
      $unit_price = (float) $body['prix_unitaire'];
    }

    $current_stock = $product->hasField('field_quantite_disponible')
      ? (int) ($product->get('field_quantite_disponible')->value ?? 0)
      : 0;
    if ($delta > 0 && $current_stock < $delta) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Stock insuffisant pour augmenter la quantité.',
        'stock_disponible' => $current_stock,
        'quantite_supplementaire' => $delta,
      ], 422);
    }

    try {
      if ($delta !== 0) {
        $stock_node = Node::create([
          'type' => 'stock',
          'title' => ($delta > 0 ? 'Sortie' : 'Entrée') . ' - Modification quantité vente locale - ' . $product->getTitle(),
          'uid' => $user->id(),
        ]);
        if ($stock_node->hasField('field_type')) {
          $stock_node->set('field_type', $delta > 0 ? 'out' : 'in');
        }
        if ($stock_node->hasField('field_product_id')) {
          $stock_node->set('field_product_id', $product->id());
        }
        if ($stock_node->hasField('field_quantite')) {
          $stock_node->set('field_quantite', abs($delta));
        }
        if ($stock_node->hasField('field_prix_de_vente')) {
          $stock_node->set('field_prix_de_vente', $unit_price);
        }
        if ($stock_node->hasField('field_total_price')) {
          $stock_node->set('field_total_price', $unit_price * abs($delta));
        }
        if ($stock_node->hasField('field_date_entree')) {
          $stock_node->set('field_date_entree', date('Y-m-d'));
        }
        if ($stock_node->hasField('field_raison')) {
          $stock_node->set('field_raison', 'Modification quantité vente locale');
        }
        $this->saveNodeRevision(
          $stock_node,
          'API order_local : modification quantité ligne #' . $cart_nid . ' (' . $old_quantity . ' → ' . $new_quantity . ')',
          (int) $user->id(),
        );
      }

      $line_total = $unit_price * $new_quantity;
      $cart->set('field_quantite', $new_quantity);
      if ($cart->hasField('field_prix_unitaire')) {
        $cart->set('field_prix_unitaire', $unit_price);
      }
      if (array_key_exists('field_price', $body)) {
        $cart->set('field_price', (float) $body['field_price']);
      }
      if ($cart->hasField('field_total')) {
        $cart->set('field_total', $line_total);
      }
      $this->saveNodeRevision(
        $cart,
        'API order_local : mise à jour article ligne panier #' . $cart_nid,
        (int) $user->id(),
      );

      $order_total = 0.0;
      foreach ($cart_ids as $cid) {
        $line = Node::load($cid);
        if (!$line) {
          continue;
        }
        $line_quantity = $line->hasField('field_quantite')
          ? (int) ($line->get('field_quantite')->value ?? 0)
          : 0;
        $line_price = $line->hasField('field_prix_unitaire')
          ? (float) ($line->get('field_prix_unitaire')->value ?? 0)
          : 0.0;
        if ($line_price <= 0 && ($line->id() !== $cart_nid || !array_key_exists('prix_unitaire', $body))) {
          $line_product_id = $line->hasField('field_product_id')
            ? ($line->get('field_product_id')->target_id ?? $line->get('field_product_id')->value ?? NULL)
            : NULL;
          $line_product = $line_product_id ? Node::load((int) $line_product_id) : NULL;
          if ($line_product) {
            if ($line_product->hasField('field_prix_vente') && !$line_product->get('field_prix_vente')->isEmpty()) {
              $line_price = (float) $line_product->get('field_prix_vente')->value;
            }
            elseif ($line_product->hasField('field_price') && !$line_product->get('field_price')->isEmpty()) {
              $line_price = (float) $line_product->get('field_price')->value;
            }
          }
        }
        $line_total_value = $line_price * $line_quantity;
        if ($line->hasField('field_total')) {
          $line->set('field_total', $line_total_value);
          if ($line->id() !== $cart_nid) {
            $line->save();
          }
        }
        $order_total += $line_total_value;
      }
      if ($order->hasField('field_total')) {
        $order->set('field_total', $order_total);
      }
      $this->saveNodeRevision(
        $order,
        'API order_local : recalcul total après modification article #' . $order->id(),
        (int) $user->id(),
      );
    }
    catch (\Exception $e) {
      \Drupal::logger('mz_eroso_v2')->error('Update cart quantity error: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => 'Erreur serveur: ' . $e->getMessage()], 500);
    }

    return new JsonResponse([
      'status' => TRUE,
      'message' => 'Article mis à jour.',
      'cart_nid' => $cart_nid,
      'order_nid' => (int) $order->id(),
      'quantite' => $new_quantity,
      'prix_unitaire' => $unit_price,
      'field_price' => $cart->hasField('field_price') ? (float) ($cart->get('field_price')->value ?? 0) : NULL,
      'field_total' => $line_total,
      'order_total' => $order_total,
      'stock_delta' => $delta,
    ]);
  }

  /**
   * Supprime une ligne panier d'une vente locale et remet le stock.
   *
   * Expected POST body:
   * {
   *   "token": "...",
   *   "order_nid": 123,
   *   "cart_nid": 456
   * }
   */
  public function deleteCartLine(Request $request) {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => FALSE, 'message' => 'POST required'], 405);
    }

    $body = json_decode($request->getContent(), TRUE);
    if (empty($body) || empty($body['order_nid']) || empty($body['cart_nid'])) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'order_nid et cart_nid sont requis',
      ], 400);
    }

    $user = $this->authenticateRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    if (!in_array('administrator', $user->getRoles(), TRUE)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Seuls les administrateurs peuvent supprimer un article.',
      ], 403);
    }

    $order = Node::load((int) $body['order_nid']);
    if (!$order || $order->bundle() !== 'order_local') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable'], 404);
    }

    $status_commande = $order->hasField('field_status_commande')
      ? (string) ($order->get('field_status_commande')->value ?? '')
      : '';
    $status_local = $order->hasField('field_status_local')
      ? (string) ($order->get('field_status_local')->value ?? '')
      : '';
    if ($status_commande === 'annuler' || $status_local === 'annuler') {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Commande annulée : édition impossible.',
      ], 422);
    }

    $cart_nid = (int) $body['cart_nid'];
    $cart = Node::load($cart_nid);
    if (!$cart || $cart->bundle() !== 'cart') {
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
    if (count($cart_ids) < 2) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Impossible de supprimer le dernier article. Annulez la vente si besoin.',
      ], 422);
    }

    $product_id = NULL;
    if ($cart->hasField('field_product_id')) {
      $product_id = $cart->get('field_product_id')->target_id ?? $cart->get('field_product_id')->value ?? NULL;
    }
    $quantity = 0;
    if ($cart->hasField('field_quantite')) {
      $quantity = (int) ($cart->get('field_quantite')->value ?? 0);
    }
    $unit_price = 0.0;
    if ($cart->hasField('field_prix_unitaire')) {
      $unit_price = (float) ($cart->get('field_prix_unitaire')->value ?? 0);
    }
    $line_total = $unit_price * $quantity;
    if ($cart->hasField('field_total') && !$cart->get('field_total')->isEmpty()) {
      $line_total = (float) $cart->get('field_total')->value;
    }

    $restore_stock = ($body['restore_stock'] ?? TRUE) === TRUE && !in_array($status_local, ['annuler', 'annule', 'demande_web'], TRUE);
    $transaction = \Drupal::database()->startTransaction();
    try {
      if ($restore_stock && $product_id && $quantity > 0) {
        $product = Node::load((int) $product_id);
        if ($product && $product->bundle() === 'product') {
          $stock_node = Node::create([
            'type' => 'stock',
            'title' => 'Entrée - Suppression ligne vente locale - ' . $product->getTitle(),
            'uid' => $user->id(),
          ]);
          if ($stock_node->hasField('field_type')) {
            $stock_node->set('field_type', 'in');
          }
          if ($stock_node->hasField('field_product_id')) {
            $stock_node->set('field_product_id', $product->id());
          }
          if ($stock_node->hasField('field_quantite')) {
            $stock_node->set('field_quantite', $quantity);
          }
          if ($stock_node->hasField('field_prix_de_vente')) {
            $stock_node->set('field_prix_de_vente', $unit_price);
          }
          if ($stock_node->hasField('field_total_price')) {
            $stock_node->set('field_total_price', $line_total);
          }
          if ($stock_node->hasField('field_date_entree')) {
            $stock_node->set('field_date_entree', date('Y-m-d'));
          }
          if ($stock_node->hasField('field_raison')) {
            $stock_node->set('field_raison', 'Suppression ligne vente locale');
          }
          $this->saveNodeRevision(
            $stock_node,
            'API order_local : entrée stock (suppression ligne) — « ' . $product->getTitle() . ' » (qté ' . $quantity . ')',
            (int) $user->id(),
          );
          if ($cart->hasField('field_attributs') && !$cart->get('field_attributs')->isEmpty()) {
            $selection = json_decode((string) $cart->get('field_attributs')->value, TRUE);
            if (is_array($selection) && $selection) {
              $this->adjustAttributeStock((int) $product->id(), $selection, $quantity, (int) $user->id());
            }
          }
        }
      }

      $remaining_cart_ids = array_values(array_filter(
        $cart_ids,
        static fn ($id) => (int) $id !== $cart_nid
      ));
      if ($order->hasField('field_carts')) {
        $order->set('field_carts', $remaining_cart_ids);
      }

      $order_total = 0.0;
      foreach ($remaining_cart_ids as $cid) {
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
      if ($order->hasField('field_total')) {
        $order->set('field_total', $order_total);
      }
      $this->saveNodeRevision(
        $order,
        'API order_local : suppression ligne panier #' . $cart_nid . ' — total ' . $order_total . ' Ar',
        (int) $user->id(),
      );

      $cart->delete();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      \Drupal::logger('mz_eroso_v2')->error('Delete cart line error: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'Erreur serveur: ' . $e->getMessage(),
      ], 500);
    }
    unset($transaction);

    return new JsonResponse([
      'status' => TRUE,
      'message' => 'Article supprimé.',
      'cart_nid' => $cart_nid,
      'order_nid' => (int) $order->id(),
      'order_total' => $order_total,
      'remaining_carts' => $remaining_cart_ids,
    ]);
  }

}
