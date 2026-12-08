<?php

namespace Drupal\mz_eroso_v2\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\mz_eroso_v2\Traits\RevisionLogTrait;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Page publique « Trouver mon produit » : recherche IA (photo + texte),
 * calcul du prix (vente, transport, frais %, livraison Tana) et demande
 * d'achat (« Demande web »).
 *
 * Public (sans connexion) :
 *   POST public_find/search   multipart image? + text? + quantity + mode
 *   GET  public_find/price    ?nid=&quantity=&mode=avion|bateau
 *   POST public_find/order    JSON {nid, quantity, mode, nom, telephone, adresse, notes, website}
 * Admin (jeton API) :
 *   GET|POST public_find/settings
 *   POST     public_find/estimate {tids: []}
 *   GET      public_find/demandes
 *   POST     public_find/demandes/action {space, nid, action: confirm|cancel}
 *
 * Réglages stockés dans l'état Drupal (clé self::STATE_KEY).
 */
class PublicFindController extends ControllerBase {

  use RevisionLogTrait;

  private const STATE_KEY = 'mz_eroso_v2.public_pricing';
  private const DAILY_KEY = 'mz_eroso_v2.public_find_ai_daily';
  private const STATUS_DEMANDE = 'demande_web';
  private const MAX_QTY = 20;
  private const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

  private const DEFAULTS = [
    'livraison_tana' => 0,
    'avion_prix_kg' => 0,
    'bateau_prix_m3' => 0,
    'pourcentage' => 0,
    'pourcentage_label' => 'Frais de service',
    'pourcentage_boutique' => FALSE,
    'pourcentage_commande' => TRUE,
    'search_per_hour' => 15,
    'orders_per_hour' => 5,
    'ai_daily_max' => 300,
    'categories' => [],
  ];

  private const SPACES = [
    'boutique' => ['bundle' => 'order_local', 'status_field' => 'field_status_local', 'confirm_status' => 'sortie'],
    'commande' => ['bundle' => 'order_commande', 'status_field' => 'field_status_commande', 'confirm_status' => 'draft'],
  ];

  /* ===================================================================
   * Public endpoints
   * ================================================================= */

  /**
   * Recherche IA : photo et/ou texte → 5 meilleurs produits avec prix.
   */
  public function search(Request $request): JsonResponse {
    $settings = $this->settings();
    $flood = \Drupal::flood();
    $limit = max(1, (int) $settings['search_per_hour']);
    if (!$flood->isAllowed('mz_eroso_v2.public_find_search', $limit, 3600)) {
      return $this->error('Trop de recherches. Réessayez dans une heure.', 429);
    }

    $text = trim((string) $request->request->get('text', ''));
    if (mb_strlen($text) > 300) {
      $text = mb_substr($text, 0, 300);
    }
    $quantity = $this->quantity($request->request->get('quantity', 1));
    $mode = $this->mode($request->request->get('mode', 'avion'));

    try {
      [$binary, $mime] = $this->extractImage($request);
    }
    catch (\InvalidArgumentException $e) {
      return $this->error($e->getMessage(), 400);
    }
    if ($binary === '' && mb_strlen($text) < 2) {
      return $this->error('Ajoutez une photo ou décrivez le produit.', 400);
    }
    if (!\Drupal::hasService('mz_api_integration.client')) {
      return $this->error('Recherche IA indisponible.', 503);
    }

    $flood->register('mz_eroso_v2.public_find_search', 3600);

    $cache_id = 'mz_eroso_v2:public_find:' . sha1($binary . '|' . mb_strtolower($text));
    $cached = \Drupal::cache()->get($cache_id);
    if ($cached) {
      $result = $cached->data;
    }
    else {
      try {
        $result = $this->runAiSearch($binary, $mime, $text, $settings);
      }
      catch (\RuntimeException $e) {
        \Drupal::logger('mz_eroso_v2')->warning('public_find search: @msg', ['@msg' => $e->getMessage()]);
        return $this->error($e->getMessage(), 502);
      }
      \Drupal::cache()->set($cache_id, $result, \Drupal::time()->getRequestTime() + 86400);
    }

    $rows = [];
    foreach ($result['picked'] as $pick) {
      $node = Node::load($pick['nid']);
      if (!$node instanceof NodeInterface || !$this->isAvailable($node)) {
        continue;
      }
      $row = $this->publicProduct($node);
      $row['score'] = $pick['score'];
      $row['reason'] = $pick['reason'];
      $row['price'] = $this->price($node, $quantity, $mode, $settings);
      $rows[] = $row;
    }

    return new JsonResponse([
      'status' => TRUE,
      'understood' => $result['understood'],
      'quantity' => $quantity,
      'mode' => $mode,
      'total' => count($rows),
      'rows' => $rows,
      'options' => $this->publicOptions($settings),
      'message' => $rows ? NULL : 'Aucun produit ne correspond. Essayez une autre photo ou d\'autres mots.',
    ]);
  }

  /**
   * Prix d'un produit pour une quantité / un mode (sans IA).
   */
  public function priceEndpoint(Request $request): JsonResponse {
    $nid = (int) $request->query->get('nid', 0);
    $node = $nid > 0 ? Node::load($nid) : NULL;
    if (!$node instanceof NodeInterface || !$this->isAvailable($node)) {
      return $this->error('Produit introuvable.', 404);
    }
    $settings = $this->settings();
    return new JsonResponse([
      'status' => TRUE,
      'price' => $this->price($node, $this->quantity($request->query->get('quantity', 1)), $this->mode($request->query->get('mode', 'avion')), $settings),
      'options' => $this->publicOptions($settings),
    ]);
  }

