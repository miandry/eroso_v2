<?php

namespace Drupal\mz_eroso_v2\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Journal de caisse : chaque avance payée ou modifiée sur une commande
 * (boutique order_local / sur commande order_commande) crée un nœud « caisse ».
 */
class CaisseController extends ControllerBase {

  private const SPACES = [
    'boutique' => [
      'bundle' => 'order_local',
      'status_field' => 'field_status_local',
      'paid_status' => 'livre_p',
      // Statut passé à « avance_payer » quand une avance est saisie.
      'to_avance_from' => ['sortie'],
    ],
    'commande' => [
      'bundle' => 'order_commande',
      'status_field' => 'field_status_commande',
      'paid_status' => 'payer_recue',
      'to_avance_from' => ['draft'],
    ],
  ];

  /**
   * Statuts d'une ligne de caisse.
   */
  public const STATUSES = [
    'en_confirmation' => 'En cours',
    'payement_recue' => 'Reçue',
    'cancel' => 'Annulée',
  ];

  /**
   * Crée une ligne de caisse. Utilisé aussi par les caisses (OrderLocalController).
   *
   * @param float $montant
   *   Montant encaissé (négatif si l'avance a été diminuée).
   */
  public static function recordEntry(NodeInterface $order, float $montant, string $type, float $avance_total, string $note, int $uid): ?NodeInterface {
    $type_storage = \Drupal::entityTypeManager()->getStorage('node_type');
    if (!$type_storage->load('caisse')) {
      return NULL;
    }
    $space = $order->bundle() === 'order_local' ? 'Boutique' : 'Sur commande';
    $label = $type === 'modification' ? 'Modification avance' : 'Avance';
    $entry = Node::create([
      'type' => 'caisse',
      'title' => $label . ' ' . number_format($montant, 0, ',', ' ') . ' Ar - ' . $space . ' #' . $order->id(),
      'uid' => $uid,
    ]);
    if ($entry->hasField('field_caisse_commande')) {
      $entry->set('field_caisse_commande', $order->id());
    }
    if ($entry->hasField('field_caisse_type')) {
      $entry->set('field_caisse_type', $type);
    }
    if ($entry->hasField('field_caisse_montant')) {
      $entry->set('field_caisse_montant', $montant);
    }
    if ($entry->hasField('field_caisse_avance_total')) {
      $entry->set('field_caisse_avance_total', $avance_total);
    }
    if ($entry->hasField('field_caisse_status')) {
      $entry->set('field_caisse_status', 'en_confirmation');
    }
    if ($note !== '' && $entry->hasField('field_info')) {
      $entry->set('field_info', $note);
    }
    \Drupal::service('mz_eroso_v2.node_revision')->save(
      $entry,
      'Caisse : ' . $label . ' ' . $montant . ' Ar sur commande #' . $order->id(),
      $uid,
    );
    return $entry;
  }

  /**
   * GET : lignes de caisse. Params : date_from, date_to (Y-m-d), space, q, page, limit.
   */
  public function list(Request $request): JsonResponse {
    $user = $this->authenticate($request);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    if (!in_array('administrator', $user->getRoles(), TRUE)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Accès réservé aux administrateurs.'], 403);
    }
    if (!\Drupal::entityTypeManager()->getStorage('node_type')->load('caisse')) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Type caisse absent : lancer /update.php.'], 500);
    }

    $space = (string) $request->query->get('space', '');
    $status_filter = (string) $request->query->get('status', '');
    $q = trim((string) $request->query->get('q', ''));
    $limit = max(1, min(200, (int) $request->query->get('limit', 50)));
    $page = max(0, (int) $request->query->get('page', 0));

