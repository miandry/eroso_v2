<?php

namespace Drupal\mz_api_integration\Service;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Index des vecteurs d'images produits (table mz_image_embedding).
 *
 * Recherche : vecteur de la photo envoyée comparé (produit scalaire = cosinus,
 * vecteurs normalisés) à tous les vecteurs du bundle.
 */
class ImageEmbeddingIndex {

  public const TABLE = 'mz_image_embedding';

  public const CACHE_TAG = 'mz_image_embedding';

  public const BUNDLES = ['product', 'product_commande'];

  private const CACHE_PREFIX = 'mz_api_integration:image_embeddings:';

  private const DEFAULT_MIN_SIMILARITY = 0.78;

  private const DEFAULT_RELATIVE_MARGIN = 0.06;

  public function __construct(
    protected Connection $database,
    protected CacheBackendInterface $cache,
    protected ConfigFactoryInterface $configFactory,
    protected JinaEmbeddingClient $client,
    protected ProductImageMatcher $matcher,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Recherche par image activée et index non vide pour ce bundle.
   */
  public function isAvailable(string $bundle): bool {
    if (!$this->client->isConfigured() || $this->getMethod() !== 'embedding') {
      return FALSE;
    }
    return $this->countIndexed($bundle) > 0;
  }

  /**
   * « embedding » (défaut) ou « text » (ancienne recherche field_search_image).
   */
  public function getMethod(): string {
    $method = (string) $this->configFactory->get('mz_api_integration.settings')->get('embedding.method');
    return $method === 'text' ? 'text' : 'embedding';
  }

  public function isClientConfigured(): bool {
    return $this->client->isConfigured();
  }

  public function tableExists(): bool {
    return $this->database->schema()->tableExists(self::TABLE);
  }

  /**
   * Crée la table si l'update hook n'a pas tourné (version de schéma décalée).
   */
  public function ensureTable(): void {
    if (!$this->tableExists()) {
      module_load_include('install', 'mz_api_integration');
      $this->database->schema()->createTable(self::TABLE, _mz_api_integration_image_embedding_schema());
    }
  }

  public function countIndexed(string $bundle): int {
    if (!$this->tableExists()) {
      return 0;
    }
    return count($this->loadVectors($bundle));
  }

  /**
   * Calcule (ou met à jour) le vecteur d'un produit.
   *
   * @return string
   *   indexed | unchanged | no_image | skipped
   *
   * @throws \RuntimeException
   *   Erreur API Jina.
   */
  public function indexNode(NodeInterface $node, bool $force = FALSE): string {
    $results = $this->indexNodes([$node], $force);
    return $results[(int) $node->id()] ?? 'skipped';
  }

  /**
   * Indexe plusieurs produits en un minimum d'appels API.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *
   * @return array<int, string>
   *   nid => indexed | unchanged | no_image | skipped
   *
   * @throws \RuntimeException
   */
  public function indexNodes(array $nodes, bool $force = FALSE): array {
    $results = [];
    $pending = [];
    $hashes = [];
    $existing = $this->loadExistingHashes(array_map(static fn($n) => (int) $n->id(), $nodes));

    foreach ($nodes as $node) {
      $nid = (int) $node->id();
      if (!$nid || !in_array($node->bundle(), self::BUNDLES, TRUE)) {
        $results[$nid] = 'skipped';
        continue;
      }
      $image = $this->matcher->loadPrimaryImage($node);
      if ($image === NULL) {
        $this->delete($nid);
        $results[$nid] = 'no_image';
        continue;
      }
      $hash = sha1($image['binary']);
      if (!$force && isset($existing[$nid]) && $existing[$nid] === $this->signature($hash)) {
        $results[$nid] = 'unchanged';
        continue;
      }
      $pending[$nid] = $image;
      $hashes[$nid] = $hash;
    }

    if ($pending) {
      $vectors = $this->client->embedImages($pending);
      $bundles = [];
      foreach ($nodes as $node) {
        $bundles[(int) $node->id()] = $node->bundle();
      }
      foreach ($pending as $nid => $image) {
        if (empty($vectors[$nid])) {
          $results[$nid] = 'skipped';
          continue;
        }
        $this->database->merge(self::TABLE)
          ->key('nid', $nid)
          ->fields([
            'bundle' => $bundles[$nid],
            'image_hash' => $hashes[$nid],
            'model' => $this->client->getModel(),
            'dimensions' => count($vectors[$nid]),
            'vector' => pack('g*', ...$vectors[$nid]),
            'changed' => \Drupal::time()->getRequestTime(),
          ])
          ->execute();
        $results[$nid] = 'indexed';
      }
      Cache::invalidateTags([self::CACHE_TAG]);
    }

    return $results;
  }

  public function delete(int $nid): void {
    $deleted = $this->database->delete(self::TABLE)->condition('nid', $nid)->execute();
    if ($deleted) {
      Cache::invalidateTags([self::CACHE_TAG]);
    }
  }

  /**
   * @param array{public_only?: bool, category_tid?: int} $options
   *
   * @return array{matches: array<int, array{score: int, similarity: float, reason: string}>, scanned: int, best_similarity: float|null}
   *
   * @throws \RuntimeException
   */
  public function search(string $binary, string $mime, string $bundle, int $limit = 20, array $options = []): array {
    $vectors = $this->loadVectors($bundle);
    $allowed = $this->matcher->getAllowedNids($bundle, $options);
    if ($allowed !== NULL) {
      $vectors = array_intersect_key($vectors, array_flip($allowed));
    }
    if (!$vectors) {
      return ['matches' => [], 'scanned' => 0, 'best_similarity' => NULL];
    }

    $query = $this->client->embedImage($binary, $mime);

    $similarities = [];
    foreach ($vectors as $nid => $packed) {
      $similarities[$nid] = $this->dot($query, unpack('g*', $packed));
    }
    arsort($similarities);

    $config = $this->configFactory->get('mz_api_integration.settings');
    $min = (float) ($config->get('embedding.min_similarity') ?: self::DEFAULT_MIN_SIMILARITY);
    $margin = (float) ($config->get('embedding.relative_margin') ?: self::DEFAULT_RELATIVE_MARGIN);
    $best = (float) reset($similarities);
    $threshold = max($min, $best - $margin);

    $matches = [];
    foreach ($similarities as $nid => $similarity) {
      if ($similarity < $threshold || ($limit > 0 && count($matches) >= $limit)) {
        break;
      }
      $matches[(int) $nid] = [
        'score' => (int) round(100 * max(0.0, $similarity)),
        'similarity' => round($similarity, 4),
        'reason' => $this->reason($similarity),
      ];
    }

    return ['matches' => $matches, 'scanned' => count($vectors), 'best_similarity' => round($best, 4)];
  }

  /**
   * @return array{bundle: string, indexed: int, published: int}[]
   */
  public function status(): array {
    $rows = [];
    foreach (self::BUNDLES as $bundle) {
      $published = (int) $this->database->query(
        "SELECT COUNT(*) FROM {node_field_data} WHERE type = :b AND status = 1 AND default_langcode = 1",
        [':b' => $bundle]
      )->fetchField();
      $rows[] = [
        'bundle' => $bundle,
        'indexed' => $this->countIndexed($bundle),
        'published' => $published,
      ];
    }
    return $rows;
  }

  /**
   * Vecteurs du bundle (modèle et dimensions courants), en cache.
   *
   * @return array<int, string>
   *   nid => vecteur float32 compacté.
   */
  protected function loadVectors(string $bundle): array {
    $model = $this->client->getModel();
    $dims = $this->client->getDimensions();
    $cid = self::CACHE_PREFIX . "$bundle:$model:$dims";
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }

    $query = $this->database->select(self::TABLE, 'e');
    $query->innerJoin('node_field_data', 'n', 'n.nid = e.nid AND n.default_langcode = 1 AND n.status = 1');
    $query->fields('e', ['nid', 'vector']);
    $query->condition('e.bundle', $bundle);
    $query->condition('e.model', $model);
    $query->condition('e.dimensions', $dims);
    $vectors = [];
    foreach ($query->execute() as $row) {
      $vectors[(int) $row->nid] = $row->vector;
    }

    $this->cache->set($cid, $vectors, CacheBackendInterface::CACHE_PERMANENT, [self::CACHE_TAG, 'node_list']);
    return $vectors;
  }

