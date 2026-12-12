<?php

namespace Drupal\mz_eroso_v2\Controller\ApiV3;

use Drupal\mz_eroso_v2\Controller\CaisseController;
use Drupal\mz_eroso_v2\Controller\OrderCommandeApiController;
use Drupal\mz_eroso_v2\Controller\OrderLocalController;
use Drupal\mz_eroso_v2\DuplicateOrderFinder;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * API v3 — commandes boutique (order_local) et sur commande (order_commande).
 *
 * {space} = boutique | commande.
 *
 * GET    /api/v3/orders?space=&status=&client=&q=&date_from=&date_to=&page=&limit=
 * GET    /api/v3/orders/{space}/{nid}
 * POST   /api/v3/orders/{space}?check_similar=1
 * PATCH  /api/v3/orders/{space}/{nid}
 * POST   /api/v3/orders/{space}/{nid}/status
 * POST   /api/v3/orders/{space}/{nid}/avance
 * POST   /api/v3/orders/{space}/{nid}/lines
 * PATCH  /api/v3/orders/{space}/{nid}/lines/{cart_nid}
 * DELETE /api/v3/orders/{space}/{nid}/lines/{cart_nid}
 * DELETE /api/v3/orders/{space}/{nid}                 (administrateur)
 *
 * Création, statut, avance et lignes passent par les endpoints existants
 * (stock, attributs, règles d'avance, caisse, journal des révisions).
 */
class OrdersApiController extends ApiV3Base {

  public const STATUSES = [
    'boutique' => ['demande_web', 'sortie', 'avance_payer', 'envoi_livreur', 'livre_np', 'livre_p', 'annuler'],
    'commande' => ['demande_web', 'draft', 'avance_payer', 'process_achat', 'transport_vers_mada', 'recue_a_mada', 'en_livraison', 'payer_recue', 'annuler'],
  ];
  private const COMMANDE_ADMIN_STATUSES = ['draft', 'payer_recue'];

  public function index(Request $request): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $space = (string) $request->query->get('space', 'boutique');
    if (!isset(self::SPACES[$space])) {
      return $this->error(400, 'bad_request', 'space doit être boutique ou commande.', ['space' => 'invalide']);
    }
    [$page, $limit] = $this->paging($request);
    $def = self::SPACES[$space];
    $status = (string) $request->query->get('status', '');
    if ($status !== '' && !in_array($status, self::STATUSES[$space], TRUE)) {
      return $this->error(400, 'bad_request', 'Statut inconnu pour cet espace.', ['status' => implode(' | ', self::STATUSES[$space])]);
    }
    $client = trim((string) $request->query->get('client', ''));
    $q = trim((string) $request->query->get('q', ''));
    $from = self::ymd($request->query->get('date_from', ''));
    $to = self::ymd($request->query->get('date_to', ''));
    $storage = $this->entityTypeManager()->getStorage('node');
    $base = function () use ($storage, $def, $space, $status, $client, $q, $from, $to) {
      $query = $storage->getQuery()->accessCheck(FALSE)->condition('type', $def['bundle']);
      if ($status !== '') {
        $query->condition($def['status_field'], $status);
      }
      if ($client !== '') {
        if ($space === 'commande') {
          $query->condition(ctype_digit($client) ? 'field_client' : 'field_client.entity.title', ctype_digit($client) ? (int) $client : $client, ctype_digit($client) ? '=' : 'CONTAINS');
        }
        else {
          $or = $query->orConditionGroup()->condition('field_info', $client, 'CONTAINS')->condition('field_colis_nom', $client, 'CONTAINS');
          $query->condition($or);
        }
      }
      if ($q !== '') {
        $or = $query->orConditionGroup()->condition('title', $q, 'CONTAINS')->condition('field_info', $q, 'CONTAINS');
        if (ctype_digit($q)) {
          $or->condition('nid', (int) $q);
        }
        $query->condition($or);
      }
      if ($from) {
        $query->condition('created', strtotime($from . ' 00:00:00'), '>=');
      }
      if ($to) {
        $query->condition('created', strtotime($to . ' 23:59:59'), '<=');
      }
      return $query;
    };
    $total = (int) $base()->count()->execute();
    $nids = $base()->sort('created', 'DESC')->sort('nid', 'DESC')->range($page * $limit, $limit)->execute();
    $rows = array_map(fn ($n) => $this->orderOut($n, $space), array_values($storage->loadMultiple($nids)));
    return $this->ok($rows, 200, ['page' => $page, 'limit' => $limit, 'total' => $total]);
  }

  public function show(Request $request, string $space, $nid): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $order = $this->loadOrder($space, $nid);
    return $order ? $this->ok($this->orderOut($order, $space, TRUE)) : $this->error(404, 'not_found', 'Commande introuvable.');
  }

  public function store(Request $request, string $space): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    if (!isset(self::SPACES[$space])) {
      return $this->error(404, 'not_found', 'Espace inconnu (boutique ou commande).');
    }
    $body = $this->body($request);
    if (empty($body['items']) || !is_array($body['items'])) {
      return $this->error(422, 'validation', 'Données invalides.', ['items' => 'au moins un article : [{product_nid, quantity, price?, attributes?}]']);
    }
    $items = [];
    $fields = [];
    foreach (array_values($body['items']) as $i => $item) {
      $pid = (int) ($item['product_nid'] ?? $item['product_id'] ?? 0);
      $qty = $item['quantity'] ?? $item['quantite'] ?? NULL;
      $product = $pid ? Node::load($pid) : NULL;
      if (!$product || $product->bundle() !== self::SPACES[$space]['product']) {
        $fields["items.$i.product_nid"] = 'produit ' . self::SPACES[$space]['product'] . ' introuvable';
        continue;
      }
      if (!is_numeric($qty) || (int) $qty != $qty || (int) $qty < 1) {
        $fields["items.$i.quantity"] = 'entier >= 1';
        continue;
      }
      $price = $item['price'] ?? $item['prix_unitaire'] ?? NULL;
      if ($price !== NULL && (!is_numeric($price) || (float) $price < 0)) {
        $fields["items.$i.price"] = 'nombre >= 0';
        continue;
      }
      $items[] = [
        'product_nid' => $pid,
        'quantity' => (int) $qty,
        // Prix non fourni : le serveur applique le prix de l'attribut choisi ou le prix de vente.
        'prix_unitaire' => $price !== NULL ? (float) $price : NULL,
        'attributes' => is_array($item['attributes'] ?? NULL) ? $item['attributes'] : [],
      ];
    }
    if ($fields) {
      return $this->error(422, 'validation', 'Données invalides.', $fields);
    }
    foreach ($items as &$line) {
      if ($line['prix_unitaire'] === NULL) {
        $line['prix_unitaire'] = $this->defaultPrice(Node::load($line['product_nid']), $line['attributes']);
      }
    }
    unset($line);

    if ($request->query->get('check_similar') && empty($body['force'])) {
      $client = $space === 'boutique' ? (string) ($body['notes'] ?? '') : (string) ($body['client'] ?? '');
      $matches = (new DuplicateOrderFinder())->similarTo($space, $items, $client, (int) ($body['client_nid'] ?? 0));
      if ($matches) {
        return $this->error(409, 'similar_orders', 'Commande(s) semblable(s) des dernières 48 h. Renvoyer avec "force": true pour enregistrer quand même.', [], ['matches' => $matches]);
      }
    }

    $payload = ['items' => $items, 'notes' => (string) ($body['notes'] ?? ''), 'avance' => (float) ($body['avance'] ?? 0)];
    if ($space === 'boutique') {
      $payload['field_status_local'] = (string) ($body['status'] ?? 'sortie');
      [$code, $data] = $this->delegate(OrderLocalController::class, 'saveOrderLocal', $payload, $request);
    }
    else {
      $payload['field_status_commande'] = (string) ($body['status'] ?? 'draft');
      $payload['client'] = (string) ($body['client'] ?? '');
      $payload['client_nid'] = !empty($body['client_nid']) ? (int) $body['client_nid'] : NULL;
      [$code, $data] = $this->delegate(OrderLocalController::class, 'saveOrderCommande', $payload, $request);
    }
    if ($e = $this->delegatedError($code, $data)) {
      return $e;
    }
    $order = $this->loadOrder($space, $data['order_id'] ?? 0);
    if ($order) {
      $this->applyOrderFields($order, $space, $body);
    }
    return $order ? $this->ok($this->orderOut($order, $space, TRUE), 201) : $this->error(500, 'server_error', 'Commande créée mais introuvable.', [], ['response' => $data]);
  }

  public function update(Request $request, string $space, $nid): JsonResponse {
    [$user, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $order = $this->loadOrder($space, $nid);
    if (!$order) {
      return $this->error(404, 'not_found', 'Commande introuvable.');
    }
    $body = $this->body($request);
    if (array_key_exists('total', $body)) {
      if ($space !== 'boutique') {
        return $this->error(422, 'validation', 'Données invalides.', ['total' => 'sur commande : le total est calculé depuis les lignes (PATCH .../lines)']);
      }
      [$code, $data] = $this->delegate(OrderLocalController::class, 'updateOrderTotal', ['order_nid' => (int) $order->id(), 'field_total' => $body['total']], $request);
      if ($e = $this->delegatedError($code, $data)) {
        return $e;
      }
      $order = $this->loadOrder($space, $nid);
    }
    $result = $this->applyOrderFields($order, $space, $body, $user);
    if (is_array($result)) {
      return $this->error(422, 'validation', 'Données invalides.', $result);
    }
    return $this->ok($this->orderOut($this->loadOrder($space, $nid), $space, TRUE));
  }

  public function status(Request $request, string $space, $nid): JsonResponse {
    [$user, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $order = $this->loadOrder($space, $nid);
    if (!$order) {
      return $this->error(404, 'not_found', 'Commande introuvable.');
    }
    $new = (string) ($this->body($request)['status'] ?? '');
    if (!in_array($new, self::STATUSES[$space], TRUE)) {
      return $this->error(422, 'validation', 'Statut inconnu.', ['status' => implode(' | ', self::STATUSES[$space])]);
    }
    if ($space === 'boutique') {
      // Annuler : remet le stock (cancelOrderLocal) ; sinon règles de rôle existantes.
      [$code, $data] = $new === 'annuler'
        ? $this->delegate(OrderLocalController::class, 'cancelOrderLocal', ['nid' => (int) $order->id()], $request)
        : $this->delegate(OrderLocalController::class, 'updateStatusLocal', ['nid' => (int) $order->id(), 'status' => $new], $request);
      if ($e = $this->delegatedError($code, $data)) {
        return $e;
      }
    }
    else {
      if (in_array($new, self::COMMANDE_ADMIN_STATUSES, TRUE) && !$this->isAdmin($user)) {
        return $this->error(403, 'forbidden', "Le statut « $new » est réservé aux administrateurs.");
      }
      $old = (string) ($order->get('field_status_commande')->value ?? '');
      if ($old === $new) {
        return $this->error(422, 'unchanged', 'La commande a déjà ce statut.');
      }
      $order->set('field_status_commande', $new);
      $this->saveWithLog($order, "statut « $old » → « $new »", $user);
    }
    return $this->ok($this->orderOut($this->loadOrder($space, $nid), $space, TRUE));
  }

  public function avance(Request $request, string $space, $nid): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    if (!$this->loadOrder($space, $nid)) {
      return $this->error(404, 'not_found', 'Commande introuvable.');
    }
    $body = $this->body($request);
    [$code, $data] = $this->delegate(CaisseController::class, 'setAvance', [
      'space' => $space,
      'nid' => (int) $nid,
      'avance' => $body['avance'] ?? NULL,
      'note' => (string) ($body['note'] ?? ''),
    ], $request);
    if ($e = $this->delegatedError($code, $data)) {
      return $e;
    }
    return $this->ok($this->orderOut($this->loadOrder($space, $nid), $space, TRUE) + ['caisse_nid' => $data['caisse_nid'] ?? NULL]);
  }

  public function addLine(Request $request, string $space, $nid): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    if (!$this->loadOrder($space, $nid)) {
      return $this->error(404, 'not_found', 'Commande introuvable.');
    }
    if ($space === 'boutique') {
      return $this->error(501, 'not_implemented', "Ajout d'article à une vente boutique existante non disponible (sortie de stock déjà faite) : créer une nouvelle vente.");
    }
    $body = $this->body($request);
    $payload = [
      'order_nid' => (int) $nid,
      'product_nid' => (int) ($body['product_nid'] ?? 0),
      'quantite' => $body['quantity'] ?? $body['quantite'] ?? 1,
      'attributes' => is_array($body['attributes'] ?? NULL) ? $body['attributes'] : [],
    ];
    if (isset($body['price'])) {
      $payload['prix_unitaire'] = $body['price'];
    }
    [$code, $data] = $this->delegate(OrderCommandeApiController::class, 'addCartLine', $payload, $request);
    if ($e = $this->delegatedError($code, $data)) {
      return $e;
    }
    return $this->ok($this->orderOut($this->loadOrder($space, $nid), $space, TRUE), 201);
  }

  public function updateLine(Request $request, string $space, $nid, $cart_nid): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $order = $this->loadOrder($space, $nid);
    if (!$order) {
      return $this->error(404, 'not_found', 'Commande introuvable.');
    }
    $body = $this->body($request);
    $class = $space === 'boutique' ? OrderLocalController::class : OrderCommandeApiController::class;
    $base = ['order_nid' => (int) $nid, 'cart_nid' => (int) $cart_nid];
    if (!isset($body['quantity']) && !isset($body['price']) && !isset($body['prix_achat'])) {
      return $this->error(422, 'validation', 'Rien à modifier.', ['quantity' => 'et/ou price, prix_achat (sur commande)']);
    }
    if (isset($body['quantity'])) {
      $payload = $base + ['quantite' => $body['quantity']];
      if ($space === 'boutique' && isset($body['price'])) {
        $payload['prix_unitaire'] = $body['price'];
      }
      [$code, $data] = $this->delegate($class, 'updateCartQuantity', $payload, $request);
      if ($e = $this->delegatedError($code, $data)) {
        return $e;
      }
    }
    $price_left = isset($body['price']) && !($space === 'boutique' && isset($body['quantity']));
    if ($price_left || ($space === 'commande' && isset($body['prix_achat']))) {
      $payload = $base;
      if (isset($body['price'])) {
        $payload['prix_unitaire'] = $body['price'];
      }
      else {
        // prix_achat seul : l'endpoint existant exige aussi le prix de vente actuel.
        $cart = Node::load((int) $cart_nid);
        $qty = $cart ? max(1, (float) ($this->val($cart, 'field_quantite') ?? 1)) : 1;
        $payload['prix_unitaire'] = $cart ? round((float) ($this->val($cart, 'field_total') ?? 0) / $qty, 2) : 0;
      }
      if ($space === 'commande' && isset($body['prix_achat'])) {
        $payload['prix_achat'] = $body['prix_achat'];
      }
      [$code, $data] = $this->delegate($class, 'updateCartPrice', $payload, $request);
      if ($e = $this->delegatedError($code, $data)) {
        return $e;
      }
    }
    return $this->ok($this->orderOut($this->loadOrder($space, $nid), $space, TRUE));
  }

  public function deleteLine(Request $request, string $space, $nid, $cart_nid): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    if (!$this->loadOrder($space, $nid)) {
      return $this->error(404, 'not_found', 'Commande introuvable.');
    }
    $class = $space === 'boutique' ? OrderLocalController::class : OrderCommandeApiController::class;
    [$code, $data] = $this->delegate($class, 'deleteCartLine', ['order_nid' => (int) $nid, 'cart_nid' => (int) $cart_nid], $request);
    if ($e = $this->delegatedError($code, $data)) {
      return $e;
    }
    return $this->ok($this->orderOut($this->loadOrder($space, $nid), $space, TRUE));
  }

  public function destroy(Request $request, string $space, $nid): JsonResponse {
    [$user, $err] = $this->guard($request, TRUE);
    if ($err) {
      return $err;
    }
    $order = $this->loadOrder($space, $nid);
    if (!$order) {
      return $this->error(404, 'not_found', 'Commande introuvable.');
    }
    try {
      $controller = OrderLocalController::create(\Drupal::getContainer());
      $result = $controller->deleteOrderNode($order, $space, $user);
    }
    catch (\Throwable $e) {
      return $this->error(500, 'server_error', $e->getMessage());
    }
    return $this->ok(['deleted' => (int) $nid] + $result);
  }

  /**
   * Champs simples d'une commande (PATCH et fin de création).
   *
   * @return array|bool
   *   Erreurs par champ, sinon TRUE.
   */
  private function applyOrderFields(NodeInterface $order, string $space, array $body, $user = NULL) {
    $errors = [];
    $changes = [];
    $map = ['notes' => 'field_info', 'colis_nom' => 'field_colis_nom', 'colis_contact' => 'field_colis_contact', 'colis_adresse' => 'field_colis_adresse'];
    foreach ($map as $key => $field) {
      // « notes » est déjà enregistré à la création.
      if (array_key_exists($key, $body) && $order->hasField($field) && !($key === 'notes' && $user === NULL)) {
        $order->set($field, trim((string) $body[$key]));
        $changes[] = $key;
      }
    }
    if (array_key_exists('frais_livraison', $body) && $order->hasField('field_frais_livraison')) {
      if (!is_numeric($body['frais_livraison']) || (int) $body['frais_livraison'] < 0) {
        $errors['frais_livraison'] = 'entier >= 0';
      }
      else {
        $order->set('field_frais_livraison', (int) $body['frais_livraison']);
        $changes[] = 'frais de livraison';
      }
    }
    if (array_key_exists('date_paiement', $body) && $order->hasField('field_date_paiement')) {
      $date = $body['date_paiement'] === NULL || $body['date_paiement'] === '' ? '' : self::ymd($body['date_paiement']);
      if ($date === NULL) {
        $errors['date_paiement'] = 'date AAAA-MM-JJ ou null';
      }
      else {
        $order->set('field_date_paiement', $date ?: NULL);
        $changes[] = 'date de paiement';
      }
    }
    if (array_key_exists('client_nid', $body) && $space === 'commande' && $user !== NULL) {
      $client = $body['client_nid'] ? Node::load((int) $body['client_nid']) : NULL;
      if ($body['client_nid'] && (!$client || $client->bundle() !== 'client')) {
        $errors['client_nid'] = 'client introuvable';
      }
      else {
        $order->set('field_client', $client ? (int) $client->id() : NULL);
        $changes[] = 'client';
      }
    }
    if ($errors) {
      return $errors;
    }
    if ($changes) {
      $who = $user ?: \Drupal::currentUser();
      \Drupal::service('mz_eroso_v2.node_revision')->save($order, 'API v3 : ' . implode(', ', $changes), (int) $who->id());
    }
    return TRUE;
  }

  /**
   * Prix par défaut d'un article : prix de l'attribut choisi, sinon prix de vente.
   */
  private function defaultPrice(NodeInterface $product, array $selection): float {
    $attrs = json_decode((string) ($this->val($product, 'field_attributs') ?? ''), TRUE);
    foreach ((array) $attrs as $a) {
      $chosen = $selection[$a['name'] ?? ''] ?? NULL;
      $price = $chosen !== NULL ? ($a['details'][$chosen]['price'] ?? NULL) : NULL;
      if (is_numeric($price) && (float) $price > 0) {
        return (float) $price;
      }
    }
    return (float) ($this->val($product, 'field_prix_vente') ?? 0);
  }

  private function loadOrder(string $space, $nid): ?NodeInterface {
    if (!isset(self::SPACES[$space]) || !ctype_digit((string) $nid)) {
      return NULL;
    }
    $storage = $this->entityTypeManager()->getStorage('node');
    $storage->resetCache([(int) $nid]);
    $node = $storage->load((int) $nid);
    return ($node && $node->bundle() === self::SPACES[$space]['bundle']) ? $node : NULL;
  }

  /**
   * Représentation JSON d'une commande.
   */
  private function orderOut(NodeInterface $o, string $space, bool $full = FALSE): array {
    $total = (float) ($this->val($o, 'field_total') ?? 0);
    $avance = (float) ($this->val($o, 'field_avance') ?? 0);
    $client = ($space === 'commande' && $o->hasField('field_client')) ? $o->get('field_client')->entity : NULL;
    $out = [
      'nid' => (int) $o->id(),
      'space' => $space,
      'title' => $o->label(),
      'status' => $this->val($o, self::SPACES[$space]['status_field']),
      'total' => $total,
      'avance' => $avance,
      'reste' => max(0, round($total - $avance, 2)),
      'client' => $client ? ['nid' => (int) $client->id(), 'name' => $client->label(), 'phone' => (string) ($this->val($client, 'field_phone') ?? '')] : NULL,
      'notes' => (string) ($this->val($o, 'field_info') ?? ''),
      'lines_count' => $o->hasField('field_carts') ? $o->get('field_carts')->count() : 0,
      'created' => (int) $o->getCreatedTime(),
      'changed' => (int) $o->getChangedTime(),
    ];
    if (!$full) {
      return $out;
    }
    $out['colis'] = [
      'nom' => (string) ($this->val($o, 'field_colis_nom') ?? ''),
      'contact' => (string) ($this->val($o, 'field_colis_contact') ?? ''),
      'adresse' => (string) ($this->val($o, 'field_colis_adresse') ?? ''),
    ];
    $out['frais_livraison'] = (int) ($this->val($o, 'field_frais_livraison') ?? 0);
    $out['date_paiement'] = $this->val($o, 'field_date_paiement');
    $out['lines'] = [];
    foreach ($o->get('field_carts')->referencedEntities() as $cart) {
      $product = $cart->hasField('field_product_id') ? $cart->get('field_product_id')->entity : NULL;
      $attrs = json_decode((string) ($this->val($cart, 'field_attributs') ?? ''), TRUE);
      $line = [
        'cart_nid' => (int) $cart->id(),
        'product' => $product ? ['nid' => (int) $product->id(), 'type' => $product->bundle(), 'title' => $product->label()] : NULL,
        'title' => $cart->label(),
        'quantity' => (float) ($this->val($cart, 'field_quantite') ?? 0),
        'price' => (float) ($this->val($cart, 'field_total') ?? 0) / max(1, (float) ($this->val($cart, 'field_quantite') ?? 1)),
        'total' => (float) ($this->val($cart, 'field_total') ?? 0),
        'attributes' => is_array($attrs) ? $attrs : (object) [],
        'created' => (int) $cart->getCreatedTime(),
      ];
      if ($space === 'commande') {
        // Prix d'achat : porté par le produit sur commande (field_price), pas par la ligne.
        $line['prix_achat'] = ($product && $this->val($product, 'field_price') !== NULL) ? (float) $this->val($product, 'field_price') : NULL;
        $line['status'] = $this->val($cart, 'field_status_cart_commande');
      }
      $out['lines'][] = $line;
    }
    $storage = $this->entityTypeManager()->getStorage('node');
    $out['livraisons'] = [];
    if ($this->entityTypeManager()->getStorage('node_type')->load('livraison')) {
      $ids = \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'livraison')->condition('field_livraison_orders', (int) $o->id())->sort('created', 'DESC')->execute();
      foreach ($storage->loadMultiple($ids) as $l) {
        $out['livraisons'][] = [
          'nid' => (int) $l->id(),
          'livreur' => (string) ($this->val($l, 'field_livreur_nom') ?? ''),
          'date_livraison' => $this->val($l, 'field_date_livraison') ?? date('Y-m-d', (int) $l->getCreatedTime()),
        ];
      }
    }
    $out['caisse'] = [];
    if ($this->entityTypeManager()->getStorage('node_type')->load('caisse')) {
      $ids = \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'caisse')->condition('field_caisse_commande', (int) $o->id())->sort('created', 'ASC')->execute();
      foreach ($storage->loadMultiple($ids) as $c) {
        $out['caisse'][] = [
          'nid' => (int) $c->id(),
          'type' => $this->val($c, 'field_caisse_type'),
          'montant' => (float) ($this->val($c, 'field_caisse_montant') ?? 0),
          'avance_total' => (float) ($this->val($c, 'field_caisse_avance_total') ?? 0),
          'status' => $this->val($c, 'field_caisse_status'),
          'created' => (int) $c->getCreatedTime(),
        ];
      }
    }
    return $out;
  }

}
