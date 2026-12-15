<?php

namespace Drupal\mz_eroso_v2\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Eroso Livraison : commandes boutique (order_local) + sur commande
 * (order_commande) à livrer, et fiches livraison (node « livraison » :
 * livreur, téléphone, nombre de colis, notes, commandes liées).
 *
 * GET  /api_solutions/api/v2/mz_eroso/livraison/orders
 *        ?space=total|boutique|commande&etape=a_envoyer|en_cours|all|tous
 *        &statut=valeur_machine&search=texte (≥ 2 car.)&page=0&limit=30
 * POST /api_solutions/api/v2/mz_eroso/livraison/create
 *        {items:[{space,nid}], livreur_nom, livreur_telephone,
 *         nombre_colis, notes}
 * GET  /api_solutions/api/v2/mz_eroso/livraison/list?page=0&limit=20
 *
 * Accès : administrator ou content_editor (jeton API).
 */
class LivraisonController extends ControllerBase {

  private const SPACES = [
    'boutique' => [
      'bundle' => 'order_local',
      'status_field' => 'field_status_local',
      'etapes' => [
        'a_envoyer' => ['sortie', 'en_cours'],
        'en_cours' => ['envoi_livreur', 'en_livraison'],
      ],
      'aliases' => ['en_cours' => 'sortie', 'en_livraison' => 'envoi_livreur', 'payer' => 'livre_p', 'no_payer' => 'livre_np'],
      // Statut posé quand la commande est remise au livreur.
      'livraison_status' => 'envoi_livreur',
    ],
    'commande' => [
      'bundle' => 'order_commande',
      'status_field' => 'field_status_commande',
      'etapes' => [
        'a_envoyer' => ['recue_a_mada'],
        'en_cours' => ['en_livraison'],
      ],
      'aliases' => [],
      'livraison_status' => 'en_livraison',
    ],
  ];

  /**
   * Liste fusionnée des commandes boutique et sur commande.
   */
  public function orders(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }

    $space = (string) $request->query->get('space', 'total');
    $spaces = isset(self::SPACES[$space]) ? [$space] : array_keys(self::SPACES);
    $etape = (string) $request->query->get('etape', 'a_envoyer');
    if (!in_array($etape, ['a_envoyer', 'en_cours', 'all', 'tous'], TRUE)) {
      $etape = 'a_envoyer';
    }
    $statut = (string) $request->query->get('statut', '');
    $search = trim((string) $request->query->get('search', ''));
    if (mb_strlen($search) < 2 && !ctype_digit($search)) {
      $search = '';
    }
    $limit = max(1, min(100, (int) $request->query->get('limit', 30)));
    $page = max(0, (int) $request->query->get('page', 0));
    $offset = $page * $limit;

    try {
      $counts = [];
      foreach (self::SPACES as $space_id => $def) {
        $counts[$space_id] = $this->countOrders($def, $etape, $search, $statut);
      }
      $merged = [];
      foreach ($spaces as $space_id) {
        foreach ($this->loadOrders(self::SPACES[$space_id], $etape, $search, $statut, $offset + $limit) as $row) {
          $row['space'] = $space_id;
          $merged[] = $row;
        }
      }
      usort($merged, static fn ($a, $b) => [$b['changed'], $b['nid']] <=> [$a['changed'], $a['nid']]);
      $rows = array_slice($merged, $offset, $limit);
      $this->attachLastLivraison($rows);
    }
    catch (\Throwable $e) {
      $this->getLogger('mz_eroso_v2')->error('livraison orders: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => 'Erreur lors du chargement des commandes.'], 500);
    }

    $total = 0;
    foreach ($spaces as $space_id) {
      $total += $counts[$space_id];
    }

    return new JsonResponse([
      'status' => TRUE,
      'space' => count($spaces) === 1 ? $spaces[0] : 'total',
      'etape' => $etape,
      'page' => $page,
      'limit' => $limit,
      'total' => $total,
      'counts' => $counts + ['total' => array_sum($counts)],
      'rows' => $rows,
    ]);
  }

  /**
   * Crée une fiche livraison et passe les commandes au statut de livraison.
   */
  public function createLivraison(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $user = $this->authenticate($request);

    if (!$this->entityTypeManager()->getStorage('node_type')->load('livraison')) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Type de contenu « livraison » absent : lancer drush updb.'], 500);
    }