  /**
   * @return array<int, string>
   *   nid => signature (hash image + modèle + dimensions).
   */
  protected function loadExistingHashes(array $nids): array {
    $nids = array_filter($nids);
    if (!$nids) {
      return [];
    }
    $rows = $this->database->select(self::TABLE, 'e')
      ->fields('e', ['nid', 'image_hash', 'model', 'dimensions'])
      ->condition('nid', $nids, 'IN')
      ->execute();
    $hashes = [];
    foreach ($rows as $row) {
      $hashes[(int) $row->nid] = $row->image_hash . '|' . $row->model . '|' . $row->dimensions;
    }
    return $hashes;
  }

  protected function signature(string $hash): string {
    return $hash . '|' . $this->client->getModel() . '|' . $this->client->getDimensions();
  }

  /**
   * @param float[] $a
   *   Indexé à partir de 0.
   * @param float[] $b
   *   Résultat de unpack() : indexé à partir de 1.
   */
  protected function dot(array $a, array $b): float {
    $sum = 0.0;
    foreach ($a as $i => $value) {
      $sum += $value * ($b[$i + 1] ?? 0.0);
    }
    return $sum;
  }

  protected function reason(float $similarity): string {
    $label = match (TRUE) {
      $similarity >= 0.92 => 'Image quasi identique',
      $similarity >= 0.85 => 'Très ressemblant',
      default => 'Ressemblant',
    };
    return sprintf('%s (similarité visuelle %d %%)', $label, (int) round(100 * $similarity));
  }

}
