<?php

namespace Drupal\mz_api_integration\Service;

use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;

/**
 * Score de pertinence field_search_image pondéré par la rareté des mots.
 *
 * Les mots fréquents du catalogue (noir, plastique…) pèsent presque rien,
 * les mots rares (marque, modèle…) pèsent beaucoup. Comparaison sur mots
 * entiers normalisés (sans accents, singulier), pas sur sous-chaînes.
 */
class SearchImageTextScorer {

  private const CACHE_PREFIX = 'mz_api_integration:search_corpus:';

  private const WEIGHT_TITLE = 3.0;

  private const WEIGHT_KEYWORD = 2.0;

  private const WEIGHT_DESCRIPTION = 1.0;

  private const WEIGHT_CATEGORY = 1.0;

  private const WEIGHT_ATTRIBUTE = 0.5;

  private const TITLE_BOOST = 1.5;

  private const CATEGORY_BONUS = 10;

  private const CATEGORY_MISMATCH_FACTOR = 0.6;

  private const SKU_BONUS = 45;

  private const STOPWORDS = [
    'le', 'la', 'les', 'de', 'des', 'du', 'un', 'une', 'et', 'ou', 'en', 'au', 'aux',
    'pour', 'par', 'sur', 'avec', 'sans', 'dans', 'ce', 'cet', 'cette', 'ces', 'son',
    'sa', 'ses', 'leur', 'leurs', 'est', 'sont', 'plus', 'tres', 'qui', 'que', 'dont',
    'pas', 'ne', 'se', 'il', 'elle', 'on', 'nous', 'vous', 'ils', 'elles', 'tout',
    'tous', 'toute', 'toutes', 'mot', 'cle', 'categorie', 'couleur', 'materiau',
    'sku', 'produit', 'article', 'ideal', 'parfait', 'qualite', 'style', 'design',
    'effet', 'coloris', 'modele', 'presente', 'offre', 'permet', 'aspect', 'forme',
    'type', 'look', 'aussi', 'ainsi', 'comme', 'grace', 'fois', 'tres',
    'the', 'and', 'of', 'for', 'with',
  ];

  /**
   * Parties d'un mot composé (push-up → push) gardées seulement à partir de cette longueur.
   */
  private const MIN_COMPOUND_PART = 4;

  /**
   * Un mot du titre / mots-clés IA ne compte comme « distinctif » que s'il
   * apparaît dans au plus cette part du catalogue (femme, noir… exclus).
   */
  private const CORE_MAX_DOC_RATIO = 0.2;

  public function __construct(
    protected Connection $database,
    protected CacheBackendInterface $cache,
    protected TransliterationInterface $transliteration,
  ) {}

  /**
   * Mots normalisés : minuscules, sans accents, sans ponctuation, singulier.
   *
   * Un mot composé (push-up, porte-jarretelles) donne le mot collé
   * (pushup, portejarretelle) plus ses parties assez longues (porte,
   * jarretelle), jamais les fragments courts (up).
   *
   * @return string[]
   */
  public function tokenize(string $text): array {
    $text = $this->transliteration->transliterate(mb_strtolower($text), 'fr');
    $text = strtolower($text);
    $tokens = [];
    foreach (preg_split('/[^a-z0-9\-]+/', $text) ?: [] as $word) {
      $parts = array_values(array_filter(explode('-', $word), 'strlen'));
      if (count($parts) > 1) {
        $this->addToken($tokens, implode('', $parts));
        foreach ($parts as $part) {
          if (strlen($part) >= self::MIN_COMPOUND_PART) {
            $this->addToken($tokens, $part);
          }
        }
      }
      elseif ($parts) {
        $this->addToken($tokens, $parts[0]);
      }
    }
    return array_keys($tokens);
  }

  private function addToken(array &$tokens, string $token): void {
    $min_length = ctype_digit($token) ? 2 : 3;
    if (strlen($token) < $min_length || in_array($token, self::STOPWORDS, TRUE)) {
      return;
    }
    if (strlen($token) > 4 && !ctype_digit($token) && in_array(substr($token, -1), ['s', 'x'], TRUE)) {
      $token = substr($token, 0, -1);
    }
    $tokens[$token] = TRUE;
  }

  /**
   * Corpus field_search_image (publiés) d'un bundle, mis en cache.
   *
   * @return array{n: int, df: array<string, int>, docs: array<int, array{all: array<string, bool>, title: array<string, bool>, category: array<string, bool>}>}
   */
  public function getCorpus(string $bundle): array {
    $cid = self::CACHE_PREFIX . $bundle;
    $cached = $this->cache->get($cid);
    if ($cached) {
      return $cached->data;
    }

    $query = $this->database->select('node__field_search_image', 's');
    $query->innerJoin('node_field_data', 'n', 'n.nid = s.entity_id AND n.default_langcode = 1');
    $query->fields('s', ['entity_id', 'field_search_image_value']);
    $query->condition('s.bundle', $bundle);
    $query->condition('s.deleted', 0);
    $query->condition('n.status', 1);
    $rows = $query->execute()->fetchAllKeyed();

    $docs = [];
    $df = [];
    foreach ($rows as $nid => $text) {
      $doc = $this->parseDocument((string) $text);
      if (empty($doc['all'])) {
        continue;
      }
      $docs[(int) $nid] = $doc;
      foreach (array_keys($doc['all']) as $token) {
        $df[$token] = ($df[$token] ?? 0) + 1;
      }
    }

    $corpus = ['n' => count($docs), 'df' => $df, 'docs' => $docs];
    $this->cache->set($cid, $corpus, CacheBackendInterface::CACHE_PERMANENT, ['node_list']);
    return $corpus;
  }

