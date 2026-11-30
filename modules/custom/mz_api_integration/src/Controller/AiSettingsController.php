<?php

namespace Drupal\mz_api_integration\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\mz_api_integration\Service\AiProviderSettings;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * API réglages IA (fournisseur actif : Gemini, Claude, ChatGPT).
 */
class AiSettingsController extends ControllerBase {

  public function __construct(
    protected AiProviderSettings $providerSettings,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new static(
      $container->get('mz_api_integration.provider_settings'),
    );
  }

  /**
   * GET — fournisseur IA actif et options disponibles.
   */
  public function getSettings(Request $request): JsonResponse {
    $user = $this->authenticateRequest($request);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    if (!$this->isAdministrator($user)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Accès réservé aux administrateurs.'], 403);
    }

    return new JsonResponse([
      'status' => TRUE,
      ...$this->providerSettings->getSettingsSummary(),
    ]);
  }

  /**
   * POST — enregistre le fournisseur IA actif.
   */
  public function saveSettings(Request $request): JsonResponse {
    if ($request->getMethod() !== 'POST') {
      return new JsonResponse(['status' => FALSE, 'message' => 'POST required'], 405);
    }

    $body = json_decode($request->getContent(), TRUE);
    if (!is_array($body)) {
      $body = [];
    }
    if ($request->request->count()) {
      $body = array_merge($body, $request->request->all());
    }

    $user = $this->authenticateRequest($request, $body);
    if (!$user) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Non autorisé'], 401);
    }
    if (!$this->isAdministrator($user)) {
      return new JsonResponse(['status' => FALSE, 'message' => 'Accès réservé aux administrateurs.'], 403);
    }

    $provider = trim((string) ($body['ai_provider'] ?? ''));
    if ($provider === '') {
      return new JsonResponse(['status' => FALSE, 'message' => 'Paramètre ai_provider requis.'], 400);
    }

    try {
      $this->providerSettings->saveActiveProvider($provider);
    }
    catch (\InvalidArgumentException $e) {
      return new JsonResponse(['status' => FALSE, 'message' => $e->getMessage()], 400);
    }
    catch (\RuntimeException $e) {
      return new JsonResponse(['status' => FALSE, 'message' => $e->getMessage()], 409);
    }

    return new JsonResponse([
      'status' => TRUE,
      'message' => 'Fournisseur IA mis à jour.',
      ...$this->providerSettings->getSettingsSummary(),
    ]);
  }

  protected function isAdministrator(UserInterface $user): bool {
    return in_array('administrator', $user->getRoles(), TRUE);
  }

  /**
   * Auth token (Bearer / header / query / body preferred over cookie).
   *
   * Tries each candidate until one validates so a stale auth_token cookie
   * cannot shadow a valid localStorage Bearer/?token= (common in production).
   */
  private function authenticateRequest(Request $request, $body = NULL) {
    if (!\Drupal::hasService('api_solutions.api_crud')) {
      return NULL;
    }

    $candidates = [];

    $auth_header = $request->headers->get('Authorization');
    if ($auth_header && preg_match('/Bearer\s+(.+)/i', $auth_header, $matches)) {
      $candidates[] = trim($matches[1]);
    }

    $header_token = $request->headers->get('X-Auth-Token');
    if (is_string($header_token) && $header_token !== '') {
      $candidates[] = trim($header_token);
    }

    if ($request->query->has('token')) {
      $candidates[] = trim((string) $request->query->get('token'));
    }

    if (is_array($body) && !empty($body['token'])) {
      $candidates[] = (string) $body['token'];
    }

    if ($request->request->has('token')) {
      $candidates[] = (string) $request->request->get('token');
    }

    $cookie_token = $request->cookies->get('auth_token');
    if (is_string($cookie_token) && $cookie_token !== '') {
      $candidates[] = $cookie_token;
    }

    $candidates = array_values(array_unique(array_filter($candidates, static function ($t) {
      return is_string($t) && $t !== '';
    })));

    $service = \Drupal::service('api_solutions.api_crud');
    foreach ($candidates as $token) {
      $user = $service->validateBearerToken($token);
      if ($user) {
        return $user;
      }
    }

    return NULL;
  }

}