    $body = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($body) || empty($body['items']) || !is_array($body['items'])) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Aucune commande sélectionnée.'], 400);
    }
    $livreur = trim((string) ($body['livreur_nom'] ?? ''));
    $telephone = trim((string) ($body['livreur_telephone'] ?? ''));
    $colis = (int) ($body['nombre_colis'] ?? 0);
    $notes = trim((string) ($body['notes'] ?? ''));
    $livreur_node = $this->resolveLivreur((int) ($body['livreur_id'] ?? 0), $livreur, $telephone);
    if ($livreur_node) {
      $livreur = $livreur !== '' ? $livreur : (string) $livreur_node->label();
      if ($telephone === '' && $livreur_node->hasField('field_livreur_telephone')) {
        $telephone = (string) ($livreur_node->get('field_livreur_telephone')->value ?? '');
      }
    }
    if ($livreur === '') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Le nom du livreur est obligatoire.'], 400);
    }
    if ($colis < 0) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Nombre de colis invalide.'], 400);
    }

    $storage = $this->entityTypeManager()->getStorage('node');
    $orders = [];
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
      $orders[] = [$space, $node];
    }
    if (!$orders) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Aucune commande valide.', 'errors' => $errors], 400);
    }

    try {
      $livraison = $storage->create([
        'type' => 'livraison',
        'title' => 'Livraison ' . $livreur . ' – ' . date('d/m/Y H:i'),
        'uid' => $user ? (int) $user->id() : 0,
        'status' => 1,
        'field_livreur_nom' => $livreur,
        'field_livreur_telephone' => $telephone,
        'field_nombre_colis' => $colis,
        'field_info' => $notes,
        'field_livraison_orders' => array_map(static fn ($o) => ['target_id' => (int) $o[1]->id()], $orders),
      ]);
      if ($livreur_node && $livraison->hasField('field_livreur')) {
        $livraison->set('field_livreur', (int) $livreur_node->id());
      }
      if ($livraison->hasField('field_date_livraison')) {
        // Date de livraison (Y-m-d) ; aujourd'hui si absente (anciens clients).
        $livraison->set('field_date_livraison', self::validDate($body['date_livraison'] ?? '') ?? date('Y-m-d'));
      }
      $livraison->save();
    }
    catch (\Throwable $e) {
      $this->getLogger('mz_eroso_v2')->error('livraison create: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => "Erreur à l'enregistrement de la livraison."], 500);
    }

    // Commandes déjà confiées à un autre livreur : on les retire de leur ancienne
    // fiche (comme « Passer à un autre livreur ») pour qu'elles ne soient que dans
    // la nouvelle livraison.
    $moved = [];
    foreach ($orders as [$space, $node]) {
      $order_nid = (int) $node->id();
      $previous = $storage->getQuery()->accessCheck(FALSE)
        ->condition('type', 'livraison')
        ->condition('field_livraison_orders', $order_nid)
        ->condition('nid', (int) $livraison->id(), '<>')
        ->execute();
      foreach ($previous ? $storage->loadMultiple($previous) : [] as $old) {
        try {
          if ($this->detachOrder($old, $order_nid)) {
            $this->saveWithLog($old, 'Commande #' . $order_nid . ' transférée dans la livraison #' . $livraison->id() . ' (' . $livreur . ')', $user);
            $moved[] = ['nid' => $order_nid, 'space' => $space, 'from' => (int) $old->id()];
          }
        }
        catch (\Throwable $e) {
          $this->getLogger('mz_eroso_v2')->error('livraison detach @nid: @msg', ['@nid' => $order_nid, '@msg' => $e->getMessage()]);
        }
      }
    }

    // Passage au statut « chez le livreur » des commandes encore « à envoyer ».
    $updated = [];
    foreach ($orders as [$space, $node]) {
      $def = self::SPACES[$space];
      $field = $def['status_field'];
      if (!$node->hasField($field)) {
        continue;
      }
      $current = (string) ($node->get($field)->value ?? '');
      if (!in_array($current, $def['etapes']['a_envoyer'], TRUE)) {
        continue;
      }
      $target = $def['livraison_status'];
      try {
        $node->set($field, $target);
        if ($space === 'boutique' && $node->hasField('field_status_commande')) {
          $node->set('field_status_commande', 'en_livraison');
        }
        if ($node->getEntityType()->isRevisionable()) {
          $node->setNewRevision(TRUE);
          $node->setRevisionLogMessage('Livraison #' . $livraison->id() . ' (' . $livreur . ') : statut « ' . $current . ' » → « ' . $target . ' »');
          if ($user) {
            $node->setRevisionUserId((int) $user->id());
          }
        }
        $node->save();
        $updated[] = ['nid' => (int) $node->id(), 'space' => $space, 'status' => $target];
      }
      catch (\Throwable $e) {
        $this->getLogger('mz_eroso_v2')->error('livraison status @nid: @msg', ['@nid' => $node->id(), '@msg' => $e->getMessage()]);
        $errors[] = ['nid' => (int) $node->id(), 'space' => $space, 'message' => 'Statut non mis à jour'];
      }
    }

    return new JsonResponse([
      'status' => empty($errors),
      'livraison' => $this->livraisonSummary($livraison),
      'updated' => $updated,
      'moved' => $moved,
      'errors' => $errors,
    ]);
  }

  /**
   * Historique des fiches livraison (plus récentes d'abord).
   */
  public function list(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    if (!$this->entityTypeManager()->getStorage('node_type')->load('livraison')) {
      return new JsonResponse(['status' => TRUE, 'total' => 0, 'rows' => []]);
    }
    $limit = max(1, min(50, (int) $request->query->get('limit', 20)));
    $page = max(0, (int) $request->query->get('page', 0));

    $storage = $this->entityTypeManager()->getStorage('node');
    $livreur_id = (int) $request->query->get('livreur', 0);
    $search = trim((string) $request->query->get('search', ''));
    $match = mb_strlen($search) >= 2 ? $this->searchLivraisonNids($search) : NULL;
    if ($match === []) {
      return new JsonResponse(['status' => TRUE, 'page' => $page, 'limit' => $limit, 'total' => 0, 'rows' => [], 'search' => $search]);
    }
    $base = function () use ($storage, $livreur_id, $match) {
      $q = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'livraison');
      if ($livreur_id && $this->livraisonHasLivreurField()) {
        $q->condition('field_livreur', $livreur_id);
      }
      if ($match !== NULL) {
        $q->condition('nid', $match, 'IN');
      }
      return $q;
    };
    $total = (int) $base()->count()->execute();
    $nids = $base()
      ->sort('created', 'DESC')
      ->sort('nid', 'DESC')
      ->range($page * $limit, $limit)
      ->execute();

    $rows = [];
    foreach ($storage->loadMultiple($nids) as $node) {
      $rows[] = $this->livraisonSummary($node, TRUE);
    }

    return new JsonResponse(['status' => TRUE, 'page' => $page, 'limit' => $limit, 'total' => $total, 'rows' => $rows]);
  }

  /**
   * Livraisons correspondant à la recherche : livreur (nom, téléphone),
   * notes de la livraison, ou une commande liée (titre, info client,
   * nom du client sur commande, nom de produit des lignes panier).
   */
  private function searchLivraisonNids(string $search): array {
    $db = \Drupal::database();
    $schema = $db->schema();
    $like = '%' . $db->escapeLike($search) . '%';
    $nids = [];

    // 1) Champs de la livraison elle-même.
    $q = $db->select('node_field_data', 'l');
    $q->condition('l.type', 'livraison');
    $q->condition('l.default_langcode', 1);
    $or = $q->orConditionGroup()->condition('l.title', $like, 'LIKE');
    foreach (['field_livreur_nom', 'field_livreur_telephone', 'field_info'] as $f) {
      if ($schema->tableExists('node__' . $f)) {
        $alias = 'x_' . $f;
        $q->leftJoin('node__' . $f, $alias, "$alias.entity_id = l.nid AND $alias.deleted = 0");
        $or->condition("$alias.{$f}_value", $like, 'LIKE');
      }
    }
    if (ctype_digit($search)) {
      $or->condition('l.nid', (int) $search);
    }
    // Date de livraison saisie « jj/mm/aaaa » ou « jj/mm ».
    if ($schema->tableExists('node__field_date_livraison') && preg_match('#^(\d{1,2})/(\d{1,2})(?:/(\d{4}))?$#', $search, $m)) {
      $q->leftJoin('node__field_date_livraison', 'dl', 'dl.entity_id = l.nid AND dl.deleted = 0');
      $md = sprintf('%02d-%02d', (int) $m[2], (int) $m[1]);
      $or->condition('dl.field_date_livraison_value', !empty($m[3]) ? $m[3] . '-' . $md : '%-' . $md, !empty($m[3]) ? '=' : 'LIKE');
    }
    $q->condition($or);
    $q->addField('l', 'nid');
    foreach ($q->execute()->fetchCol() as $nid) {
      $nids[(int) $nid] = TRUE;
    }

    // 2) Commandes liées qui correspondent.
    $order_nids = [];
    $q = $db->select('node_field_data', 'o');
    $q->condition('o.type', ['order_local', 'order_commande'], 'IN');
    $q->condition('o.default_langcode', 1);
    $or = $q->orConditionGroup()->condition('o.title', $like, 'LIKE');
    if ($schema->tableExists('node__field_info')) {
      $q->leftJoin('node__field_info', 'oi', 'oi.entity_id = o.nid AND oi.deleted = 0');
      $or->condition('oi.field_info_value', $like, 'LIKE');
    }
    if ($schema->tableExists('node__field_client')) {
      $q->leftJoin('node__field_client', 'fc', 'fc.entity_id = o.nid AND fc.deleted = 0');
      $q->leftJoin('node_field_data', 'cn', 'cn.nid = fc.field_client_target_id AND cn.default_langcode = 1');
      $or->condition('cn.title', $like, 'LIKE');
    }
    if (ctype_digit($search)) {
      $or->condition('o.nid', (int) $search);
    }
    $q->condition($or);
    $q->addField('o', 'nid');
    foreach ($q->execute()->fetchCol() as $nid) {
      $order_nids[(int) $nid] = TRUE;
    }

    if ($matches = $this->ordersMatchingProduct($like, ['order_local', 'order_commande'])) {
      foreach ($matches->execute()->fetchCol() as $nid) {
        $order_nids[(int) $nid] = TRUE;
      }
    }

    if ($order_nids && $schema->tableExists('node__field_livraison_orders')) {
      $q = $db->select('node__field_livraison_orders', 'lo');
      $q->condition('lo.deleted', 0);
      $q->condition('lo.field_livraison_orders_target_id', array_keys($order_nids), 'IN');
      $q->addField('lo', 'entity_id');
      foreach ($q->execute()->fetchCol() as $nid) {
        $nids[(int) $nid] = TRUE;
      }
    }
    return array_keys($nids);
  }

  private function ordersMatchingProduct(string $like, array $bundles): ?\Drupal\Core\Database\Query\SelectInterface {
    $db = \Drupal::database();
    $schema = $db->schema();
    if (!$schema->tableExists('node__field_carts')) {
      return NULL;
    }
    $q = $db->select('node__field_carts', 'oc');
    $q->innerJoin('node_field_data', 'c', 'c.nid = oc.field_carts_target_id AND c.default_langcode = 1');
    $q->condition('oc.deleted', 0);
    $q->condition('oc.bundle', $bundles, 'IN');
    $or = $q->orConditionGroup()->condition('c.title', $like, 'LIKE');
    if ($schema->tableExists('node__field_product_id')) {
      $q->leftJoin('node__field_product_id', 'pi', 'pi.entity_id = c.nid AND pi.deleted = 0');
      $q->leftJoin('node_field_data', 'p', 'p.nid = pi.field_product_id_target_id AND p.default_langcode = 1');
      $or->condition('p.title', $like, 'LIKE');
      if ($schema->tableExists('node__field_sku')) {
        $q->leftJoin('node__field_sku', 'sku', 'sku.entity_id = p.nid AND sku.deleted = 0');
        $or->condition('sku.field_sku_value', $like, 'LIKE');
      }
    }
    $q->condition($or);
    $q->addField('oc', 'entity_id');
    return $q;
  }

  private function livraisonSummary($node, bool $with_orders = FALSE): array {
    $owner = $node->getOwner();
    $out = [
      'nid' => (int) $node->id(),
      'title' => (string) $node->label(),
      'created' => (int) $node->getCreatedTime(),
      'author' => $owner ? (string) $owner->getDisplayName() : '',
      'livreur_nom' => (string) ($node->get('field_livreur_nom')->value ?? ''),
      'livreur_telephone' => (string) ($node->get('field_livreur_telephone')->value ?? ''),
      'nombre_colis' => (int) ($node->get('field_nombre_colis')->value ?? 0),
      'notes' => $node->hasField('field_info') ? (string) ($node->get('field_info')->value ?? '') : '',
      // Date de livraison (Y-m-d) ; sans date enregistrée : date de création.
      'date_livraison' => self::livraisonDate($node),
      'date_livraison_set' => $node->hasField('field_date_livraison') && !$node->get('field_date_livraison')->isEmpty(),
      'orders_count' => $node->get('field_livraison_orders')->count(),
      'livreur_id' => $node->hasField('field_livreur') ? (int) ($node->get('field_livreur')->target_id ?? 0) : 0,
    ];
    if ($with_orders) {
      $orders = [];
      $sum = 0.0;
      foreach ($node->get('field_livraison_orders')->referencedEntities() as $order) {
        $space = $order->bundle() === 'order_local' ? 'boutique' : 'commande';
        $field = self::SPACES[$space]['status_field'];
        $status = $order->hasField($field) ? (string) ($order->get($field)->value ?? '') : '';
        $total = $order->hasField('field_total') ? (float) ($order->get('field_total')->value ?? 0) : 0.0;
        $sum += $total;
        $orders[] = [
          'nid' => (int) $order->id(),
          'space' => $space,
          'title' => (string) $order->label(),
          'created' => (int) $order->getCreatedTime(),
          'status' => self::SPACES[$space]['aliases'][$status] ?? $status,
          'total' => $total,
        ] + $this->orderDetailFields($order);
      }
      $out['orders'] = $orders;
      $out['orders_total'] = $sum;
    }
    return $out;
  }

  private function statusesFor(array $def, string $etape): array {
    if ($etape === 'all') {
      return array_merge(...array_values($def['etapes']));
    }
    return $def['etapes'][$etape];
  }

  private function baseQuery(array $def, string $etape, string $search, string $statut) {
    $db = \Drupal::database();
    $query = $db->select('node_field_data', 'n');
    $query->condition('n.type', $def['bundle']);
    $query->condition('n.default_langcode', 1);
    $query->leftJoin('node__' . $def['status_field'], 's', 's.entity_id = n.nid AND s.deleted = 0 AND s.delta = 0');
    $status_column = 's.' . $def['status_field'] . '_value';
    if ($etape !== 'tous') {
      $query->condition($status_column, $this->statusesFor($def, $etape), 'IN');
    }
    if ($statut === 'sans_statut') {
      $query->condition($query->orConditionGroup()->isNull($status_column)->condition($status_column, ''));
    }
    elseif ($statut !== '') {
      $query->condition($status_column, [$statut, ...array_keys($def['aliases'], $statut, TRUE)], 'IN');
    }

    $schema = $db->schema();
    $has_info = $schema->tableExists('node__field_info');
    if ($has_info) {
      $query->leftJoin('node__field_info', 'fi', 'fi.entity_id = n.nid AND fi.deleted = 0');
    }
    $has_client = $schema->tableExists('node__field_client');
    if ($has_client) {
      $query->leftJoin('node__field_client', 'fc', 'fc.entity_id = n.nid AND fc.deleted = 0');
      $query->leftJoin('node_field_data', 'cn', 'cn.nid = fc.field_client_target_id AND cn.default_langcode = 1');
    }
    if ($search !== '') {
      $like = '%' . $db->escapeLike($search) . '%';
      $or = $query->orConditionGroup()->condition('n.title', $like, 'LIKE');
      if ($has_info) {
        $or->condition('fi.field_info_value', $like, 'LIKE');
      }
      if ($has_client) {
        $or->condition('cn.title', $like, 'LIKE');
      }
      $number = str_starts_with($search, '#') ? ltrim(substr($search, 1)) : $search;
      if (ctype_digit($number)) {
        $or->condition('n.nid', (int) $number);
      }
      if ($matches = $this->ordersMatchingProduct($like, [$def['bundle']])) {
        $or->condition('n.nid', $matches, 'IN');
      }
      $query->condition($or);
    }
    return [$query, $has_info, $has_client];
  }

  private function countOrders(array $def, string $etape, string $search, string $statut): int {
    [$query] = $this->baseQuery($def, $etape, $search, $statut);
    $query->addExpression('COUNT(DISTINCT n.nid)', 'cnt');
    return (int) $query->execute()->fetchField();
  }

  private function loadOrders(array $def, string $etape, string $search, string $statut, int $max): array {
    [$query, $has_info, $has_client] = $this->baseQuery($def, $etape, $search, $statut);
    $query->leftJoin('node__field_total', 't', 't.entity_id = n.nid AND t.deleted = 0');
    $query->addField('n', 'nid');
    $query->addField('n', 'title');
    $query->addField('n', 'created');
    $query->addField('n', 'changed');
    $query->addField('t', 'field_total_value', 'total');
    if (\Drupal::database()->schema()->tableExists('node__field_avance')) {
      $query->leftJoin('node__field_avance', 'av', 'av.entity_id = n.nid AND av.deleted = 0 AND av.delta = 0 AND av.langcode = n.langcode');
      $query->addField('av', 'field_avance_value', 'avance');
    }
    $query->addField('s', $def['status_field'] . '_value', 'status');
    if ($has_info) {
      $query->addField('fi', 'field_info_value', 'notes');
    }
    if ($has_client) {
      $query->addField('cn', 'title', 'client_name');
    }
    $query->orderBy('n.changed', 'DESC');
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
        'changed' => (int) $row->changed,
        'total' => (float) ($row->total ?? 0),
        'avance' => (float) ($row->avance ?? 0),
        'status' => $def['aliases'][$status] ?? $status,
        'notes' => isset($row->notes) ? (string) $row->notes : '',
        'client_name' => isset($row->client_name) ? (string) $row->client_name : '',
        'livraison' => NULL,
      ];
    }
    return $rows;
  }

  /**
   * Ajoute la dernière fiche livraison (livreur, téléphone) de chaque commande.
   */
  private function attachLastLivraison(array &$rows): void {
    $db = \Drupal::database();
    if (!$rows || !$db->schema()->tableExists('node__field_livraison_orders')) {
      return;
    }
    $nids = array_map(static fn ($r) => (int) $r['nid'], $rows);
    $query = $db->select('node__field_livraison_orders', 'lo');
    $query->innerJoin('node_field_data', 'l', 'l.nid = lo.entity_id AND l.default_langcode = 1');
    $query->leftJoin('node__field_livreur_nom', 'ln', 'ln.entity_id = l.nid AND ln.deleted = 0');
    $query->leftJoin('node__field_livreur_telephone', 'lt', 'lt.entity_id = l.nid AND lt.deleted = 0');
    $query->condition('lo.deleted', 0);
    $query->condition('lo.field_livraison_orders_target_id', $nids, 'IN');
    $query->addField('lo', 'field_livraison_orders_target_id', 'order_nid');
    $query->addField('l', 'nid', 'livraison_nid');
    $query->addField('l', 'created');
    $query->addField('ln', 'field_livreur_nom_value', 'livreur');
    $query->addField('lt', 'field_livreur_telephone_value', 'telephone');
    $query->orderBy('l.created', 'ASC');
    $query->orderBy('l.nid', 'ASC');

    $last = [];
    foreach ($query->execute() as $r) {
      // Ordre croissant : la dernière ligne lue est la plus récente.
      $last[(int) $r->order_nid] = [
        'nid' => (int) $r->livraison_nid,
        'created' => (int) $r->created,
        'livreur_nom' => (string) ($r->livreur ?? ''),
        'livreur_telephone' => (string) ($r->telephone ?? ''),
      ];
    }
    foreach ($rows as &$row) {
      $row['livraison'] = $last[(int) $row['nid']] ?? NULL;
    }
    unset($row);
  }

  /**
   * Une fiche livraison avec ses commandes.
   *
   * GET /api_solutions/api/v2/mz_eroso/livraison/detail?nid=123
   */
  public function detail(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $livraison = $this->loadLivraison((int) $request->query->get('nid', 0));
    if (!$livraison) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Livraison introuvable.'], 404);
    }
    return new JsonResponse(['status' => TRUE, 'livraison' => $this->livraisonSummary($livraison, TRUE)]);
  }

  /**
   * Modifie une fiche livraison : livreur (changer de livreur pour toute
   * la fiche), nombre de colis, notes.
   *
   * POST /api_solutions/api/v2/mz_eroso/livraison/update
   * {nid, livreur_id?, livreur_nom?, livreur_telephone?, nombre_colis?, notes?}
   */
  public function updateLivraison(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $user = $this->authenticate($request);
    $body = json_decode((string) $request->getContent(), TRUE) ?: [];
    $livraison = $this->loadLivraison((int) ($body['nid'] ?? 0));
    if (!$livraison) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Livraison introuvable.'], 404);
    }

    $changes = [];
    if (!empty($body['livreur_id']) || trim((string) ($body['livreur_nom'] ?? '')) !== '') {
      $target = $this->resolveLivreur((int) ($body['livreur_id'] ?? 0), trim((string) ($body['livreur_nom'] ?? '')), trim((string) ($body['livreur_telephone'] ?? '')));
      if (!$target) {
        return new JsonResponse(['status' => FALSE, 'message' => 'Livreur introuvable.'], 400);
      }
      $current = $livraison->hasField('field_livreur') ? (int) ($livraison->get('field_livreur')->target_id ?? 0) : 0;
      if ($current !== (int) $target->id()) {
        $this->applyLivreur($livraison, $target);
        $changes[] = 'livreur → ' . $target->label();
      }
    }
    if (array_key_exists('nombre_colis', $body)) {
      $colis = max(0, (int) $body['nombre_colis']);
      if ($colis !== (int) ($livraison->get('field_nombre_colis')->value ?? 0)) {
        $livraison->set('field_nombre_colis', $colis);
        $changes[] = 'colis';
      }
    }
    if (array_key_exists('date_livraison', $body) && $livraison->hasField('field_date_livraison')) {
      $date = self::validDate($body['date_livraison']);
      if ($date === NULL) {
        return new JsonResponse(['status' => FALSE, 'message' => 'Date de livraison invalide.'], 400);
      }
      if ($date !== (string) ($livraison->get('field_date_livraison')->value ?? '')) {
        $livraison->set('field_date_livraison', $date);
        $changes[] = 'date de livraison → ' . date('d/m/Y', strtotime($date));
      }
    }
    if (array_key_exists('notes', $body) && $livraison->hasField('field_info')) {
      $notes = trim((string) $body['notes']);
      if ($notes !== (string) ($livraison->get('field_info')->value ?? '')) {
        $livraison->set('field_info', $notes);
        $changes[] = 'notes';
      }
    }
    if ($changes) {
      $this->saveWithLog($livraison, 'Livraison modifiée : ' . implode(', ', $changes), $user);
    }
    return new JsonResponse(['status' => TRUE, 'livraison' => $this->livraisonSummary($livraison, TRUE)]);
  }

  /**
   * Retire une commande d'une fiche livraison. Avec revert_status, une
   * commande encore « chez le livreur » repasse « à envoyer »
   * (boutique Sortie, sur commande Reçue à Mada).
   *
   * POST /api_solutions/api/v2/mz_eroso/livraison/remove_order
   * {nid, order_nid, revert_status: true}
   */
  public function removeOrder(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $user = $this->authenticate($request);
    $body = json_decode((string) $request->getContent(), TRUE) ?: [];
    $livraison = $this->loadLivraison((int) ($body['nid'] ?? 0));
    $order_nid = (int) ($body['order_nid'] ?? 0);
    if (!$livraison) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Livraison introuvable.'], 404);
    }
    if (!$this->detachOrder($livraison, $order_nid)) {
      return new JsonResponse(['status' => FALSE, 'message' => "Cette commande n'est pas dans la livraison."], 400);
    }
    $this->saveWithLog($livraison, 'Commande #' . $order_nid . ' retirée', $user);

    $reverted = FALSE;
    if (!empty($body['revert_status'])) {
      $reverted = $this->revertOrderStatus($order_nid, (int) $livraison->id(), $user);
    }
    return new JsonResponse([
      'status' => TRUE,
      'reverted' => $reverted,
      'livraison' => $this->livraisonSummary($livraison, TRUE),
    ]);
  }

  /**
   * Passe une commande à un autre livreur : elle quitte cette fiche et une
   * nouvelle fiche (1 colis) est créée pour l'autre livreur.
   *
   * POST /api_solutions/api/v2/mz_eroso/livraison/move_order
   * {nid, order_nid, livreur_id | livreur_nom, livreur_telephone?}
   */
  public function moveOrder(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $user = $this->authenticate($request);
    $body = json_decode((string) $request->getContent(), TRUE) ?: [];
    $livraison = $this->loadLivraison((int) ($body['nid'] ?? 0));
    $order_nid = (int) ($body['order_nid'] ?? 0);
    if (!$livraison) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Livraison introuvable.'], 404);
    }
    $target = $this->resolveLivreur((int) ($body['livreur_id'] ?? 0), trim((string) ($body['livreur_nom'] ?? '')), trim((string) ($body['livreur_telephone'] ?? '')));
    if (!$target) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Choisissez le nouveau livreur.'], 400);
    }
    $current = $livraison->hasField('field_livreur') ? (int) ($livraison->get('field_livreur')->target_id ?? 0) : 0;
    if ($current === (int) $target->id()) {
      return new JsonResponse(['status' => FALSE, 'message' => 'La commande est déjà chez ce livreur.'], 400);
    }
    if (!$this->detachOrder($livraison, $order_nid)) {
      return new JsonResponse(['status' => FALSE, 'message' => "Cette commande n'est pas dans la livraison."], 400);
    }

    try {
      $storage = $this->entityTypeManager()->getStorage('node');
      $new = $storage->create([
        'type' => 'livraison',
        'title' => 'Livraison ' . $target->label() . ' – ' . date('d/m/Y H:i'),
        'uid' => $user ? (int) $user->id() : 0,
        'status' => 1,
        'field_nombre_colis' => 1,
        'field_info' => 'Transférée depuis la livraison #' . $livraison->id() . ' (' . ($livraison->get('field_livreur_nom')->value ?? '') . ')',
        'field_livraison_orders' => [['target_id' => $order_nid]],
      ]);
      $this->applyLivreur($new, $target);
      $new->save();
      $this->saveWithLog($livraison, 'Commande #' . $order_nid . ' transférée au livreur ' . $target->label() . ' (livraison #' . $new->id() . ')', $user);
    }
    catch (\Throwable $e) {
      $this->getLogger('mz_eroso_v2')->error('livraison move: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => 'Erreur lors du transfert.'], 500);
    }

    return new JsonResponse([
      'status' => TRUE,
      'livraison' => $this->livraisonSummary($livraison, TRUE),
      'new_livraison' => $this->livraisonSummary($new, TRUE),
    ]);
  }

  /**
   * Ajoute des commandes à une fiche livraison existante. Les commandes
   * « à envoyer » passent chez le livreur ; le nombre de colis augmente
   * du nombre de commandes ajoutées.
   *
   * POST /api_solutions/api/v2/mz_eroso/livraison/add_orders
   * {nid, items: [{space, nid}]}
   */
  public function addOrders(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $user = $this->authenticate($request);
    $body = json_decode((string) $request->getContent(), TRUE) ?: [];
    $livraison = $this->loadLivraison((int) ($body['nid'] ?? 0));
    if (!$livraison) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Livraison introuvable.'], 404);
    }
    if (empty($body['items']) || !is_array($body['items'])) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Aucune commande sélectionnée.'], 400);
    }

    $storage = $this->entityTypeManager()->getStorage('node');
    $present = array_map(static fn ($i) => (int) ($i['target_id'] ?? 0), $livraison->get('field_livraison_orders')->getValue());
    $added = [];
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
      if (in_array($nid, $present, TRUE)) {
        continue;
      }
      $present[] = $nid;
      $livraison->get('field_livraison_orders')->appendItem(['target_id' => $nid]);
      $added[] = [$space, $node];
    }
    if (!$added) {
      return new JsonResponse(['status' => !$errors, 'message' => $errors ? 'Aucune commande ajoutée.' : 'Commandes déjà dans la livraison.', 'errors' => $errors, 'livraison' => $this->livraisonSummary($livraison, TRUE)]);
    }
    $colis = (int) ($livraison->get('field_nombre_colis')->value ?? 0);
    $livraison->set('field_nombre_colis', $colis + count($added));
    $this->saveWithLog($livraison, count($added) . ' commande(s) ajoutée(s)', $user);

    $livreur = (string) ($livraison->get('field_livreur_nom')->value ?? '');
    foreach ($added as [$space, $node]) {
      if (!$this->sendOrderToLivreur($space, $node, (int) $livraison->id(), $livreur, $user)) {
        $errors[] = ['nid' => (int) $node->id(), 'space' => $space, 'message' => 'Statut non mis à jour'];
      }
    }

    return new JsonResponse([
      'status' => empty($errors),
      'added' => count($added),
      'errors' => $errors,
      'livraison' => $this->livraisonSummary($livraison, TRUE),
    ]);
  }

  /**
   * Commande « à envoyer » → statut « chez le livreur ». FALSE si l'enregistrement échoue.
   */
  private function sendOrderToLivreur(string $space, $node, int $livraison_nid, string $livreur, $user): bool {
    $def = self::SPACES[$space];
    $field = $def['status_field'];
    if (!$node->hasField($field)) {
      return TRUE;
    }
    $current = (string) ($node->get($field)->value ?? '');
    if (!in_array($current, $def['etapes']['a_envoyer'], TRUE)) {
      return TRUE;
    }
    $target = $def['livraison_status'];
    try {
      $node->set($field, $target);
      if ($space === 'boutique' && $node->hasField('field_status_commande')) {
        $node->set('field_status_commande', 'en_livraison');
      }
      $this->saveWithLog($node, 'Livraison #' . $livraison_nid . ' (' . $livreur . ') : statut « ' . $current . ' » → « ' . $target . ' »', $user);
      return TRUE;
    }
    catch (\Throwable $e) {
      $this->getLogger('mz_eroso_v2')->error('livraison status @nid: @msg', ['@nid' => $node->id(), '@msg' => $e->getMessage()]);
      return FALSE;
    }
  }

  /**
   * Frais de livraison d'une commande (étiquette colis).
   *
   * POST /api_solutions/api/v2/mz_eroso/livraison/set_frais
   * {order_nid, frais}
   */
  public function setFrais(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $user = $this->authenticate($request);
    $body = json_decode((string) $request->getContent(), TRUE) ?: [];
    $nid = (int) ($body['order_nid'] ?? 0);
    $frais = max(0, (int) round((float) ($body['frais'] ?? 0)));
    $order = $nid ? $this->entityTypeManager()->getStorage('node')->load($nid) : NULL;
    if (!$order || !in_array($order->bundle(), ['order_local', 'order_commande'], TRUE)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable.'], 404);
    }
    if (!$order->hasField('field_frais_livraison')) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Champ frais de livraison absent : lancer update.php.'], 500);
    }
    if ((int) ($order->get('field_frais_livraison')->value ?? 0) !== $frais) {
      $order->set('field_frais_livraison', $frais);
      $this->saveWithLog($order, 'Frais de livraison : ' . $frais . ' Ar', $user);
    }
    return new JsonResponse(['status' => TRUE, 'order_nid' => $nid, 'frais' => $frais]);
  }

  /**
   * Données de l'étiquette colis d'une commande (+ livreur de sa dernière livraison).
   *
   * GET /api_solutions/api/v2/mz_eroso/livraison/etiquette?order_nid=123
   */
  public function etiquette(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $nid = (int) $request->query->get('order_nid', 0);
    $order = $nid ? $this->entityTypeManager()->getStorage('node')->load($nid) : NULL;
    if (!$order || !in_array($order->bundle(), ['order_local', 'order_commande'], TRUE)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable.'], 404);
    }
    return new JsonResponse(['status' => TRUE, 'etiquette' => $this->etiquetteData($order)]);
  }

  /**
   * Enregistre les infos de l'étiquette : nom, contact, adresse, frais.
   *
   * POST /api_solutions/api/v2/mz_eroso/livraison/set_etiquette
   * {order_nid, nom, contact, adresse, frais}
   */
  public function setEtiquette(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $user = $this->authenticate($request);
    $body = json_decode((string) $request->getContent(), TRUE) ?: [];
    $nid = (int) ($body['order_nid'] ?? 0);
    $order = $nid ? $this->entityTypeManager()->getStorage('node')->load($nid) : NULL;
    if (!$order || !in_array($order->bundle(), ['order_local', 'order_commande'], TRUE)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Commande introuvable.'], 404);
    }
    $map = [
      'field_colis_nom' => trim((string) ($body['nom'] ?? '')),
      'field_colis_contact' => trim((string) ($body['contact'] ?? '')),
      'field_colis_adresse' => trim((string) ($body['adresse'] ?? '')),
      'field_frais_livraison' => max(0, (int) round((float) ($body['frais'] ?? 0))),
    ];
    $missing = array_filter(array_keys($map), static fn ($f) => !$order->hasField($f));
    if ($missing) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Champs absents (' . implode(', ', $missing) . ') : lancer update.php puis vider les caches.'], 500);
    }
    $changed = FALSE;
    foreach ($map as $field => $value) {
      $current = $order->get($field)->value;
      if ((string) ($current ?? '') !== (string) $value) {
        $order->set($field, $value === '' ? NULL : $value);
        $changed = TRUE;
      }
    }
    if ($changed) {
      $this->saveWithLog($order, 'Étiquette colis mise à jour (frais ' . $map['field_frais_livraison'] . ' Ar)', $user);
    }
    return new JsonResponse(['status' => TRUE, 'etiquette' => $this->etiquetteData($order)]);
  }

  private function etiquetteData($order): array {
    $space = $order->bundle() === 'order_local' ? 'boutique' : 'commande';
    $client = '';
    $client_contact = '';
    $client_adresse = '';
    if ($order->hasField('field_client') && !$order->get('field_client')->isEmpty()) {
      $ref = $order->get('field_client')->entity;
      if ($ref) {
        $client = (string) $ref->label();
        $client_contact = $this->firstFieldValue($ref, ['field_telephone', 'field_phone', 'field_contact', 'field_tel']);
        $client_adresse = $this->firstFieldValue($ref, ['field_adresse', 'field_address', 'field_lieu']);
      }
    }
    $lines = [];
    if ($order->hasField('field_carts')) {
      foreach ($order->get('field_carts')->referencedEntities() as $cart) {
        $product = ($cart->hasField('field_product_id') && !$cart->get('field_product_id')->isEmpty()) ? $cart->get('field_product_id')->entity : NULL;
        $lines[] = [
          'title' => $product ? (string) $product->label() : (string) $cart->label(),
          'qty' => $cart->hasField('field_quantite') ? (float) ($cart->get('field_quantite')->value ?? 0) : 0,
          'total' => $cart->hasField('field_total') ? (float) ($cart->get('field_total')->value ?? 0) : 0,
          'created' => (int) $cart->getCreatedTime(),
        ];
      }
    }
    $livraison = NULL;
    $db = \Drupal::database();
    if ($db->schema()->tableExists('node__field_livraison_orders')) {
      $lnid = $db->select('node__field_livraison_orders', 'lo')
        ->fields('lo', ['entity_id'])
        ->condition('lo.field_livraison_orders_target_id', (int) $order->id())
        ->condition('lo.deleted', 0)
        ->orderBy('lo.entity_id', 'DESC')
        ->range(0, 1)
        ->execute()->fetchField();
      $l = $lnid ? $this->loadLivraison((int) $lnid) : NULL;
      if ($l) {
        $livraison = [
          'nid' => (int) $l->id(),
          'livreur_nom' => (string) ($l->get('field_livreur_nom')->value ?? ''),
          'livreur_telephone' => (string) ($l->get('field_livreur_telephone')->value ?? ''),
          'date_livraison' => self::livraisonDate($l),
        ];
      }
    }
    $val = static fn ($f) => $order->hasField($f) ? (string) ($order->get($f)->value ?? '') : '';
    return [
      'nid' => (int) $order->id(),
      'space' => $space,
      'title' => (string) $order->label(),
      'status' => $val(self::SPACES[$space]['status_field']),
      'total' => $order->hasField('field_total') ? (float) ($order->get('field_total')->value ?? 0) : 0.0,
      'avance' => (float) $val('field_avance'),
      'notes' => $val('field_info'),
      'client_name' => $client,
      'client_contact' => $client_contact,
      'client_adresse' => $client_adresse,
      'colis_nom' => $val('field_colis_nom'),
      'colis_contact' => $val('field_colis_contact'),
      'colis_adresse' => $val('field_colis_adresse'),
      'frais_livraison' => (int) $val('field_frais_livraison'),
      'fields_ready' => $order->hasField('field_frais_livraison') && $order->hasField('field_colis_nom'),
      'lines' => $lines,
      'livraison' => $livraison,
    ];
  }

  private function firstFieldValue($entity, array $names): string {
    foreach ($names as $name) {
      if ($entity->hasField($name) && !$entity->get($name)->isEmpty()) {
        $v = $entity->get($name)->value;
        if ($v !== NULL && $v !== '') {
          return (string) $v;
        }
      }
    }
    return '';
  }

  private function loadLivraison(int $nid) {
    $node = $nid ? $this->entityTypeManager()->getStorage('node')->load($nid) : NULL;
    return $node && $node->bundle() === 'livraison' ? $node : NULL;
  }

  private function applyLivreur($livraison, $livreur): void {
    $livraison->set('field_livreur_nom', (string) $livreur->label());
    $livraison->set('field_livreur_telephone', (string) ($livreur->get('field_livreur_telephone')->value ?? ''));
    if ($livraison->hasField('field_livreur')) {
      $livraison->set('field_livreur', (int) $livreur->id());
    }
  }

  /**
   * Enlève la commande de field_livraison_orders et retire 1 colis.
   */
  private function detachOrder($livraison, int $order_nid): bool {
    $items = $livraison->get('field_livraison_orders')->getValue();
    $kept = array_values(array_filter($items, static fn ($i) => (int) ($i['target_id'] ?? 0) !== $order_nid));
    if (!$order_nid || count($kept) === count($items)) {
      return FALSE;
    }
    $livraison->set('field_livraison_orders', $kept);
    $colis = (int) ($livraison->get('field_nombre_colis')->value ?? 0);
    $livraison->set('field_nombre_colis', max(0, $colis - 1));
    return TRUE;
  }

  private function revertOrderStatus(int $order_nid, int $livraison_nid, $user): bool {
    $order = $this->entityTypeManager()->getStorage('node')->load($order_nid);
    if (!$order) {
      return FALSE;
    }
    $space = $order->bundle() === 'order_local' ? 'boutique' : ($order->bundle() === 'order_commande' ? 'commande' : NULL);
    if (!$space) {
      return FALSE;
    }
    $def = self::SPACES[$space];
    $field = $def['status_field'];
    $current = $order->hasField($field) ? (string) ($order->get($field)->value ?? '') : '';
    if (!in_array($current, $def['etapes']['en_cours'], TRUE)) {
      return FALSE;
    }
    $target = $def['etapes']['a_envoyer'][0];
    $order->set($field, $target);
    if ($space === 'boutique' && $order->hasField('field_status_commande')) {
      $order->set('field_status_commande', 'sortie');
    }
    $this->saveWithLog($order, 'Retirée de la livraison #' . $livraison_nid . ' : statut « ' . $current . ' » → « ' . $target . ' »', $user);
    return TRUE;
  }

  private function saveWithLog($node, string $message, $user): void {
    if ($node->getEntityType()->isRevisionable()) {
      $node->setNewRevision(TRUE);
      $node->setRevisionLogMessage($message);
      if ($user) {
        $node->setRevisionUserId((int) $user->id());
      }
    }
    $node->save();
  }

  /**
   * Livreurs avec leurs chiffres (livraisons, colis, commandes en cours).
   *
   * GET /api_solutions/api/v2/mz_eroso/livreurs?actifs=1
   */
  public function livreurs(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    if (!$this->entityTypeManager()->getStorage('node_type')->load('livreur')) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Type de contenu « livreur » absent : lancer update.php / drush updb.', 'rows' => []], 500);
    }
    $storage = $this->entityTypeManager()->getStorage('node');
    $nids = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'livreur')->sort('title', 'ASC')->execute();
    $stats = $this->livreurStats();
    $only_active = (bool) $request->query->get('actifs', FALSE);

    $rows = [];
    foreach ($storage->loadMultiple($nids) as $node) {
      $row = $this->livreurRow($node, $stats);
      if ($only_active && !$row['actif']) {
        continue;
      }
      $rows[] = $row;
    }
    return new JsonResponse(['status' => TRUE, 'total' => count($rows), 'rows' => $rows]);
  }

  /**
   * Un livreur + ses commandes en cours (colis chez lui).
   *
   * GET /api_solutions/api/v2/mz_eroso/livreurs/detail?nid=123
   */
  public function livreurDetail(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $nid = (int) $request->query->get('nid', 0);
    $node = $nid ? $this->entityTypeManager()->getStorage('node')->load($nid) : NULL;
    if (!$node || $node->bundle() !== 'livreur') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Livreur introuvable.'], 404);
    }
    $stats = $this->livreurStats();
    $en_cours = array_values($stats['orders'][$nid] ?? []);
    // Client, téléphone, articles, avance, étiquette : pour la recherche.
    $storage = $this->entityTypeManager()->getStorage('node');
    $nodes = $en_cours ? $storage->loadMultiple(array_column($en_cours, 'nid')) : [];
    foreach ($en_cours as &$row) {
      if (isset($nodes[$row['nid']])) {
        $row += $this->orderDetailFields($nodes[$row['nid']]);
      }
    }
    unset($row);
    return new JsonResponse([
      'status' => TRUE,
      'livreur' => $this->livreurRow($node, $stats),
      'en_cours' => $en_cours,
    ]);
  }

  /**
   * Date Y-m-d valide, sinon NULL.
   */
  private static function validDate($value): ?string {
    $value = trim((string) $value);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
      return NULL;
    }
    return $value;
  }

  /**
   * Date de livraison d'une fiche (Y-m-d) : le champ, sinon la date de création.
   */
  private static function livraisonDate($livraison): string {
    if ($livraison->hasField('field_date_livraison') && !$livraison->get('field_date_livraison')->isEmpty()) {
      return (string) $livraison->get('field_date_livraison')->value;
    }
    return date('Y-m-d', (int) $livraison->getCreatedTime());
  }

  /**
   * Détails d'une commande pour l'affichage / la recherche : client,
   * téléphone, adresse, lignes, frais, notes, avance, étiquette (colis).
   */
  private function orderDetailFields($order): array {
    $val = static fn (string $field) => $order->hasField($field) ? (string) ($order->get($field)->value ?? '') : '';
    $client = '';
    $client_contact = '';
    $client_adresse = '';
    if ($order->hasField('field_client') && !$order->get('field_client')->isEmpty()) {
      $ref = $order->get('field_client')->entity;
      $client = $ref ? (string) $ref->label() : '';
      if ($ref) {
        $client_contact = $this->firstFieldValue($ref, ['field_telephone', 'field_phone', 'field_contact', 'field_tel']);
        $client_adresse = $this->firstFieldValue($ref, ['field_adresse', 'field_address', 'field_lieu']);
      }
    }
    $lines = [];
    if ($order->hasField('field_carts')) {
      foreach ($order->get('field_carts')->referencedEntities() as $cart) {
        $product = ($cart->hasField('field_product_id') && !$cart->get('field_product_id')->isEmpty()) ? $cart->get('field_product_id')->entity : NULL;
        $lines[] = [
          'title' => $product ? (string) $product->label() : (string) $cart->label(),
          'qty' => $cart->hasField('field_quantite') ? (float) ($cart->get('field_quantite')->value ?? 0) : 0,
          'total' => $cart->hasField('field_total') ? (float) ($cart->get('field_total')->value ?? 0) : 0,
          'created' => (int) $cart->getCreatedTime(),
        ];
      }
    }
    return [
      'client_name' => $client,
      'client_contact' => $client_contact,
      'client_adresse' => $client_adresse,
      'lines' => $lines,
      'frais_livraison' => (int) $val('field_frais_livraison'),
      'has_frais_field' => $order->hasField('field_frais_livraison'),
      'notes' => $val('field_info'),
      'avance' => (float) $val('field_avance'),
      'colis_nom' => $val('field_colis_nom'),
      'colis_contact' => $val('field_colis_contact'),
      'colis_adresse' => $val('field_colis_adresse'),
    ];
  }

  /**
   * Crée ou modifie un livreur.
   *
   * POST /api_solutions/api/v2/mz_eroso/livreurs/save
   * {nid?, nom, telephone, notes, actif}
   */
  public function saveLivreur(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    if (!$this->entityTypeManager()->getStorage('node_type')->load('livreur')) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Type de contenu « livreur » absent : lancer update.php / drush updb.'], 500);
    }
    $user = $this->authenticate($request);
    $body = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($body)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Requête invalide.'], 400);
    }
    $nom = trim((string) ($body['nom'] ?? ''));
    if ($nom === '') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Le nom du livreur est obligatoire.'], 400);
    }
    $storage = $this->entityTypeManager()->getStorage('node');
    $nid = (int) ($body['nid'] ?? 0);

    // Pas deux livreurs avec le même nom.
    $dupes = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'livreur')->condition('title', $nom)->execute();
    unset($dupes[$nid]);
    if ($dupes) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Un livreur porte déjà ce nom.'], 409);
    }

    if ($nid) {
      $node = $storage->load($nid);
      if (!$node || $node->bundle() !== 'livreur') {
        return new JsonResponse(['status' => FALSE, 'message' => 'Livreur introuvable.'], 404);
      }
    }
    else {
      $node = $storage->create(['type' => 'livreur', 'uid' => $user ? (int) $user->id() : 0, 'status' => 1]);
    }
    $node->set('title', $nom);
    $node->set('field_livreur_telephone', trim((string) ($body['telephone'] ?? '')));
    if ($node->hasField('field_info')) {
      $node->set('field_info', trim((string) ($body['notes'] ?? '')));
    }
    if ($node->hasField('field_livreur_actif')) {
      $node->set('field_livreur_actif', array_key_exists('actif', $body) ? (int) (bool) $body['actif'] : 1);
    }
    try {
      $node->save();
    }
    catch (\Throwable $e) {
      $this->getLogger('mz_eroso_v2')->error('livreur save: @msg', ['@msg' => $e->getMessage()]);
      return new JsonResponse(['status' => FALSE, 'message' => "Erreur à l'enregistrement du livreur."], 500);
    }
    return new JsonResponse(['status' => TRUE, 'livreur' => $this->livreurRow($node, $this->livreurStats())]);
  }

  /**
   * Livreur choisi dans la liste, ou retrouvé / créé à partir du nom saisi.
   */
  private function resolveLivreur(int $id, string $nom, string $telephone) {
    if (!$this->entityTypeManager()->getStorage('node_type')->load('livreur')) {
      return NULL;
    }
    $storage = $this->entityTypeManager()->getStorage('node');
    if ($id) {
      $node = $storage->load($id);
      return $node && $node->bundle() === 'livreur' ? $node : NULL;
    }
    if ($nom === '') {
      return NULL;
    }
    $nids = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'livreur')->condition('title', $nom)->range(0, 1)->execute();
    if ($nids) {
      return $storage->load(reset($nids));
    }
    try {
      $node = $storage->create([
        'type' => 'livreur',
        'title' => $nom,
        'status' => 1,
        'field_livreur_telephone' => $telephone,
        'field_livreur_actif' => 1,
      ]);
      $node->save();
      return $node;
    }
    catch (\Throwable $e) {
      $this->getLogger('mz_eroso_v2')->error('livreur auto-create: @msg', ['@msg' => $e->getMessage()]);
      return NULL;
    }
  }

  private function livraisonHasLivreurField(): bool {
    return \Drupal::database()->schema()->tableExists('node__field_livreur');
  }

  private function livreurRow($node, array $stats): array {
    $nid = (int) $node->id();
    $s = $stats['totals'][$nid] ?? [];
    return [
      'nid' => $nid,
      'nom' => (string) $node->label(),
      'telephone' => (string) ($node->get('field_livreur_telephone')->value ?? ''),
      'notes' => $node->hasField('field_info') ? (string) ($node->get('field_info')->value ?? '') : '',
      'actif' => $node->hasField('field_livreur_actif') ? (bool) ($node->get('field_livreur_actif')->value ?? TRUE) : TRUE,
      'livraisons' => (int) ($s['livraisons'] ?? 0),
      'colis_total' => (int) ($s['colis'] ?? 0),
      'derniere_livraison' => (int) ($s['last'] ?? 0),
      'en_cours_commandes' => (int) ($s['en_cours'] ?? 0),
      'en_cours_montant' => (float) ($s['en_cours_montant'] ?? 0),
    ];
  }

  /**
   * Chiffres par livreur. Une commande compte pour le livreur de sa
   * dernière fiche livraison ; « en cours » = encore chez le livreur
   * (boutique Envoi livreur, sur commande En livraison).
   */
  private function livreurStats(): array {
    $out = ['totals' => [], 'orders' => []];
    $db = \Drupal::database();
    $schema = $db->schema();
    if (!$this->livraisonHasLivreurField()) {
      return $out;
    }

    $q = $db->select('node__field_livreur', 'fl');
    $q->innerJoin('node_field_data', 'l', 'l.nid = fl.entity_id AND l.default_langcode = 1');
    $q->condition('fl.bundle', 'livraison');
    $q->condition('fl.deleted', 0);
    $q->addField('fl', 'field_livreur_target_id', 'lid');
    $q->addExpression('COUNT(DISTINCT l.nid)', 'cnt');
    $q->addExpression('MAX(l.created)', 'last');
    $q->groupBy('fl.field_livreur_target_id');
    foreach ($q->execute() as $r) {
      $out['totals'][(int) $r->lid] = ['livraisons' => (int) $r->cnt, 'last' => (int) $r->last, 'colis' => 0, 'en_cours' => 0, 'en_cours_montant' => 0.0];
    }
    if ($schema->tableExists('node__field_nombre_colis')) {
      $q = $db->select('node__field_livreur', 'fl');
      $q->innerJoin('node__field_nombre_colis', 'c', 'c.entity_id = fl.entity_id AND c.deleted = 0');
      $q->condition('fl.bundle', 'livraison');
      $q->condition('fl.deleted', 0);
      $q->addField('fl', 'field_livreur_target_id', 'lid');
      $q->addExpression('SUM(c.field_nombre_colis_value)', 'colis');
      $q->groupBy('fl.field_livreur_target_id');
      foreach ($q->execute() as $r) {
        if (isset($out['totals'][(int) $r->lid])) {
          $out['totals'][(int) $r->lid]['colis'] = (int) $r->colis;
        }
      }
    }

    // Dernière fiche (donc dernier livreur) de chaque commande.
    $q = $db->select('node__field_livraison_orders', 'lo');
    $q->innerJoin('node__field_livreur', 'fl', 'fl.entity_id = lo.entity_id AND fl.deleted = 0');
    $q->innerJoin('node_field_data', 'l', 'l.nid = lo.entity_id AND l.default_langcode = 1');
    $q->condition('lo.deleted', 0);
    $q->addField('lo', 'field_livraison_orders_target_id', 'onid');
    $q->addField('fl', 'field_livreur_target_id', 'lid');
    $q->addField('l', 'nid', 'livraison_nid');
    $q->addField('l', 'created', 'livraison_created');
    $q->orderBy('l.created', 'ASC');
    $q->orderBy('l.nid', 'ASC');
    $last = [];
    foreach ($q->execute() as $r) {
      $last[(int) $r->onid] = ['lid' => (int) $r->lid, 'livraison_nid' => (int) $r->livraison_nid, 'livraison_created' => (int) $r->livraison_created];
    }
    if (!$last) {
      return $out;
    }

    foreach (self::SPACES as $space => $def) {
      $q = $db->select('node_field_data', 'n');
      $q->condition('n.type', $def['bundle']);
      $q->condition('n.default_langcode', 1);
      $q->condition('n.nid', array_keys($last), 'IN');
      $q->innerJoin('node__' . $def['status_field'], 's', 's.entity_id = n.nid AND s.deleted = 0');
      $q->condition('s.' . $def['status_field'] . '_value', $def['etapes']['en_cours'], 'IN');
      $q->leftJoin('node__field_total', 't', 't.entity_id = n.nid AND t.deleted = 0');
      $q->addField('n', 'nid');
      $q->addField('n', 'title');
      $q->addField('n', 'created');
      $q->addField('t', 'field_total_value', 'total');
      $q->addField('s', $def['status_field'] . '_value', 'status');
      if ($schema->tableExists('node__field_info')) {
        $q->leftJoin('node__field_info', 'fi', 'fi.entity_id = n.nid AND fi.deleted = 0');
        $q->addField('fi', 'field_info_value', 'notes');
      }
      foreach ($q->execute() as $r) {
        $onid = (int) $r->nid;
        $lid = $last[$onid]['lid'];
        $status = (string) $r->status;
        $total = (float) ($r->total ?? 0);
        $out['orders'][$lid][$space . '-' . $onid] = [
          'nid' => $onid,
          'space' => $space,
          'title' => (string) $r->title,
          'created' => (int) $r->created,
          'total' => $total,
          'status' => $def['aliases'][$status] ?? $status,
          'notes' => isset($r->notes) ? (string) $r->notes : '',
          'livraison_nid' => $last[$onid]['livraison_nid'],
          'livraison_created' => $last[$onid]['livraison_created'],
        ];
        if (!isset($out['totals'][$lid])) {
          $out['totals'][$lid] = ['livraisons' => 0, 'last' => 0, 'colis' => 0, 'en_cours' => 0, 'en_cours_montant' => 0.0];
        }
        $out['totals'][$lid]['en_cours']++;
        $out['totals'][$lid]['en_cours_montant'] += $total;
      }
    }
    return $out;
  }

  protected function denyUnlessStaff(Request $request): ?JsonResponse {
    $user = $this->authenticate($request);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    $roles = $user->getRoles();
    if (!in_array('administrator', $roles, TRUE) && !in_array('content_editor', $roles, TRUE)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Accès non autorisé.'], 403);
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