  /**
   * Classe les documents du corpus selon l'analyse IA de la photo.
   *
   * @param int[]|null $allowed_nids
   *   Restreint aux nids donnés (filtres catégorie / dispo), NULL = tous.
   *
   * @return array<int, array{score: int, matched: string[]}>
   *   Trié par score décroissant.
   */
  public function rank(array $analysis, string $bundle, ?array $allowed_nids = NULL): array {
    $corpus = $this->getCorpus($bundle);
    if ($corpus['n'] === 0) {
      return [];
    }

    $terms = $this->buildQueryTerms($analysis);
    if (empty($terms)) {
      return [];
    }

    $possible = 0.0;
    foreach ($terms as $token => $weight) {
      $terms[$token] = $weight * $this->idf($corpus, $token);
      $possible += $terms[$token];
    }
    if ($possible <= 0) {
      return [];
    }

    $query_category = array_flip($this->tokenize((string) ($analysis['category_guess'] ?? '')));
    $sku_tokens = $this->tokenize((string) ($analysis['sku_guess'] ?? ''));
    $core_terms = array_filter(
      array_diff_key($this->buildCoreTerms($analysis), $query_category),
      fn($token) => ($corpus['df'][$token] ?? 0) <= max(1, $corpus['n'] * self::CORE_MAX_DOC_RATIO),
      ARRAY_FILTER_USE_KEY,
    );
    $allowed = $allowed_nids !== NULL ? array_flip($allowed_nids) : NULL;

    $results = [];
    foreach ($corpus['docs'] as $nid => $doc) {
      if ($allowed !== NULL && !isset($allowed[$nid])) {
        continue;
      }
      // Without a single title/keyword word in common (category, colours,
      // materials and description words only), it is not the same product.
      if ($core_terms && !array_intersect_key($core_terms, $doc['all'])) {
        continue;
      }

      $raw = 0.0;
      $contributions = [];
      foreach ($terms as $token => $value) {
        if (!isset($doc['all'][$token])) {
          continue;
        }
        $gain = isset($doc['title'][$token]) ? $value * self::TITLE_BOOST : $value;
        $raw += $gain;
        $contributions[$token] = $gain;
      }
      if ($raw <= 0) {
        continue;
      }

      $score = 100 * $raw / $possible;

      if (!empty($query_category) && !empty($doc['category'])) {
        if (array_intersect_key($query_category, $doc['category'])) {
          $score += self::CATEGORY_BONUS;
        }
        else {
          $score *= self::CATEGORY_MISMATCH_FACTOR;
        }
      }

      if ($sku_tokens && !array_diff($sku_tokens, array_keys($doc['all']))) {
        $score += self::SKU_BONUS;
      }

      arsort($contributions);
      $results[$nid] = [
        'score' => (int) min(100, round($score)),
        'matched' => array_slice(array_keys($contributions), 0, 5),
      ];
    }

    uasort($results, static fn($a, $b) => $b['score'] <=> $a['score']);
    return $results;
  }

  /**
   * Poids par mot de la requête (le plus fort si le mot apparaît plusieurs fois).
   *
   * @return array<string, float>
   */
  protected function buildQueryTerms(array $analysis): array {
    $sources = [
      [self::WEIGHT_TITLE, [(string) ($analysis['title_guess'] ?? '')]],
      [self::WEIGHT_KEYWORD, (array) ($analysis['keywords'] ?? [])],
      [self::WEIGHT_CATEGORY, [(string) ($analysis['category_guess'] ?? '')]],
      [self::WEIGHT_DESCRIPTION, [(string) ($analysis['description_short'] ?? '')]],
      [self::WEIGHT_ATTRIBUTE, array_merge((array) ($analysis['colors'] ?? []), (array) ($analysis['materials'] ?? []))],
    ];
    $terms = [];
    foreach ($sources as [$weight, $values]) {
      foreach ($values as $value) {
        foreach ($this->tokenize((string) $value) as $token) {
          $terms[$token] = max($terms[$token] ?? 0, $weight);
        }
      }
    }
    return $terms;
  }

  /**
   * Mots qui décrivent l'objet lui-même : titre et mots-clés de l'IA.
   *
   * @return array<string, bool>
   */
  protected function buildCoreTerms(array $analysis): array {
    $values = array_merge([(string) ($analysis['title_guess'] ?? '')], (array) ($analysis['keywords'] ?? []));
    $terms = [];
    foreach ($values as $value) {
      foreach ($this->tokenize((string) $value) as $token) {
        $terms[$token] = TRUE;
      }
    }
    return $terms;
  }

  /**
   * IDF type BM25 : proche de 0 pour un mot présent partout, élevé si rare.
   */
  protected function idf(array $corpus, string $token): float {
    $n = $corpus['n'];
    $df = min($corpus['df'][$token] ?? 0, $n);
    return log(1 + ($n - $df + 0.5) / ($df + 0.5));
  }

  /**
   * Découpe le texte formaté par ProductImageAnalyzer::formatSearchImageText().
   *
   * @return array{all: array<string, bool>, title: array<string, bool>, category: array<string, bool>}
   */
  protected function parseDocument(string $text): array {
    $doc = ['all' => [], 'title' => [], 'category' => []];
    $lines = preg_split('/\R/u', trim($text)) ?: [];
    foreach ($lines as $index => $line) {
      $line = trim($line);
      if ($line === '') {
        continue;
      }
      $tokens = array_fill_keys($this->tokenize($line), TRUE);
      if (preg_match('/^cat[ée]gorie\s*:/iu', $line)) {
        $doc['category'] = $tokens;
      }
      elseif ($index === 0 && !str_contains($line, ':')) {
        $doc['title'] = $tokens;
      }
      $doc['all'] += $tokens;
    }
    return $doc;
  }

}