    $query = \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'caisse');
    $from = $this->dayTimestamp((string) $request->query->get('date_from', ''), FALSE);
    $to = $this->dayTimestamp((string) $request->query->get('date_to', ''), TRUE);
    if ($from !== NULL) {
      $query->condition('created', $from, '>=');
    }
    if ($to !== NULL) {
      $query->condition('created', $to, '<=');
    }
    if (isset(self::SPACES[$space])) {
      $query->condition('field_caisse_commande.entity:node.type', self::SPACES[$space]['bundle']);
    }
    $has_status = $this->hasStatusField();
    if ($has_status && isset(self::STATUSES[$status_filter])) {
      if ($status_filter === 'en_confirmation') {
        $or = $query->orConditionGroup()
          ->condition('field_caisse_status', 'en_confirmation')
          ->notExists('field_caisse_status');
        $query->condition($or);
      }
      else {
        $query->condition('field_caisse_status', $status_filter);
      }
    }
    if ($q !== '') {
      if (ctype_digit(ltrim($q, '#'))) {
        $query->condition('field_caisse_commande', (int) ltrim($q, '#'));
      }
      else {
        $or = $query->orConditionGroup()
          ->condition('field_caisse_commande.entity:node.title', $q, 'CONTAINS')
          ->condition('field_caisse_commande.entity:node.field_info', $q, 'CONTAINS')
          ->condition('field_info', $q, 'CONTAINS');
        $query->condition($or);
      }
    }

    $all_ids = (clone $query)->execute();
    // Total encaissé = lignes non annulées ; détail par statut.
    $sum = 0.0;
    $by_status = array_fill_keys(array_keys(self::STATUSES), 0.0);
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    foreach (array_chunk(array_values($all_ids), 200) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $n) {
        $m = (float) ($n->get('field_caisse_montant')->value ?? 0);
        $st = $this->entryStatus($n);
        $by_status[$st] += $m;
        if ($st !== 'cancel') {
          $sum += $m;
        }
      }
    }

    $ids = $query->sort('created', 'DESC')->sort('nid', 'DESC')->range($page * $limit, $limit)->execute();
    $rows = [];
    $orders = [];
    foreach ($storage->loadMultiple($ids) as $n) {
      $order = $n->get('field_caisse_commande')->entity;
      $rows[] = [
        'nid' => (int) $n->id(),
        'created' => (int) $n->getCreatedTime(),
        'type' => (string) ($n->get('field_caisse_type')->value ?? ''),
        'montant' => (float) ($n->get('field_caisse_montant')->value ?? 0),
        'avance_total' => (float) ($n->get('field_caisse_avance_total')->value ?? 0),
        'status' => $this->entryStatus($n),
        'note' => $n->hasField('field_info') ? (string) ($n->get('field_info')->value ?? '') : '',
        'author' => $n->getOwner() ? $n->getOwner()->getDisplayName() : '',
        'order' => $order instanceof NodeInterface ? ($orders[$order->id()] ??= $this->orderSummary($order, TRUE)) : NULL,
      ];
    }

    return new JsonResponse([
      'status' => TRUE,
      'rows' => $rows,
      'count' => count($all_ids),
      'total_montant' => $sum,
      'total_by_status' => $by_status,
      'has_status' => $has_status,
    ]);
  }

  /**
   * GET : résumé d'une commande (total, avance, client). Params : space, nid.
   */
  public function order(Request $request): JsonResponse {
    $user = $this->authenticate($request);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    $order = $this->loadOrder((string) $request->query->get('space', ''), (int) $request->query->get('nid', 0));
    if (!$order) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable.'], 404);
    }
    return new JsonResponse(['status' => TRUE, 'order' => $this->orderSummary($order)]);
  }

  /**
   * POST : fixe l'avance d'une commande et enregistre la différence en caisse.
   * Body : { space, nid, avance (nouveau montant total d'avance), note }.
   */
  public function setAvance(Request $request): JsonResponse {
    $body = json_decode((string) $request->getContent(), TRUE) ?: [];
    $user = $this->authenticate($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    $roles = $user->getRoles();
    if (!in_array('administrator', $roles, TRUE) && !in_array('content_editor', $roles, TRUE)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Accès refusé.'], 403);
    }

    $space = (string) ($body['space'] ?? '');
    $order = $this->loadOrder($space, (int) ($body['nid'] ?? 0));
    if (!$order) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable.'], 404);
    }
    if (!$order->hasField('field_avance')) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Champ avance absent : lancer /update.php.'], 500);
    }
    if (!isset($body['avance']) || !is_numeric($body['avance'])) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Montant avance requis.'], 400);
    }
    $new = round((float) $body['avance'], 2);
    $total = (float) ($order->get('field_total')->value ?? 0);
    if ($new < 0) {
      return new JsonResponse(['status' => FALSE, 'message' => "L'avance ne peut pas être négative."], 422);
    }
    if ($new > $total + 0.01) {
      return new JsonResponse(['status' => FALSE, 'message' => "L'avance dépasse le total de la commande (" . $total . ' Ar).'], 422);
    }
    $status_field = self::SPACES[$space]['status_field'];
    $status = (string) ($order->get($status_field)->value ?? '');
    if ($status === 'annuler') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande annulée.'], 422);
    }

    $old = (float) ($order->get('field_avance')->value ?? 0);
    $delta = round($new - $old, 2);
    if (abs($delta) < 0.01) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Aucun changement.'], 422);
    }

    $order->set('field_avance', $new > 0 ? $new : NULL);
    if ($new > 0 && in_array($status, self::SPACES[$space]['to_avance_from'], TRUE)) {
      $order->set($status_field, 'avance_payer');
    }
    \Drupal::service('mz_eroso_v2.node_revision')->save(
      $order,
      'Caisse : avance ' . $old . ' → ' . $new . ' Ar',
      (int) $user->id(),
    );

    $type = $old > 0 ? 'modification' : 'avance';
    $note = trim((string) ($body['note'] ?? ''));
    $entry = self::recordEntry($order, $delta, $type, $new, $note, (int) $user->id());

    return new JsonResponse([
      'status' => TRUE,
      'message' => 'Avance enregistrée.',
      'order' => $this->orderSummary($order),
      'caisse_nid' => $entry ? (int) $entry->id() : NULL,
    ]);
  }

  /**
   * POST : change le statut d'une ligne de caisse.
   * Body : { nid (ligne caisse), status (en_confirmation|payement_recue|cancel) }.
   * Annuler retire le montant de la ligne de l'avance de la commande ;
   * réactiver une ligne annulée le remet.
   */
  public function setStatus(Request $request): JsonResponse {
    $body = json_decode((string) $request->getContent(), TRUE) ?: [];
    $user = $this->authenticate($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    $roles = $user->getRoles();
    if (!in_array('administrator', $roles, TRUE) && !in_array('content_editor', $roles, TRUE)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Accès refusé.'], 403);
    }
    if (!$this->hasStatusField()) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Champ statut absent : lancer /update.php.'], 500);
    }
    $new_status = (string) ($body['status'] ?? '');
    if (!isset(self::STATUSES[$new_status])) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Statut invalide.'], 400);
    }
    $entry = Node::load((int) ($body['nid'] ?? 0));
    if (!$entry || $entry->bundle() !== 'caisse') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Ligne de caisse introuvable.'], 404);
    }
    $old_status = $this->entryStatus($entry);
    if ($old_status === $new_status) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Aucun changement.'], 422);
    }

    $uid = (int) $user->id();
    $montant = (float) ($entry->get('field_caisse_montant')->value ?? 0);
    $order = $entry->get('field_caisse_commande')->entity;
    $avance_msg = '';
    $order_changes = [];

    // Annulation ou réactivation : ajuste l'avance de la commande.
    $sign = 0;
    if ($new_status === 'cancel') {
      $sign = -1;
    }
    elseif ($old_status === 'cancel') {
      $sign = 1;
    }
    if ($sign !== 0 && $order instanceof NodeInterface && $order->hasField('field_avance') && abs($montant) >= 0.01) {
      $space = $order->bundle() === 'order_local' ? 'boutique' : 'commande';
      $status_field = self::SPACES[$space]['status_field'];
      $order_status = (string) ($order->get($status_field)->value ?? '');
      $total = (float) ($order->get('field_total')->value ?? 0);
      $old = (float) ($order->get('field_avance')->value ?? 0);
      $new = round($old + $sign * $montant, 2);
      if ($sign > 0) {
        if ($order_status === 'annuler') {
          return new JsonResponse(['status' => FALSE, 'message' => 'Commande annulée : impossible de réactiver ce paiement.'], 422);
        }
        if ($new > $total + 0.01) {
          return new JsonResponse(['status' => FALSE, 'message' => "Réactiver ce paiement dépasserait le total de la commande (" . $total . ' Ar).'], 422);
        }
        if ($new < 0) {
          return new JsonResponse(['status' => FALSE, 'message' => "L'avance deviendrait négative."], 422);
        }
      }
      else {
        // Annulation : on ne descend jamais sous 0 ni au-dessus du total.
        $new = max(0.0, min($new, $total));
      }
      if (abs($new - $old) >= 0.01) {
        $order->set('field_avance', $new > 0 ? $new : NULL);
        if ($new <= 0 && $order_status === 'avance_payer') {
          $order->set($status_field, self::SPACES[$space]['to_avance_from'][0]);
        }
        elseif ($new > 0 && in_array($order_status, self::SPACES[$space]['to_avance_from'], TRUE)) {
          $order->set($status_field, 'avance_payer');
        }
        $order_changes[] = 'avance ' . $old . ' → ' . $new . ' Ar';
        $avance_msg = ' Avance commande : ' . number_format($new, 0, ',', ' ') . ' Ar.';
      }
    }

    if ($new_status === 'payement_recue' && $order instanceof NodeInterface && $order->hasField('field_avance')) {
      $space = $order->bundle() === 'order_local' ? 'boutique' : 'commande';
      $status_field = self::SPACES[$space]['status_field'];
      $order_status = (string) ($order->get($status_field)->value ?? '');
      $paid_status = self::SPACES[$space]['paid_status'];
      $total = round((float) ($order->get('field_total')->value ?? 0), 2);
      $avance = round((float) ($order->get('field_avance')->value ?? 0), 2);
      if ($total > 0 && $avance === $total && $order_status !== 'annuler' && $order_status !== $paid_status) {
        $order->set($status_field, $paid_status);
        $order_changes[] = 'statut ' . $order_status . ' → ' . $paid_status;
        $avance_msg .= ' Commande marquée comme payée.';
      }
    }

    $revision_log = \Drupal::service('mz_eroso_v2.node_revision');
    $transaction = \Drupal::database()->startTransaction();
    try {
      if ($order_changes) {
        $revision_log->save($order, 'Caisse #' . $entry->id() . ' ' . self::STATUSES[$new_status] . ' : ' . implode(', ', $order_changes), $uid);
      }
      $entry->set('field_caisse_status', $new_status);
      $revision_log->save($entry, 'Statut caisse : ' . self::STATUSES[$old_status] . ' → ' . self::STATUSES[$new_status], $uid);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    unset($transaction);

    return new JsonResponse([
      'status' => TRUE,
      'message' => 'Statut : ' . self::STATUSES[$new_status] . '.' . $avance_msg,
      'entry_status' => $new_status,
      'order' => $order instanceof NodeInterface ? $this->orderSummary($order) : NULL,
    ]);
  }

  private function hasStatusField(): bool {
    $defs = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'caisse');
    return isset($defs['field_caisse_status']);
  }

  private function entryStatus(NodeInterface $entry): string {
    $v = $entry->hasField('field_caisse_status') ? (string) ($entry->get('field_caisse_status')->value ?? '') : '';
    return isset(self::STATUSES[$v]) ? $v : 'en_confirmation';
  }

  private function loadOrder(string $space, int $nid): ?NodeInterface {
    if (!isset(self::SPACES[$space]) || $nid < 1) {
      return NULL;
    }
    $order = Node::load($nid);
    return ($order && $order->bundle() === self::SPACES[$space]['bundle']) ? $order : NULL;
  }

  private function orderSummary(NodeInterface $order, bool $with_details = FALSE): array {
    $space = $order->bundle() === 'order_local' ? 'boutique' : 'commande';
    $status_field = self::SPACES[$space]['status_field'];
    $client_node = $order->hasField('field_client') ? $order->get('field_client')->entity : NULL;
    $client = (string) ($client_node?->label() ?? '');
    $info = $order->hasField('field_info') ? (string) ($order->get('field_info')->value ?? '') : '';
    if ($client === '' && $info !== '') {
      $client = trim(strtok($info, "\n"));
    }
    $total = (float) ($order->get('field_total')->value ?? 0);
    $avance = $order->hasField('field_avance') ? (float) ($order->get('field_avance')->value ?? 0) : 0.0;
    $summary = [
      'nid' => (int) $order->id(),
      'space' => $space,
      'title' => $order->label(),
      'client' => mb_substr($client, 0, 120),
      'status' => $order->hasField($status_field) ? (string) ($order->get($status_field)->value ?? '') : '',
      'total' => $total,
      'avance' => $avance,
      'reste' => max(0, $total - $avance),
      'created' => (int) $order->getCreatedTime(),
    ];
    if ($with_details) {
      $summary['client_contact'] = $this->firstFieldValue($client_node, ['field_telephone', 'field_phone', 'field_contact', 'field_tel']);
      $summary['client_address'] = $this->firstFieldValue($client_node, ['field_adresse', 'field_address', 'field_lieu']);
      $summary['notes'] = $info;
      $summary['products'] = [];
      if ($order->hasField('field_carts')) {
        foreach ($order->get('field_carts')->referencedEntities() as $cart) {
          $product = $cart->hasField('field_product_id') ? $cart->get('field_product_id')->entity : NULL;
          $summary['products'][] = [
            'nid' => (int) $cart->id(),
            'title' => (string) ($product?->label() ?? $cart->label()),
            'quantity' => $cart->hasField('field_quantite') ? (float) ($cart->get('field_quantite')->value ?? 0) : 0,
          ];
        }
      }
    }
    return $summary;
  }

  private function firstFieldValue(?NodeInterface $node, array $fields): string {
    foreach ($fields as $field) {
      if ($node?->hasField($field) && !$node->get($field)->isEmpty()) {
        return (string) $node->get($field)->value;
      }
    }
    return '';
  }

  private function dayTimestamp(string $ymd, bool $end): ?int {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
      return NULL;
    }
    $ts = strtotime($ymd . ($end ? ' 23:59:59' : ' 00:00:00'));
    return $ts === FALSE ? NULL : $ts;
  }

  /**
   * Bearer / X-Auth-Token / ?token= / body token / cookie.
   */
  private function authenticate(Request $request, array $body = []) {
    if (!\Drupal::hasService('api_solutions.api_crud')) {
      return NULL;
    }
    $candidates = [];
    if (preg_match('/Bearer\s+(.+)/i', (string) $request->headers->get('Authorization', ''), $m)) {
      $candidates[] = trim($m[1]);
    }
    $candidates[] = (string) $request->headers->get('X-Auth-Token', '');
    $candidates[] = (string) $request->query->get('token', '');
    $candidates[] = (string) ($body['token'] ?? '');
    $candidates[] = (string) $request->cookies->get('auth_token', '');
    $crud = \Drupal::service('api_solutions.api_crud');
    foreach (array_unique(array_filter($candidates)) as $token) {
      if ($user = $crud->validateBearerToken($token)) {
        return $user;
      }
    }
    return NULL;
  }

}