  /**
   * Bouton « Acheter » : crée une commande au statut « Demande web ».
   */
  public function order(Request $request): JsonResponse {
    if ($request->getMethod() !== 'POST') {
      return $this->error('POST required', 405);
    }
    $body = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($body)) {
      return $this->error('Données invalides.', 400);
    }

    // Champ caché anti-robot : un humain le laisse vide.
    if (trim((string) ($body['website'] ?? '')) !== '') {
      return new JsonResponse(['status' => TRUE, 'message' => 'Demande envoyée.']);
    }

    $settings = $this->settings();
    $flood = \Drupal::flood();
    if (!$flood->isAllowed('mz_eroso_v2.public_find_order', max(1, (int) $settings['orders_per_hour']), 3600)) {
      return $this->error('Trop de demandes. Réessayez dans une heure.', 429);
    }

    $nom = $this->cleanText($body['nom'] ?? '', 80);
    $telephone = preg_replace('/[\s.\-]/', '', (string) ($body['telephone'] ?? ''));
    $adresse = $this->cleanText($body['adresse'] ?? '', 255);
    $notes = $this->cleanText($body['notes'] ?? '', 500);
    $quantity = $this->quantity($body['quantity'] ?? 1);
    $mode = $this->mode($body['mode'] ?? 'avion');

    $errors = [];
    if (mb_strlen($nom) < 2) {
      $errors[] = 'Nom obligatoire.';
    }
    if (!preg_match('/^(\+?261|0)3[2-9]\d{7}$/', $telephone)) {
      $errors[] = 'Téléphone invalide (ex. 034 12 345 67).';
    }
    if (mb_strlen($adresse) < 5) {
      $errors[] = 'Adresse de livraison obligatoire (Tana).';
    }
    $node = Node::load((int) ($body['nid'] ?? 0));
    if (!$node instanceof NodeInterface || !$this->isAvailable($node)) {
      $errors[] = 'Produit indisponible.';
    }
    elseif ($node->bundle() === 'product') {
      $stock = (int) ($node->get('field_quantite_disponible')->value ?? 0);
      if ($quantity > $stock) {
        $errors[] = 'Stock insuffisant (disponible : ' . $stock . ').';
      }
    }
    if ($errors) {
      return new JsonResponse(['status' => FALSE, 'message' => implode(' ', $errors), 'errors' => $errors], 422);
    }

    $flood->register('mz_eroso_v2.public_find_order', 3600);
    $price = $this->price($node, $quantity, $mode, $settings);
    if ($price['prix_sur_devis']) {
      return $this->error('Prix non disponible pour ce produit, contactez-nous.', 422);
    }

    try {
      $order = $this->createDemande($node, $quantity, $price, $nom, $telephone, $adresse, $notes);
    }
    catch (\Throwable $e) {
      \Drupal::logger('mz_eroso_v2')->error('public_find order: @msg', ['@msg' => $e->getMessage()]);
      return $this->error('Erreur lors de l\'enregistrement. Réessayez.', 500);
    }

