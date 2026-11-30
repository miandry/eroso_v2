<?php

namespace Drupal\mz_api_integration\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;

/**
 * Vecteurs d'images via l'API Jina (jina-clip-v2).
 *
 * Les vecteurs sont normalisés (norme 1) : la similarité cosinus est un
 * simple produit scalaire.
 */
class JinaEmbeddingClient {

  public const API_URL = 'https://api.jina.ai/v1/embeddings';

  public const DEFAULT_MODEL = 'jina-clip-v2';

  public const DEFAULT_DIMENSIONS = 512;

  /**
   * jina-clip-v2 facture par tuile de 512×512 : au-delà, coût sans gain.
   */
  private const MAX_IMAGE_SIDE = 512;

  private const BATCH_SIZE = 8;

  public function __construct(
    protected ClientInterface $httpClient,
    protected ConfigFactoryInterface $configFactory,
    protected ImageUploadOptimizer $imageOptimizer,
    protected LoggerInterface $logger,
  ) {}

  public function isConfigured(): bool {
    return $this->getApiKey() !== '';
  }

  public function getModel(): string {
    $model = trim((string) $this->configFactory->get('mz_api_integration.settings')->get('embedding.model'));
    return $model !== '' ? $model : self::DEFAULT_MODEL;
  }

  public function getDimensions(): int {
    $dims = (int) $this->configFactory->get('mz_api_integration.settings')->get('embedding.dimensions');
    return $dims >= 64 && $dims <= 1024 ? $dims : self::DEFAULT_DIMENSIONS;
  }

  /**
   * @param array<int|string, array{binary: string, mime: string}> $images
   *
   * @return array<int|string, float[]>
   *   Mêmes clés que $images.
   *
   * @throws \RuntimeException
   */
  public function embedImages(array $images): array {
    $api_key = $this->getApiKey();
    if ($api_key === '') {
      throw new \RuntimeException('Clé API Jina non configurée ($settings[\'mz_jina_api_key\'] dans settings.php).');
    }

    $vectors = [];
    foreach (array_chunk($images, self::BATCH_SIZE, TRUE) as $batch) {
      $keys = array_keys($batch);
      $input = [];
      foreach ($batch as $image) {
        [$binary, $mime] = $this->imageOptimizer->optimizeForVision($image['binary'], $image['mime'], self::MAX_IMAGE_SIDE, 85);
        // Data URL : format supporté par l'API Jina (plus fiable que le base64 nu).
        $input[] = ['image' => 'data:' . $mime . ';base64,' . base64_encode($binary)];
      }

      foreach ($this->request($api_key, $input) as $index => $embedding) {
        if (isset($keys[$index])) {
          $vectors[$keys[$index]] = $embedding;
        }
      }
    }
    return $vectors;
  }

  /**
   * @throws \RuntimeException
   */
  public function embedImage(string $binary, string $mime): array {
    $vectors = $this->embedImages(['query' => ['binary' => $binary, 'mime' => $mime]]);
    if (empty($vectors['query'])) {
      throw new \RuntimeException('Réponse Jina vide pour cette image.');
    }
    return $vectors['query'];
  }

  /**
   * @return array<int, float[]>
   *   Vecteurs indexés par position dans $input.
   */
  protected function request(string $api_key, array $input): array {
    try {
      $response = $this->httpClient->request('POST', self::API_URL, [
        'headers' => [
          'Authorization' => 'Bearer ' . $api_key,
          'Content-Type' => 'application/json',
          'Accept' => 'application/json',
        ],
        'json' => [
          'model' => $this->getModel(),
          'input' => $input,
          'dimensions' => $this->getDimensions(),
          'normalized' => TRUE,
          'embedding_type' => 'float',
        ],
        'timeout' => 60,
        'connect_timeout' => 10,
      ]);
    }
    catch (RequestException $e) {
      $body = $e->getResponse() ? (string) $e->getResponse()->getBody() : '';
      $decoded = json_decode($body, TRUE);
      $detail = is_array($decoded) ? (string) ($decoded['detail'] ?? $decoded['message'] ?? '') : '';
      $status = $e->getResponse() ? $e->getResponse()->getStatusCode() : 0;
      $this->logger->error('Jina embeddings @status: @msg', ['@status' => $status, '@msg' => $detail ?: $e->getMessage()]);
      throw new \RuntimeException('Erreur API Jina' . ($status ? " ($status)" : '') . ' : ' . ($detail ?: $e->getMessage()), 0, $e);
    }
    catch (GuzzleException $e) {
      $this->logger->error('Jina embeddings: @msg', ['@msg' => $e->getMessage()]);
      throw new \RuntimeException('API Jina injoignable : ' . $e->getMessage(), 0, $e);
    }

    $data = json_decode((string) $response->getBody(), TRUE);
    if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
      throw new \RuntimeException('Réponse Jina invalide.');
    }

    $vectors = [];
    foreach ($data['data'] as $position => $row) {
      if (!isset($row['embedding']) || !is_array($row['embedding'])) {
        continue;
      }
      $vectors[(int) ($row['index'] ?? $position)] = array_map('floatval', $row['embedding']);
    }
    return $vectors;
  }

  protected function getApiKey(): string {
    $from_settings = Settings::get('mz_jina_api_key', '');
    if (is_string($from_settings) && trim($from_settings) !== '') {
      return trim($from_settings);
    }
    return trim((string) $this->configFactory->get('mz_api_integration.settings')->get('embedding.api_key'));
  }

}
