<?php

namespace Drupal\mz_eroso_v2\Controller\ApiV3;

use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * API v3 — produits boutique (product) et sur commande (product_commande).
 *
 * GET    /api/v3/products?type=&q=&category=&page=&limit=
 * GET    /api/v3/products/{nid}
 * POST   /api/v3/products
 * PATCH  /api/v3/products/{nid}
 * DELETE /api/v3/products/{nid}?force=1   (administrateur)
 *
 * Le stock boutique n'est jamais écrit directement : un mouvement « stock »
 * (in / out) est créé et le hook mz_eroso_v2_node_insert met à jour
 * field_quantite_disponible (historique conservé).
 */
class ProductsApiController extends ApiV3Base {

  private const TYPES = ['product', 'product_commande'];

  public function index(Request $request): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    [$page, $limit] = $this->paging($request);
    $type = (string) $request->query->get('type', '');
    if ($type !== '' && !in_array($type, self::TYPES, TRUE)) {
      return $this->error(400, 'bad_request', 'type doit être product ou product_commande.', ['type' => 'invalide']);
    }
    $storage = $this->entityTypeManager()->getStorage('node');
    $q = trim((string) $request->query->get('q', ''));
    $category = (string) $request->query->get('category', '');
    $base = function () use ($storage, $type, $q, $category) {
      $query = $storage->getQuery()->accessCheck(FALSE)->condition('type', $type !== '' ? [$type] : self::TYPES, 'IN');
      if ($q !== '') {
        $or = $query->orConditionGroup()->condition('title', $q, 'CONTAINS')->condition('field_sku', $q, 'CONTAINS');
        if (ctype_digit($q)) {
          $or->condition('nid', (int) $q);
        }
        $query->condition($or);
      }
      if ($category !== '') {
        $query->condition(ctype_digit($category) ? 'field_category' : 'field_category.entity.name', ctype_digit($category) ? (int) $category : $category);
      }
      return $query;
    };
    $total = (int) $base()->count()->execute();
    $nids = $base()->sort('changed', 'DESC')->sort('nid', 'DESC')->range($page * $limit, $limit)->execute();
    $rows = array_map(fn ($n) => $this->productOut($n), array_values($storage->loadMultiple($nids)));
    return $this->ok($rows, 200, ['page' => $page, 'limit' => $limit, 'total' => $total]);
  }

  public function show(Request $request, $nid): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $product = $this->loadProduct($nid);
    return $product ? $this->ok($this->productOut($product, TRUE)) : $this->error(404, 'not_found', 'Produit introuvable.');
  }

  public function store(Request $request): JsonResponse {
    [$user, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $body = $this->body($request);
    $type = (string) ($body['type'] ?? 'product');
    if (!in_array($type, self::TYPES, TRUE)) {
      return $this->error(422, 'validation', 'Données invalides.', ['type' => 'product ou product_commande']);
    }
    $title = trim((string) ($body['title'] ?? ''));
    if ($title === '') {
      return $this->error(422, 'validation', 'Données invalides.', ['title' => 'obligatoire']);
    }
    if (empty($body['allow_duplicate']) && ($dups = $this->duplicates($title))) {
      return $this->error(409, 'duplicate', 'Un produit porte déjà ce nom (boutique ou sur commande). Envoyer allow_duplicate=true pour créer quand même.', [], ['duplicates' => $dups]);
    }
    $stock = NULL;
    if (array_key_exists('stock', $body)) {
      if ($type !== 'product') {
        return $this->error(422, 'validation', 'Données invalides.', ['stock' => 'seulement pour les produits boutique (type=product)']);
      }
      if (!is_numeric($body['stock']) || (float) $body['stock'] < 0) {
        return $this->error(422, 'validation', 'Données invalides.', ['stock' => 'nombre >= 0']);
      }
      $stock = (float) $body['stock'];
    }

    $product = Node::create(['type' => $type, 'title' => $title, 'uid' => (int) $user->id(), 'status' => 1]);
    if ($type === 'product') {
      $product->set('field_quantite_disponible', 0);
    }
    if ($fields = $this->applyFields($product, $body)) {
      return $this->error(422, 'validation', 'Données invalides.', $fields);
    }
    $this->saveWithLog($product, 'création produit', $user);
    if ($stock > 0) {
      $this->stockMovement($product, 'in', $stock, (float) ($body['prix_achat'] ?? 0), 'API v3 : stock initial', $user);
    }
    return $this->ok($this->productOut($this->reload($product), TRUE), 201);
  }

  public function update(Request $request, $nid): JsonResponse {
    [$user, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $product = $this->loadProduct($nid);
    if (!$product) {
      return $this->error(404, 'not_found', 'Produit introuvable.');
    }
    $body = $this->body($request);
    $changes = [];
    if (array_key_exists('title', $body)) {
      $title = trim((string) $body['title']);
      if ($title === '') {
        return $this->error(422, 'validation', 'Données invalides.', ['title' => 'ne peut pas être vide']);
      }
      if ($title !== $product->label()) {
        if (empty($body['allow_duplicate']) && ($dups = $this->duplicates($title, (int) $product->id()))) {
          return $this->error(409, 'duplicate', 'Un produit porte déjà ce nom. Envoyer allow_duplicate=true pour renommer quand même.', [], ['duplicates' => $dups]);
        }
        $product->setTitle($title);
        $changes[] = 'titre';
      }
    }
    $target_stock = NULL;
    if (array_key_exists('stock', $body)) {
      if ($product->bundle() !== 'product') {
        return $this->error(422, 'validation', 'Données invalides.', ['stock' => 'seulement pour les produits boutique']);
      }
      if (!is_numeric($body['stock']) || (float) $body['stock'] < 0) {
        return $this->error(422, 'validation', 'Données invalides.', ['stock' => 'nombre >= 0']);
      }
      $target_stock = (float) $body['stock'];
    }
    if ($fields = $this->applyFields($product, $body, $changes)) {
      return $this->error(422, 'validation', 'Données invalides.', $fields);
    }
    if ($changes) {
      $this->saveWithLog($product, 'modification produit (' . implode(', ', $changes) . ')', $user);
    }
    if ($target_stock !== NULL) {
      $current = (float) ($product->get('field_quantite_disponible')->value ?? 0);
      $delta = $target_stock - $current;
      if (abs($delta) > 0.0001) {
        $this->stockMovement($product, $delta > 0 ? 'in' : 'out', abs($delta), (float) ($product->get('field_price')->value ?? 0), (string) ($body['stock_reason'] ?? 'API v3 : ajustement de stock'), $user);
      }
    }
    return $this->ok($this->productOut($this->reload($product), TRUE));
  }

  public function destroy(Request $request, $nid): JsonResponse {
    [$user, $err] = $this->guard($request, TRUE);
    if ($err) {
      return $err;
    }
    $product = $this->loadProduct($nid);
    if (!$product) {
      return $this->error(404, 'not_found', 'Produit introuvable.');
    }
    $used = (int) \Drupal::entityQuery('node')->accessCheck(FALSE)
      ->condition('type', ['cart', 'cart_commande'], 'IN')
      ->condition('field_product_id', (int) $product->id())
      ->count()->execute();
    if ($used > 0 && !$request->query->get('force')) {
      return $this->error(409, 'in_use', "Produit utilisé dans $used ligne(s) de commande. Ajouter ?force=1 pour le supprimer quand même (les lignes gardent leur titre).", [], ['order_lines' => $used]);
    }
    $title = $product->label();
    $product->delete();
    \Drupal::logger('mz_eroso_v2')->notice('API v3 : produit #@nid « @t » supprimé par @u', ['@nid' => $nid, '@t' => $title, '@u' => $user->getAccountName()]);
    return $this->ok(['deleted' => (int) $nid, 'order_lines' => $used]);
  }

  /**
   * Applique les champs optionnels du corps ; retourne les erreurs par champ.
   */
  private function applyFields(NodeInterface $product, array $body, array &$changes = []): array {
    $errors = [];
    $num = function (string $key, string $field) use ($body, $product, &$errors, &$changes) {
      if (!array_key_exists($key, $body)) {
        return;
      }
      if ($body[$key] !== NULL && $body[$key] !== '' && (!is_numeric($body[$key]) || (float) $body[$key] < 0)) {
        $errors[$key] = 'nombre >= 0';
        return;
      }
      $product->set($field, ($body[$key] === NULL || $body[$key] === '') ? NULL : (float) $body[$key]);
      $changes[] = $key;
    };
    $num('price', 'field_prix_vente');
    $num('prix_achat', 'field_price');

    foreach (['sku' => 'field_sku'] as $key => $field) {
      if (array_key_exists($key, $body)) {
        $product->set($field, trim((string) $body[$key]));
        $changes[] = $key;
      }
    }
    if (array_key_exists('description', $body)) {
      $product->set('field_description', ['value' => (string) $body['description'], 'format' => 'basic_html']);
      $changes[] = 'description';
    }
    if (array_key_exists('status', $body)) {
      $allowed = ['commande', 'recue', 'disponible'];
      if ($body['status'] !== NULL && !in_array($body['status'], $allowed, TRUE)) {
        $errors['status'] = implode(' | ', $allowed);
      }
      else {
        $product->set('field_status', $body['status']);
        $changes[] = 'statut';
      }
    }
    if (array_key_exists('category', $body)) {
      $tid = $this->categoryId($body['category']);
      if ($body['category'] !== NULL && $body['category'] !== '' && !$tid) {
        $errors['category'] = 'catégorie inconnue (id ou nom exact du vocabulaire « category »)';
      }
      else {
        $product->set('field_category', $tid ?: NULL);
        $changes[] = 'catégorie';
      }
    }
    if (array_key_exists('attributs', $body)) {
      $attrs = $body['attributs'];
      if (is_string($attrs)) {
        $attrs = json_decode($attrs, TRUE);
      }
      if ($body['attributs'] !== NULL && !is_array($attrs)) {
        $errors['attributs'] = 'tableau [{name, values[], details?{valeur:{price,stock}}}]';
      }
      else {
        foreach ((array) $attrs as $i => $a) {
          if (!is_array($a) || trim((string) ($a['name'] ?? '')) === '' || !is_array($a['values'] ?? NULL)) {
            $errors['attributs'] = "élément $i : name et values[] obligatoires";
            break;
          }
        }
        if (!isset($errors['attributs'])) {
          $product->set('field_attributs', $attrs ? json_encode(array_values($attrs), JSON_UNESCAPED_UNICODE) : NULL);
          $changes[] = 'attributs';
        }
      }
    }
    if (array_key_exists('taobao_url', $body) && $product->hasField('field_taobao_url')) {
      $url = trim((string) $body['taobao_url']);
      if ($url !== '' && !preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
      }
      $product->set('field_taobao_url', $url !== '' ? ['uri' => $url, 'title' => ''] : NULL);
      $changes[] = 'lien taobao';
    }
    if (array_key_exists('media_id', $body)) {
      $media = $body['media_id'] ? $this->entityTypeManager()->getStorage('media')->load((int) $body['media_id']) : NULL;
      if ($body['media_id'] && (!$media || $media->bundle() !== 'image')) {
        $errors['media_id'] = 'média image introuvable';
      }
      else {
        $product->set('field_media_image', $media ? (int) $media->id() : NULL);
        $changes[] = 'image';
      }
    }
    if (!empty($body['image_base64'])) {
      $media = $this->mediaFromBase64((string) $body['image_base64'], (string) ($body['image_name'] ?? ''), $product->label());
      if (!$media) {
        $errors['image_base64'] = 'image invalide (png, jpg, gif ; 8 Mo max)';
      }
      else {
        $product->set('field_media_image', (int) $media->id());
        $changes[] = 'image';
      }
    }
    return $errors;
  }

  /**
   * Crée un média image depuis du base64 (« data:image/png;base64,... » ou brut).
   */
  private function mediaFromBase64(string $data, string $name, string $alt) {
    if (preg_match('#^data:image/(png|jpe?g|gif);base64,#i', $data, $m)) {
      $data = substr($data, strlen($m[0]));
    }
    $binary = base64_decode($data, TRUE);
    if ($binary === FALSE || strlen($binary) > 8 * 1024 * 1024) {
      return NULL;
    }
    $info = @getimagesizefromstring($binary);
    $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif'][$info[2] ?? 0] ?? NULL;
    if (!$ext) {
      return NULL;
    }
    $dir = 'public://' . date('Y-m');
    $fs = \Drupal::service('file_system');
    $fs->prepareDirectory($dir, \Drupal\Core\File\FileSystemInterface::CREATE_DIRECTORY | \Drupal\Core\File\FileSystemInterface::MODIFY_PERMISSIONS);
    $base = preg_replace('/[^a-z0-9_-]+/i', '-', pathinfo($name, PATHINFO_FILENAME)) ?: 'produit';
    $file = \Drupal::service('file.repository')->writeData($binary, $dir . '/' . $base . '.' . $ext, \Drupal\Core\File\FileSystemInterface::EXISTS_RENAME);
    $media = $this->entityTypeManager()->getStorage('media')->create([
      'bundle' => 'image',
      'name' => $alt ?: $base,
      'field_media_image' => ['target_id' => (int) $file->id(), 'alt' => $alt ?: $base],
      'status' => 1,
    ]);
    $media->save();
    return $media;
  }

  private function stockMovement(NodeInterface $product, string $type, float $qty, float $unit_price, string $reason, $user): void {
    $stock = Node::create([
      'type' => 'stock',
      'title' => ($type === 'in' ? 'Entrée' : 'Sortie') . ' - ' . $product->label(),
      'uid' => (int) $user->id(),
    ]);
    foreach ([
      'field_type' => $type,
      'field_product_id' => (int) $product->id(),
      'field_quantite' => $qty,
      'field_price' => $unit_price,
      'field_total_price' => $unit_price * $qty,
      'field_date_entree' => date('Y-m-d'),
      'field_raison' => $reason,
    ] as $field => $value) {
      if ($stock->hasField($field)) {
        $stock->set($field, $value);
      }
    }
    $this->saveWithLog($stock, $reason, $user);
  }

  /**
   * Produits portant le même nom (casse, accents, espaces ignorés), deux catalogues.
   */
  private function duplicates(string $title, int $except = 0): array {
    $target = self::normalize($title);
    $storage = $this->entityTypeManager()->getStorage('node');
    $first = mb_substr(trim($title), 0, 3);
    $nids = $storage->getQuery()->accessCheck(FALSE)->condition('type', self::TYPES, 'IN')
      ->condition('title', $first, 'CONTAINS')->range(0, 500)->execute();
    $out = [];
    foreach ($storage->loadMultiple($nids) as $node) {
      if ((int) $node->id() !== $except && self::normalize($node->label()) === $target) {
        $out[] = ['nid' => (int) $node->id(), 'type' => $node->bundle(), 'title' => $node->label(), 'sku' => (string) $this->val($node, 'field_sku')];
      }
    }
    return $out;
  }

  private static function normalize(string $text): string {
    $text = \Drupal::transliteration()->transliterate(mb_strtolower(trim($text)), 'fr');
    return (string) preg_replace('/\s+/u', ' ', $text);
  }

  private function categoryId($value): ?int {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    $storage = $this->entityTypeManager()->getStorage('taxonomy_term');
    if (is_numeric($value)) {
      $term = $storage->load((int) $value);
      return ($term && $term->bundle() === 'category') ? (int) $term->id() : NULL;
    }
    $terms = $storage->loadByProperties(['vid' => 'category', 'name' => trim((string) $value)]);
    return $terms ? (int) reset($terms)->id() : NULL;
  }

  private function loadProduct($nid): ?NodeInterface {
    $node = ctype_digit((string) $nid) ? Node::load((int) $nid) : NULL;
    return ($node && in_array($node->bundle(), self::TYPES, TRUE)) ? $node : NULL;
  }

  private function reload(NodeInterface $node): NodeInterface {
    $storage = $this->entityTypeManager()->getStorage('node');
    $storage->resetCache([(int) $node->id()]);
    return $storage->load((int) $node->id());
  }

  /**
   * Représentation JSON d'un produit.
   */
  public function productOut(NodeInterface $p, bool $full = FALSE): array {
    $category = $p->hasField('field_category') ? $p->get('field_category')->entity : NULL;
    $attrs = json_decode((string) ($this->val($p, 'field_attributs') ?? ''), TRUE);
    $image = NULL;
    $media = $p->hasField('field_media_image') ? $p->get('field_media_image')->entity : NULL;
    $file = $media && $media->hasField('field_media_image') ? $media->get('field_media_image')->entity : NULL;
    if (!$file && $p->hasField('field_image')) {
      $file = $p->get('field_image')->entity;
    }
    if ($file) {
      $image = \Drupal::service('file_url_generator')->generateAbsoluteString($file->getFileUri());
    }
    $out = [
      'nid' => (int) $p->id(),
      'type' => $p->bundle(),
      'title' => $p->label(),
      'sku' => (string) ($this->val($p, 'field_sku') ?? ''),
      'price' => $this->val($p, 'field_prix_vente') !== NULL ? (float) $this->val($p, 'field_prix_vente') : NULL,
      'prix_achat' => $this->val($p, 'field_price') !== NULL ? (float) $this->val($p, 'field_price') : NULL,
      'stock' => $p->bundle() === 'product' ? (float) ($this->val($p, 'field_quantite_disponible') ?? 0) : NULL,
      'status' => $this->val($p, 'field_status'),
      'category' => $category ? ['tid' => (int) $category->id(), 'name' => $category->label()] : NULL,
      'image' => $image,
      'media_id' => $media ? (int) $media->id() : NULL,
      'attributs' => is_array($attrs) ? $attrs : [],
      'created' => (int) $p->getCreatedTime(),
      'changed' => (int) $p->getChangedTime(),
    ];
    if ($full) {
      $desc = $p->hasField('field_description') ? $p->get('field_description')->value : NULL;
      $out['description'] = (string) ($desc ?? '');
      if ($p->hasField('field_taobao_url')) {
        $out['taobao_url'] = (string) ($p->get('field_taobao_url')->uri ?? '');
      }
    }
    return $out;
  }

}