    return new JsonResponse([
      'status' => TRUE,
      'message' => 'Merci ! Votre demande est envoyée. Nous vous appelons pour confirmer.',
      'reference' => (int) $order->id(),
      'price' => $price,
    ]);
  }

  /* ===================================================================
   * Admin endpoints
   * ================================================================= */

  /**
   * GET : réglages + catégories (avec estimations). POST : enregistre.
   */
  public function settingsEndpoint(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessAdmin($request)) {
      return $denied;
    }
    $settings = $this->settings();

    if ($request->getMethod() === 'POST') {
      $body = json_decode((string) $request->getContent(), TRUE);
      if (!is_array($body)) {
        return $this->error('Données invalides.', 400);
      }
      foreach (['livraison_tana', 'avion_prix_kg', 'bateau_prix_m3', 'search_per_hour', 'orders_per_hour', 'ai_daily_max'] as $key) {
        if (isset($body[$key])) {
          $settings[$key] = max(0, (int) $body[$key]);
        }
      }
      if (isset($body['pourcentage'])) {
        $settings['pourcentage'] = max(0, min(100, round((float) $body['pourcentage'], 2)));
      }
      if (isset($body['pourcentage_label'])) {
        $settings['pourcentage_label'] = $this->cleanText($body['pourcentage_label'], 60) ?: self::DEFAULTS['pourcentage_label'];
      }
      foreach (['pourcentage_boutique', 'pourcentage_commande'] as $key) {
        if (isset($body[$key])) {
          $settings[$key] = (bool) $body[$key];
        }
      }
      if (isset($body['categories']) && is_array($body['categories'])) {
        foreach ($body['categories'] as $cat) {
          $tid = (int) ($cat['tid'] ?? 0);
          if ($tid < 1) {
            continue;
          }
          $old = $settings['categories'][$tid] ?? [];
          $poids = max(0, round((float) ($cat['poids_kg'] ?? 0), 3));
          $volume = max(0, round((float) ($cat['volume_m3'] ?? 0), 4));
          $changed = ($old['poids_kg'] ?? NULL) != $poids || ($old['volume_m3'] ?? NULL) != $volume;
          $settings['categories'][$tid] = [
            'poids_kg' => $poids,
            'volume_m3' => $volume,
            'note' => $this->cleanText($cat['note'] ?? ($old['note'] ?? ''), 200),
            'source' => $changed ? 'manuel' : ($old['source'] ?? 'manuel'),
            'updated' => $changed ? date('Y-m-d') : ($old['updated'] ?? date('Y-m-d')),
          ];
        }
      }
      \Drupal::state()->set(self::STATE_KEY, $settings);
    }

    return new JsonResponse([
      'status' => TRUE,
      'settings' => array_diff_key($settings, ['categories' => TRUE]),
      'categories' => $this->categoryRows($settings),
      'ai_today' => $this->aiUsedToday(),
    ]);
  }

  /**
   * POST {tids: [..]} : l'IA estime poids (kg) et volume (m³) par article.
   */
  public function estimate(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessAdmin($request)) {
      return $denied;
    }
    if (!\Drupal::hasService('mz_api_integration.client')) {
      return $this->error('IA indisponible.', 503);
    }
    $body = json_decode((string) $request->getContent(), TRUE);
    $tids = array_slice(array_values(array_filter(array_map('intval', (array) ($body['tids'] ?? [])))), 0, 10);
    if (!$tids) {
      return $this->error('Choisissez au moins une catégorie.', 400);
    }

    $terms = $this->entityTypeManager()->getStorage('taxonomy_term')->loadMultiple($tids);
    $lines = [];
    foreach ($terms as $term) {
      $titles = $this->sampleTitles((int) $term->id());
      $lines[] = [
        'tid' => (int) $term->id(),
        'categorie' => $term->label(),
        'exemples' => $titles,
      ];
    }
    if (!$lines) {
      return $this->error('Catégories introuvables.', 404);
    }

    $prompt = "Tu aides une boutique à Madagascar qui importe des produits de Chine (fret avion au kg, bateau au m³).\n"
      . "Pour chaque catégorie ci-dessous, estime le poids moyen d'UN article emballé (kg) et son volume emballé (m³), "
      . "en t'aidant des exemples de produits.\n"
      . "Réponds UNIQUEMENT en JSON valide : {\"results\":[{\"tid\":1,\"poids_kg\":0.5,\"volume_m3\":0.003,\"note\":\"courte explication en français\"}]}\n\n"
      . json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

    try {
      $this->countAiCall($this->settings(), FALSE);
      $parsed = $this->askAi([['type' => 'text', 'text' => $prompt]]);
    }
    catch (\RuntimeException $e) {
      return $this->error($e->getMessage(), 502);
    }

    $settings = $this->settings();
    $done = [];
    foreach ((array) ($parsed['results'] ?? []) as $res) {
      $tid = (int) ($res['tid'] ?? 0);
      if (!in_array($tid, $tids, TRUE)) {
        continue;
      }
      $settings['categories'][$tid] = [
        'poids_kg' => max(0, round((float) ($res['poids_kg'] ?? 0), 3)),
        'volume_m3' => max(0, round((float) ($res['volume_m3'] ?? 0), 4)),
        'note' => $this->cleanText($res['note'] ?? '', 200),
        'source' => 'ia',
        'updated' => date('Y-m-d'),
      ];
      $done[] = $tid;
    }
    \Drupal::state()->set(self::STATE_KEY, $settings);

    return new JsonResponse([
      'status' => TRUE,
      'estimated' => $done,
      'categories' => $this->categoryRows($settings),
      'message' => count($done) . ' catégorie(s) estimée(s) par l\'IA. Vérifiez les valeurs.',
    ]);
  }

  /**
   * Liste des « Demandes web » (boutique + sur commande).
   */
  public function demandes(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $rows = [];
    foreach (self::SPACES as $space => $def) {
      $nids = \Drupal::entityQuery('node')
        ->accessCheck(FALSE)
        ->condition('type', $def['bundle'])
        ->condition($def['status_field'], self::STATUS_DEMANDE)
        ->sort('created', 'DESC')
        ->range(0, 200)
        ->execute();
      foreach (Node::loadMultiple($nids) as $order) {
        $items = [];
        if ($order->hasField('field_carts')) {
          foreach ($order->get('field_carts')->referencedEntities() as $cart) {
            $items[] = $cart->label();
          }
        }
        $rows[] = [
          'space' => $space,
          'nid' => (int) $order->id(),
          'title' => $order->label(),
          'created' => (int) $order->getCreatedTime(),
          'total' => (float) ($order->hasField('field_total') ? ($order->get('field_total')->value ?? 0) : 0),
          'frais_livraison' => (int) ($order->hasField('field_frais_livraison') ? ($order->get('field_frais_livraison')->value ?? 0) : 0),
          'info' => (string) ($order->hasField('field_info') ? ($order->get('field_info')->value ?? '') : ''),
          'items' => $items,
        ];
      }
    }
    usort($rows, static fn ($a, $b) => $b['created'] <=> $a['created']);
    return new JsonResponse(['status' => TRUE, 'total' => count($rows), 'rows' => $rows]);
  }

  /**
   * POST {space, nid, action: confirm|cancel}.
   *
   * Confirmer boutique : sortie de stock + statut « sortie ».
   * Confirmer sur commande : statut « draft » (brouillon caisse).
   */
  public function demandeAction(Request $request): JsonResponse {
    if ($denied = $this->denyUnlessStaff($request)) {
      return $denied;
    }
    $user = $this->authenticate($request);
    $body = json_decode((string) $request->getContent(), TRUE) ?: [];
    $space = (string) ($body['space'] ?? '');
    $action = (string) ($body['action'] ?? '');
    $def = self::SPACES[$space] ?? NULL;
    $order = Node::load((int) ($body['nid'] ?? 0));
    if (!$def || !in_array($action, ['confirm', 'cancel'], TRUE) || !$order || $order->bundle() !== $def['bundle']) {
      return $this->error('Demande introuvable.', 404);
    }
    if (($order->get($def['status_field'])->value ?? '') !== self::STATUS_DEMANDE) {
      return $this->error('Cette demande a déjà été traitée.', 409);
    }
    $uid = $user ? (int) $user->id() : NULL;

    if ($action === 'cancel') {
      $order->set($def['status_field'], 'annuler');
      $this->saveNodeRevision($order, 'Demande web annulée', $uid);
      return new JsonResponse(['status' => TRUE, 'message' => 'Demande annulée.']);
    }

    if ($space === 'boutique') {
      $carts = $order->get('field_carts')->referencedEntities();
      foreach ($carts as $cart) {
        $product = $cart->get('field_product_id')->entity;
        $qty = (int) ($cart->get('field_quantite')->value ?? 0);
        $stock = $product ? (int) ($product->get('field_quantite_disponible')->value ?? 0) : 0;
        if (!$product || $stock < $qty) {
          return $this->error('Stock insuffisant pour « ' . ($product ? $product->label() : '?') . ' » (dispo : ' . $stock . ').', 422);
        }
      }
      foreach ($carts as $cart) {
        $this->createStockOut($cart, $uid);
      }
    }

    $order->set($def['status_field'], $def['confirm_status']);
    $this->saveNodeRevision($order, 'Demande web confirmée → ' . $def['confirm_status'], $uid);
    return new JsonResponse(['status' => TRUE, 'message' => 'Demande confirmée.']);
  }

  /* ===================================================================
   * AI search
   * ================================================================= */

  /**
   * @return array{understood: string, picked: array<int, array{nid: int, score: int, reason: string}>}
   */
  private function runAiSearch(string $binary, string $mime, string $text, array $settings): array {
    // 1) L'IA comprend la demande (photo + texte).
    $blocks = [];
    if ($binary !== '') {
      if (\Drupal::hasService('mz_api_integration.image_upload_optimizer')) {
        [$binary, $mime] = \Drupal::service('mz_api_integration.image_upload_optimizer')->optimizeForVision($binary, $mime);
      }
      $blocks[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($binary)]];
    }
    $visitor = $text !== '' ? $text : '(aucun texte, utiliser seulement la photo)';
    $blocks[] = ['type' => 'text', 'text' => "Un client d'une boutique en ligne à Madagascar cherche un produit."
      . ($binary !== '' ? " Il a envoyé la photo ci-jointe." : '')
      . "\nSon texte : " . json_encode($visitor, JSON_UNESCAPED_UNICODE)
      . "\nComprends ce qu'il cherche. Réponds UNIQUEMENT en JSON valide, en français :\n"
      . '{"keywords":["mot-clé"],"title_guess":"nom probable du produit","sku_guess":"référence visible ou vide",'
      . '"category_guess":"catégorie courte","description_short":"ce que cherche le client en une phrase","colors":["couleur"],"materials":["matière"]}'];

    $this->countAiCall($settings, TRUE);
    $analysis = $this->normalizeAnalysis($this->askAi($blocks));

    // 2) Candidats dans le catalogue (boutique + sur commande).
    $candidates = $this->findCandidates($analysis, $binary, $mime);
    if (!$candidates) {
      return ['understood' => $analysis['description_short'], 'picked' => []];
    }
    uasort($candidates, static fn ($a, $b) => $b['score'] <=> $a['score']);
    $candidates = array_slice($candidates, 0, 15, TRUE);

    // 3) L'IA choisit les meilleurs.
    $picked = [];
    try {
      $this->countAiCall($settings, TRUE);
      $picked = $this->rerank($analysis, $text, $candidates);
    }
    catch (\RuntimeException $e) {
      \Drupal::logger('mz_eroso_v2')->warning('public_find rerank: @msg', ['@msg' => $e->getMessage()]);
    }
    if (!$picked) {
      foreach (array_slice($candidates, 0, 5, TRUE) as $nid => $c) {
        $picked[] = ['nid' => (int) $nid, 'score' => (int) min(100, $c['score']), 'reason' => $c['reason']];
      }
    }

    return ['understood' => $analysis['description_short'] ?: $analysis['title_guess'], 'picked' => $picked];
  }

  /**
   * @return array<int, array{score: int, reason: string}>
   */
  private function findCandidates(array $analysis, string $binary, string $mime): array {
    $candidates = [];
    $add = function (int $nid, int $score, string $reason) use (&$candidates) {
      if (!isset($candidates[$nid]) || $candidates[$nid]['score'] < $score) {
        $candidates[$nid] = ['score' => $score, 'reason' => $reason];
      }
    };

    $matcher = \Drupal::hasService('mz_api_integration.product_image_matcher') ? \Drupal::service('mz_api_integration.product_image_matcher') : NULL;
    $embedding = \Drupal::hasService('mz_api_integration.image_embedding_index') ? \Drupal::service('mz_api_integration.image_embedding_index') : NULL;
    $bundles = ['product' => ['public_only' => TRUE], 'product_commande' => []];

    foreach ($bundles as $bundle => $options) {
      if ($matcher) {
        try {
          $res = $matcher->searchByFieldSearchImage($analysis, 12, $bundle, $options);
          foreach ($res['matches'] ?? [] as $nid => $m) {
            $add((int) $nid, (int) ($m['score'] ?? 0), (string) ($m['reason'] ?? ''));
          }
        }
        catch (\Throwable $e) {
          \Drupal::logger('mz_eroso_v2')->warning('public_find text match @b: @msg', ['@b' => $bundle, '@msg' => $e->getMessage()]);
        }
      }
      if ($binary !== '' && $embedding && $embedding->isAvailable($bundle)) {
        try {
          $res = $embedding->search($binary, $mime, $bundle, 8, $options);
          foreach ($res['matches'] ?? [] as $nid => $m) {
            $add((int) $nid, (int) ($m['score'] ?? 0), (string) ($m['reason'] ?? 'Photo similaire'));
          }
        }
        catch (\Throwable $e) {
          \Drupal::logger('mz_eroso_v2')->warning('public_find embedding @b: @msg', ['@b' => $bundle, '@msg' => $e->getMessage()]);
        }
      }
    }

    // Repli : mots-clés dans le titre / SKU.
    $words = array_slice(array_filter($analysis['keywords'], static fn ($w) => mb_strlen($w) >= 3), 0, 5);
    if ($analysis['sku_guess'] !== '') {
      $words[] = $analysis['sku_guess'];
    }
    foreach ($words as $word) {
      $query = \Drupal::entityQuery('node')
        ->accessCheck(FALSE)
        ->condition('type', array_keys($bundles), 'IN')
        ->condition('status', 1);
      $or = $query->orConditionGroup()
        ->condition('title', '%' . $word . '%', 'LIKE')
        ->condition('field_sku', '%' . $word . '%', 'LIKE');
      $nids = $query->condition($or)->range(0, 6)->execute();
      foreach ($nids as $nid) {
        $add((int) $nid, 30, 'Mot « ' . $word . ' » dans le nom');
      }
    }

    // Seulement les produits disponibles.
    $nodes = Node::loadMultiple(array_keys($candidates));
    foreach (array_keys($candidates) as $nid) {
      if (!isset($nodes[$nid]) || !$this->isAvailable($nodes[$nid])) {
        unset($candidates[$nid]);
      }
    }
    return $candidates;
  }

  /**
   * @return array<int, array{nid: int, score: int, reason: string}>
   */
  private function rerank(array $analysis, string $text, array $candidates): array {
    $list = [];
    foreach (Node::loadMultiple(array_keys($candidates)) as $node) {
      $search_text = $node->hasField('field_search_image') ? (string) ($node->get('field_search_image')->value ?? '') : '';
      $category = '';
      if ($node->hasField('field_category') && ($term = $node->get('field_category')->entity)) {
        $category = $term->label();
      }
      $list[] = [
        'id' => (int) $node->id(),
        'nom' => $node->label(),
        'categorie' => $category,
        'description' => mb_substr(trim(preg_replace('/\s+/', ' ', $search_text)), 0, 220),
      ];
    }
    $prompt = "Demande du client : " . json_encode([
      'texte' => $text,
      'compris' => $analysis['description_short'],
      'nom_probable' => $analysis['title_guess'],
      'categorie' => $analysis['category_guess'],
      'couleurs' => $analysis['colors'],
    ], JSON_UNESCAPED_UNICODE)
      . "\n\nProduits du catalogue :\n" . json_encode($list, JSON_UNESCAPED_UNICODE)
      . "\n\nChoisis au maximum 5 produits qui correspondent vraiment à la demande, du meilleur au moins bon. "
      . "score = 0 à 100 (100 = même produit). Ignore ceux qui ne correspondent pas. "
      . "reason = phrase très courte en français pour le client (ex. « même modèle, autre couleur »).\n"
      . 'Réponds UNIQUEMENT en JSON valide : {"results":[{"id":123,"score":90,"reason":"..."}]}';

    $parsed = $this->askAi([['type' => 'text', 'text' => $prompt]]);
    $picked = [];
    foreach ((array) ($parsed['results'] ?? []) as $res) {
      $nid = (int) ($res['id'] ?? 0);
      $score = (int) ($res['score'] ?? 0);
      if (!isset($candidates[$nid]) || $score < 45) {
        continue;
      }
      $picked[] = ['nid' => $nid, 'score' => min(100, $score), 'reason' => $this->cleanText($res['reason'] ?? '', 120)];
      if (count($picked) >= 5) {
        break;
      }
    }
    return $picked;
  }

  /**
   * Appel IA (fournisseur choisi dans /settings) → JSON décodé.
   */
  private function askAi(array $blocks): array {
    $client = \Drupal::service('mz_api_integration.client');
    $response = $client->sendMessages([['role' => 'user', 'content' => $blocks]], ['timeout' => 60]);
    $text = trim($client->extractText($response));
    if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $text, $m)) {
      $text = trim($m[1]);
    }
    $start = strpos($text, '{');
    $end = strrpos($text, '}');
    if ($start !== FALSE && $end !== FALSE) {
      $text = substr($text, $start, $end - $start + 1);
    }
    $parsed = json_decode($text, TRUE);
    if (!is_array($parsed)) {
      throw new \RuntimeException('Réponse IA illisible, réessayez.');
    }
    return $parsed;
  }

  private function normalizeAnalysis(array $parsed): array {
    $list = static function ($value): array {
      $out = [];
      foreach ((array) $value as $v) {
        $v = trim((string) $v);
        if ($v !== '') {
          $out[] = $v;
        }
      }
      return $out;
    };
    $analysis = [
      'title_guess' => trim((string) ($parsed['title_guess'] ?? '')),
      'sku_guess' => trim((string) ($parsed['sku_guess'] ?? '')),
      'category_guess' => trim((string) ($parsed['category_guess'] ?? '')),
      'description_short' => trim((string) ($parsed['description_short'] ?? '')),
      'colors' => $list($parsed['colors'] ?? []),
      'materials' => $list($parsed['materials'] ?? []),
    ];
    $keywords = $list($parsed['keywords'] ?? []);
    foreach ([$analysis['title_guess'], $analysis['category_guess']] as $extra) {
      if ($extra !== '') {
        $keywords[] = $extra;
      }
    }
    $analysis['keywords'] = array_values(array_unique(array_merge($keywords, $analysis['colors'], $analysis['materials'])));
    return $analysis;
  }

  /**
   * Compte un appel IA ; refuse au-delà du maximum journalier.
   */
  private function countAiCall(array $settings, bool $public): void {
    $state = \Drupal::state();
    $today = date('Y-m-d');
    $data = $state->get(self::DAILY_KEY, []);
    if (($data['date'] ?? '') !== $today) {
      $data = ['date' => $today, 'count' => 0];
    }
    $max = (int) $settings['ai_daily_max'];
    if ($public && $max > 0 && $data['count'] >= $max) {
      throw new \RuntimeException('Recherche IA indisponible aujourd\'hui, réessayez demain.');
    }
    $data['count']++;
    $state->set(self::DAILY_KEY, $data);
  }

  private function aiUsedToday(): int {
    $data = \Drupal::state()->get(self::DAILY_KEY, []);
    return ($data['date'] ?? '') === date('Y-m-d') ? (int) $data['count'] : 0;
  }

  /* ===================================================================
   * Pricing
   * ================================================================= */

  /**
   * Prix vente + transport import (sur commande) + frais % + livraison Tana.
   */
  private function price(NodeInterface $node, int $quantity, string $mode, array $settings): array {
    $is_commande = $node->bundle() === 'product_commande';
    $unit = (float) ($node->hasField('field_prix_vente') ? ($node->get('field_prix_vente')->value ?? 0) : 0);
    $prix_vente = (int) round($unit * $quantity);

    $avion = NULL;
    $bateau = NULL;
    $estimate = NULL;
    if ($is_commande) {
      $tid = $node->hasField('field_category') ? (int) ($node->get('field_category')->target_id ?? 0) : 0;
      $estimate = $settings['categories'][$tid] ?? NULL;
      if ($estimate) {
        if ((float) $estimate['poids_kg'] > 0 && (int) $settings['avion_prix_kg'] > 0) {
          $avion = (int) round((float) $estimate['poids_kg'] * $quantity * (int) $settings['avion_prix_kg']);
        }
        if ((float) $estimate['volume_m3'] > 0 && (int) $settings['bateau_prix_m3'] > 0) {
          $bateau = (int) round((float) $estimate['volume_m3'] * $quantity * (int) $settings['bateau_prix_m3']);
        }
      }
    }
    $transport = $is_commande ? ($mode === 'bateau' ? $bateau : $avion) : 0;

    $pct_applies = $is_commande ? !empty($settings['pourcentage_commande']) : !empty($settings['pourcentage_boutique']);
    $pct = $pct_applies ? (float) $settings['pourcentage'] : 0.0;
    $frais = (int) round($prix_vente * $pct / 100);
    $livraison = (int) $settings['livraison_tana'];

    return [
      'type' => $is_commande ? 'sur_commande' : 'boutique',
      'quantity' => $quantity,
      'mode' => $is_commande ? $mode : NULL,
      'prix_unitaire' => (int) round($unit),
      'prix_vente' => $prix_vente,
      'transport' => $transport,
      'transport_avion' => $avion,
      'transport_bateau' => $bateau,
      'transport_sur_devis' => $is_commande && $transport === NULL,
      'poids_kg' => $estimate ? round((float) $estimate['poids_kg'] * $quantity, 3) : NULL,
      'volume_m3' => $estimate ? round((float) $estimate['volume_m3'] * $quantity, 4) : NULL,
      'pourcentage' => $pct,
      'pourcentage_label' => $settings['pourcentage_label'],
      'frais_pourcentage' => $frais,
      'livraison' => $livraison,
      'livraison_zone' => 'Antananarivo',
      'total' => $prix_vente + (int) ($transport ?? 0) + $frais + $livraison,
      'prix_sur_devis' => $unit <= 0,
    ];
  }

  private function publicOptions(array $settings): array {
    return [
      'livraison_zone' => 'Antananarivo uniquement pour le moment',
      'livraison_tana' => (int) $settings['livraison_tana'],
      'modes' => [
        'avion' => (int) $settings['avion_prix_kg'] > 0,
        'bateau' => (int) $settings['bateau_prix_m3'] > 0,
      ],
      'pourcentage_label' => $settings['pourcentage_label'],
    ];
  }

  /* ===================================================================
   * Orders
   * ================================================================= */

  private function createDemande(NodeInterface $product, int $quantity, array $price, string $nom, string $telephone, string $adresse, string $notes): NodeInterface {
    $is_commande = $product->bundle() === 'product_commande';
    $line_total = $price['prix_vente'];

    $cart = Node::create([
      'type' => $is_commande ? 'cart_commande' : 'cart',
      'title' => $product->label() . ' x' . $quantity,
      'uid' => 0,
    ]);
    $values = [
      'field_product_id' => $product->id(),
      'field_quantite' => $quantity,
      'field_prix_unitaire' => $price['prix_unitaire'],
      'field_total' => $line_total,
    ];
    if ($is_commande) {
      $values['field_price'] = $price['prix_unitaire'];
      $values['field_status_cart_commande'] = 'process';
    }
    foreach ($values as $field => $value) {
      if ($cart->hasField($field)) {
        $cart->set($field, $value);
      }
    }
    $this->saveNodeRevision($cart, 'Demande web : ligne « ' . $product->label() . ' » (qté ' . $quantity . ')', 0);

    $info = ['Demande web (page publique)', 'Client : ' . $nom, 'Téléphone : ' . $telephone, 'Adresse : ' . $adresse];
    $info[] = 'Prix de vente : ' . $this->ar($price['prix_vente']);
    if ($is_commande) {
      $info[] = 'Transport ' . ($price['mode'] ?? '') . ' : ' . ($price['transport'] === NULL ? 'sur devis' : $this->ar($price['transport']));
    }
    if ($price['frais_pourcentage'] > 0) {
      $info[] = $price['pourcentage_label'] . ' (' . $price['pourcentage'] . ' %) : ' . $this->ar($price['frais_pourcentage']);
    }
    $info[] = 'Livraison Tana : ' . $this->ar($price['livraison']);
    $info[] = 'Total annoncé : ' . $this->ar($price['total']) . ($price['transport_sur_devis'] ? ' + transport sur devis' : '');
    if ($notes !== '') {
      $info[] = 'Message : ' . $notes;
    }

    $order = Node::create([
      'type' => $is_commande ? 'order_commande' : 'order_local',
      'title' => 'Demande web - ' . date('d/m/Y H:i'),
      'uid' => 0,
    ]);
    $values = [
      'field_date' => date('Y-m-d'),
      'field_carts' => [$cart->id()],
      'field_total' => $line_total,
      'field_info' => implode("\n", $info),
      'field_etat_commande' => '',
      'field_frais_livraison' => $price['livraison'],
      'field_colis_nom' => $nom,
      'field_colis_contact' => $telephone,
      'field_colis_adresse' => mb_substr($adresse, 0, 255),
      $is_commande ? 'field_status_commande' : 'field_status_local' => self::STATUS_DEMANDE,
    ];
    foreach ($values as $field => $value) {
      if ($order->hasField($field)) {
        $order->set($field, $value);
      }
    }
    $this->saveNodeRevision($order, 'Demande web : nouvelle commande (total annoncé ' . $price['total'] . ' Ar)', 0);
    return $order;
  }

  /**
   * Mouvement de stock « out » (même logique que la caisse locale).
   */
  private function createStockOut(NodeInterface $cart, ?int $uid): void {
    $product = $cart->get('field_product_id')->entity;
    $qty = (int) ($cart->get('field_quantite')->value ?? 0);
    $unit = (float) ($cart->hasField('field_prix_unitaire') ? ($cart->get('field_prix_unitaire')->value ?? 0) : 0);
    $stock = Node::create([
      'type' => 'stock',
      'title' => 'Sortie - Demande web - ' . $product->label(),
      'uid' => $uid ?? 0,
    ]);
    $values = [
      'field_type' => 'out',
      'field_product_id' => $product->id(),
      'field_quantite' => $qty,
      'field_prix_de_vente' => $unit,
      'field_total_price' => $unit * $qty,
      'field_date_entree' => date('Y-m-d'),
      'field_raison' => 'Vente locale',
    ];
    foreach ($values as $field => $value) {
      if ($stock->hasField($field)) {
        $stock->set($field, $value);
      }
    }
    $this->saveNodeRevision($stock, 'Demande web confirmée : sortie stock « ' . $product->label() . ' » (qté ' . $qty . ')', $uid);
  }

  /* ===================================================================
   * Helpers
   * ================================================================= */

  private function settings(): array {
    $saved = \Drupal::state()->get(self::STATE_KEY, []);
    $settings = (is_array($saved) ? $saved : []) + self::DEFAULTS;
    if (!is_array($settings['categories'])) {
      $settings['categories'] = [];
    }
    return $settings;
  }

  private function categoryRows(array $settings): array {
    $tids = \Drupal::entityQuery('taxonomy_term')
      ->accessCheck(FALSE)
      ->condition('vid', 'category')
      ->sort('weight')
      ->sort('name')
      ->execute();
    $counts = [];
    $query = \Drupal::database()->select('node__field_category', 'c');
    $query->innerJoin('node_field_data', 'n', 'n.nid = c.entity_id');
    $query->condition('n.type', 'product_commande')->condition('n.status', 1);
    $query->addField('c', 'field_category_target_id', 'tid');
    $query->addExpression('COUNT(DISTINCT c.entity_id)', 'n');
    $query->groupBy('c.field_category_target_id');
    foreach ($query->execute() as $r) {
      $counts[(int) $r->tid] = (int) $r->n;
    }

    $rows = [];
    foreach ($this->entityTypeManager()->getStorage('taxonomy_term')->loadMultiple($tids) as $term) {
      $tid = (int) $term->id();
      $est = $settings['categories'][$tid] ?? [];
      $rows[] = [
        'tid' => $tid,
        'title' => $term->label(),
        'products_sur_commande' => $counts[$tid] ?? 0,
        'poids_kg' => $est['poids_kg'] ?? NULL,
        'volume_m3' => $est['volume_m3'] ?? NULL,
        'note' => $est['note'] ?? '',
        'source' => $est['source'] ?? NULL,
        'updated' => $est['updated'] ?? NULL,
      ];
    }
    return $rows;
  }

  private function sampleTitles(int $tid): array {
    $nids = \Drupal::entityQuery('node')
      ->accessCheck(FALSE)
      ->condition('type', ['product_commande', 'product'], 'IN')
      ->condition('status', 1)
      ->condition('field_category.target_id', $tid)
      ->sort('changed', 'DESC')
      ->range(0, 10)
      ->execute();
    return array_values(array_map(static fn ($n) => $n->label(), Node::loadMultiple($nids)));
  }

  /**
   * Boutique : publié, stock > 0, statut dispo. Sur commande : publié.
   */
  private function isAvailable(NodeInterface $node): bool {
    if (!$node->isPublished() || !in_array($node->bundle(), ['product', 'product_commande'], TRUE)) {
      return FALSE;
    }
    $status = $node->hasField('field_status') ? strtolower(trim((string) ($node->get('field_status')->value ?? ''))) : '';
    if ($node->bundle() === 'product_commande') {
      return !in_array($status, ['indisponible', 'indispo', 'rupture', 'inactif', 'inactive'], TRUE);
    }
    $stock = (float) ($node->get('field_quantite_disponible')->value ?? 0);
    return $stock > 0 && in_array($status, ['', 'dispo', 'disponible'], TRUE);
  }

  /**
   * Champs sûrs pour le public (jamais le prix d'achat).
   */
  private function publicProduct(NodeInterface $node): array {
    $image = NULL;
    if ($node->hasField('field_media_image') && ($media = $node->get('field_media_image')->entity)) {
      foreach (['field_media_image', 'image', 'thumbnail'] as $field) {
        if ($media->hasField($field) && ($file = $media->get($field)->entity)) {
          $image = \Drupal::service('file_url_generator')->generateAbsoluteString($file->getFileUri());
          break;
        }
      }
    }
    if (!$image && $node->hasField('field_images') && ($file = $node->get('field_images')->entity)) {
      $image = \Drupal::service('file_url_generator')->generateAbsoluteString($file->getFileUri());
    }
    $category = NULL;
    if ($node->hasField('field_category') && ($term = $node->get('field_category')->entity)) {
      $category = $term->label();
    }
    $description = $node->hasField('field_description') ? strip_tags((string) ($node->get('field_description')->value ?? '')) : '';
    return [
      'nid' => (int) $node->id(),
      'type' => $node->bundle() === 'product_commande' ? 'sur_commande' : 'boutique',
      'title' => $node->label(),
      'sku' => $node->hasField('field_sku') ? (string) ($node->get('field_sku')->value ?? '') : '',
      'category' => $category,
      'description' => mb_substr(trim($description), 0, 300),
      'image' => $image,
      'stock' => $node->bundle() === 'product' ? (int) ($node->get('field_quantite_disponible')->value ?? 0) : NULL,
    ];
  }

  /**
   * @return array{0: string, 1: string}
   */
  private function extractImage(Request $request): array {
    $upload = $request->files->get('image');
    if (!$upload instanceof UploadedFile) {
      return ['', ''];
    }
    if (!$upload->isValid()) {
      throw new \InvalidArgumentException('Photo non reçue, réessayez.');
    }
    if ($upload->getSize() > self::MAX_IMAGE_BYTES) {
      throw new \InvalidArgumentException('Photo trop lourde (max 8 Mo).');
    }
    $binary = (string) file_get_contents($upload->getPathname());
    $info = $binary !== '' ? @getimagesizefromstring($binary) : FALSE;
    $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    if (!$info || !in_array($info['mime'] ?? '', $allowed, TRUE)) {
      throw new \InvalidArgumentException('Fichier non accepté : envoyez une photo JPG, PNG ou WEBP.');
    }
    return [$binary, $info['mime']];
  }

  private function quantity($value): int {
    return max(1, min(self::MAX_QTY, (int) $value));
  }

  private function mode($value): string {
    return $value === 'bateau' ? 'bateau' : 'avion';
  }

  private function cleanText($value, int $max): string {
    $value = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $value)) ?? '');
    return mb_substr($value, 0, $max);
  }

  private function ar(int $amount): string {
    return number_format($amount, 0, ',', ' ') . ' Ar';
  }

  private function error(string $message, int $code): JsonResponse {
    return new JsonResponse(['status' => FALSE, 'message' => $message], $code);
  }

  private function denyUnlessAdmin(Request $request): ?JsonResponse {
    $user = $this->authenticate($request);
    if (!$user) {
      return $this->error('Non autorisé', 401);
    }
    if (!in_array('administrator', $user->getRoles(), TRUE)) {
      return $this->error('Réservé aux administrateurs.', 403);
    }
    return NULL;
  }

  private function denyUnlessStaff(Request $request): ?JsonResponse {
    $user = $this->authenticate($request);
    if (!$user) {
      return $this->error('Non autorisé', 401);
    }
    $roles = $user->getRoles();
    if (!in_array('administrator', $roles, TRUE) && !in_array('content_editor', $roles, TRUE)) {
      return $this->error('Accès non autorisé.', 403);
    }
    return NULL;
  }

  /**
   * Bearer / X-Auth-Token / ?token= / cookie : premier jeton valide.
   */
  private function authenticate(Request $request) {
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
