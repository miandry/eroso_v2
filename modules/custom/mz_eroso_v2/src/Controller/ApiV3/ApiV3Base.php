<?php

namespace Drupal\mz_eroso_v2\Controller\ApiV3;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Base commune de l'API v3 (/api/v3/...).
 *
 * - Authentification : jeton « Bearer » (POST /api_solutions/user/login),
 *   en-tête Authorization, X-Api-Token ou cookie auth_token.
 * - Réponses JSON : succès {data, meta?} ; erreur {error, message, fields?}.
 * - Rôles : lecture et écriture = administrator ou content_editor ;
 *   suppressions et actions sensibles = administrator.
 * - Les règles métier existantes (stock, attributs, avance, caisse, journal
 *   des révisions) sont réutilisées en appelant les endpoints v1/v2 en interne
 *   avec le jeton de l'appelant (voir delegate()).
 */
abstract class ApiV3Base extends ControllerBase {

  public const SPACES = [
    'boutique' => ['bundle' => 'order_local', 'cart' => 'cart', 'product' => 'product', 'status_field' => 'field_status_local'],
    'commande' => ['bundle' => 'order_commande', 'cart' => 'cart_commande', 'product' => 'product_commande', 'status_field' => 'field_status_commande'],
  ];

  /**
   * Jeton de la requête (Bearer, X-Api-Token, cookie).
   */
  protected function token(Request $request): string {
    $header = (string) $request->headers->get('Authorization', '');
    if (preg_match('/Bearer\s+(.+)/i', $header, $m)) {
      return trim($m[1]);
    }
    return trim((string) ($request->headers->get('X-Api-Token') ?: $request->cookies->get('auth_token', '')));
  }

  /**
   * Utilisateur authentifié + contrôle de rôle, ou réponse d'erreur.
   *
   * @return array
   *   [AccountInterface|null $user, JsonResponse|null $error]
   */
  protected function guard(Request $request, bool $admin_only = FALSE): array {
    $token = $this->token($request);
    $user = $token !== '' ? \Drupal::service('api_solutions.api_crud')->validateBearerToken($token) : NULL;
    if (!$user || !$user->isActive()) {
      return [NULL, $this->error(401, 'unauthorized', 'Jeton absent, invalide ou expiré (POST /api_solutions/user/login).')];
    }
    $roles = $user->getRoles();
    $is_admin = in_array('administrator', $roles, TRUE);
    if ($admin_only && !$is_admin) {
      return [NULL, $this->error(403, 'forbidden', 'Action réservée aux administrateurs.')];
    }
    if (!$is_admin && !in_array('content_editor', $roles, TRUE)) {
      return [NULL, $this->error(403, 'forbidden', 'Rôle administrator ou content_editor requis.')];
    }
    return [$user, NULL];
  }

  protected function isAdmin(AccountInterface $user): bool {
    return in_array('administrator', $user->getRoles(), TRUE);
  }

  /**
   * Corps JSON de la requête (tableau vide si absent ou invalide).
   */
  protected function body(Request $request): array {
    $body = json_decode((string) $request->getContent(), TRUE);
    return is_array($body) ? $body : [];
  }

  protected function ok($data, int $code = 200, array $meta = []): JsonResponse {
    $out = ['data' => $data];
    if ($meta) {
      $out['meta'] = $meta;
    }
    return new JsonResponse($out, $code);
  }

  protected function error(int $code, string $error, string $message, array $fields = [], array $extra = []): JsonResponse {
    $out = ['error' => $error, 'message' => $message];
    if ($fields) {
      $out['fields'] = $fields;
    }
    return new JsonResponse($out + $extra, $code);
  }

  /**
   * Page / limite depuis la query (?page=0&limit=20, limite max 100).
   */
  protected function paging(Request $request, int $default = 20): array {
    $limit = max(1, min(100, (int) $request->query->get('limit', $default)));
    $page = max(0, (int) $request->query->get('page', 0));
    return [$page, $limit];
  }

  /**
   * Appelle en interne un endpoint existant avec le jeton de l'appelant.
   *
   * @return array
   *   [int $http_code, array $data] : réponse décodée de l'endpoint.
   */
  protected function delegate(string $class, string $method, array $body, Request $original, string $http_method = 'POST', array $query = []): array {
    $internal = Request::create('/api/v3/internal', $http_method, $query, [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token($original),
    ], $http_method === 'GET' ? NULL : json_encode($body));
    $controller = $class::create(\Drupal::getContainer());
    $response = $controller->{$method}($internal);
    $data = json_decode((string) $response->getContent(), TRUE);
    return [$response->getStatusCode(), is_array($data) ? $data : []];
  }

  /**
   * Résultat d'un endpoint délégué → réponse v3 (erreur si status = FALSE).
   */
  protected function delegatedError(int $code, array $data): ?JsonResponse {
    $failed = $code >= 400 || (isset($data['status']) && $data['status'] === FALSE);
    if (!$failed) {
      return NULL;
    }
    $code = $code >= 400 ? $code : 422;
    $map = [400 => 'bad_request', 401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found', 405 => 'method_not_allowed', 409 => 'conflict', 422 => 'unprocessable'];
    $extra = array_diff_key($data, array_flip(['status', 'message']));
    return $this->error($code, $map[$code] ?? 'error', (string) ($data['message'] ?? 'Erreur.'), (array) ($data['errors'] ?? []), $extra);
  }

  /**
   * Valeur scalaire d'un champ (ou NULL si absent / vide).
   */
  protected function val($node, string $field) {
    if (!$node->hasField($field) || $node->get($field)->isEmpty()) {
      return NULL;
    }
    $item = $node->get($field)->first();
    return $item->target_id ?? $item->value ?? NULL;
  }

  /**
   * Date Y-m-d valide, sinon NULL.
   */
  protected static function ymd($value): ?string {
    $value = trim((string) $value);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
      return NULL;
    }
    return $value;
  }

  /**
   * Enregistre avec un message dans le journal des révisions.
   */
  protected function saveWithLog($node, string $message, AccountInterface $user): void {
    \Drupal::service('mz_eroso_v2.node_revision')->save($node, 'API v3 : ' . $message, (int) $user->id());
  }

}
