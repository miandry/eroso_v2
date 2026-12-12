<?php

namespace Drupal\mz_eroso_v2\Controller\ApiV3;

use Drupal\mz_eroso_v2\Controller\CaisseController;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API v3 — clients (CRUD), livraisons (lecture), caisse (lecture, admin),
 * documentation (OpenAPI JSON + page HTML).
 */
class MiscApiController extends ApiV3Base {

  /* ---------------------------------------------------------------- Clients */

  public function clients(Request $request): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    [$page, $limit] = $this->paging($request);
    $q = trim((string) $request->query->get('q', ''));
    $storage = $this->entityTypeManager()->getStorage('node');
    $base = function () use ($storage, $q) {
      $query = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'client');
      if ($q !== '') {
        $query->condition($query->orConditionGroup()->condition('title', $q, 'CONTAINS')->condition('field_phone', $q, 'CONTAINS')->condition('field_adresse', $q, 'CONTAINS'));
      }
      return $query;
    };
    $total = (int) $base()->count()->execute();
    $nids = $base()->sort('title')->range($page * $limit, $limit)->execute();
    $rows = array_map(fn ($n) => $this->clientOut($n), array_values($storage->loadMultiple($nids)));
    return $this->ok($rows, 200, ['page' => $page, 'limit' => $limit, 'total' => $total]);
  }

  public function client(Request $request, $nid): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $client = $this->loadClient($nid);
    if (!$client) {
      return $this->error(404, 'not_found', 'Client introuvable.');
    }
    $out = $this->clientOut($client);
    $orders = \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'order_commande')->condition('field_client', (int) $client->id())->sort('created', 'DESC')->range(0, 50)->execute();
    $out['orders'] = [];
    foreach (Node::loadMultiple($orders) as $o) {
      $out['orders'][] = ['nid' => (int) $o->id(), 'space' => 'commande', 'status' => $this->val($o, 'field_status_commande'), 'total' => (float) ($this->val($o, 'field_total') ?? 0), 'created' => (int) $o->getCreatedTime()];
    }
    return $this->ok($out);
  }

  public function clientStore(Request $request): JsonResponse {
    [$user, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $body = $this->body($request);
    $name = trim((string) ($body['name'] ?? $body['title'] ?? ''));
    if ($name === '') {
      return $this->error(422, 'validation', 'Données invalides.', ['name' => 'obligatoire']);
    }
    $phone = trim((string) ($body['phone'] ?? ''));
    if ($phone !== '' && empty($body['allow_duplicate'])) {
      $digits = preg_replace('/\D+/', '', $phone);
      $same = $digits !== '' ? \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'client')->condition('field_phone', $phone)->execute() : [];
      if ($same) {
        $dups = array_map(fn ($n) => $this->clientOut($n), array_values(Node::loadMultiple($same)));
        return $this->error(409, 'duplicate', 'Un client a déjà ce numéro. Envoyer allow_duplicate=true pour créer quand même.', [], ['duplicates' => $dups]);
      }
    }
    $client = Node::create(['type' => 'client', 'title' => $name, 'uid' => (int) $user->id(), 'status' => 1]);
    $client->set('field_phone', $phone);
    $client->set('field_adresse', trim((string) ($body['adresse'] ?? '')));
    $this->saveWithLog($client, 'création client', $user);
    return $this->ok($this->clientOut($client), 201);
  }

  public function clientUpdate(Request $request, $nid): JsonResponse {
    [$user, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $client = $this->loadClient($nid);
    if (!$client) {
      return $this->error(404, 'not_found', 'Client introuvable.');
    }
    $body = $this->body($request);
    $changes = [];
    if (array_key_exists('name', $body)) {
      if (trim((string) $body['name']) === '') {
        return $this->error(422, 'validation', 'Données invalides.', ['name' => 'ne peut pas être vide']);
      }
      $client->setTitle(trim((string) $body['name']));
      $changes[] = 'nom';
    }
    foreach (['phone' => 'field_phone', 'adresse' => 'field_adresse'] as $key => $field) {
      if (array_key_exists($key, $body)) {
        $client->set($field, trim((string) $body[$key]));
        $changes[] = $key;
      }
    }
    if ($changes) {
      $this->saveWithLog($client, 'modification client (' . implode(', ', $changes) . ')', $user);
    }
    return $this->ok($this->clientOut($client));
  }

  public function clientDestroy(Request $request, $nid): JsonResponse {
    [, $err] = $this->guard($request, TRUE);
    if ($err) {
      return $err;
    }
    $client = $this->loadClient($nid);
    if (!$client) {
      return $this->error(404, 'not_found', 'Client introuvable.');
    }
    $used = (int) \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'order_commande')->condition('field_client', (int) $client->id())->count()->execute();
    if ($used && !$request->query->get('force')) {
      return $this->error(409, 'in_use', "Client lié à $used commande(s). Ajouter ?force=1 pour le supprimer quand même.", [], ['orders' => $used]);
    }
    $client->delete();
    return $this->ok(['deleted' => (int) $nid, 'orders' => $used]);
  }

  private function loadClient($nid): ?NodeInterface {
    $node = ctype_digit((string) $nid) ? Node::load((int) $nid) : NULL;
    return ($node && $node->bundle() === 'client') ? $node : NULL;
  }

  private function clientOut(NodeInterface $c): array {
    return [
      'nid' => (int) $c->id(),
      'name' => $c->label(),
      'phone' => (string) ($this->val($c, 'field_phone') ?? ''),
      'adresse' => (string) ($this->val($c, 'field_adresse') ?? ''),
      'created' => (int) $c->getCreatedTime(),
    ];
  }

  /* ------------------------------------------------------------- Livraisons */

  public function livraisons(Request $request): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    [$page, $limit] = $this->paging($request);
    $from = self::ymd($request->query->get('date_from', ''));
    $to = self::ymd($request->query->get('date_to', ''));
    $livreur = (int) $request->query->get('livreur', 0);
    $storage = $this->entityTypeManager()->getStorage('node');
    $base = function () use ($storage, $from, $to, $livreur) {
      $query = $storage->getQuery()->accessCheck(FALSE)->condition('type', 'livraison');
      if ($from) {
        $query->condition('field_date_livraison', $from, '>=');
      }
      if ($to) {
        $query->condition('field_date_livraison', $to, '<=');
      }
      if ($livreur) {
        $query->condition('field_livreur', $livreur);
      }
      return $query;
    };
    $total = (int) $base()->count()->execute();
    $nids = $base()->sort('created', 'DESC')->range($page * $limit, $limit)->execute();
    $rows = array_map(fn ($n) => $this->livraisonOut($n), array_values($storage->loadMultiple($nids)));
    return $this->ok($rows, 200, ['page' => $page, 'limit' => $limit, 'total' => $total]);
  }

  public function livraison(Request $request, $nid): JsonResponse {
    [, $err] = $this->guard($request);
    if ($err) {
      return $err;
    }
    $node = ctype_digit((string) $nid) ? Node::load((int) $nid) : NULL;
    if (!$node || $node->bundle() !== 'livraison') {
      return $this->error(404, 'not_found', 'Livraison introuvable.');
    }
    return $this->ok($this->livraisonOut($node, TRUE));
  }

  private function livraisonOut(NodeInterface $l, bool $full = FALSE): array {
    $orders = $l->hasField('field_livraison_orders') ? $l->get('field_livraison_orders')->referencedEntities() : [];
    $out = [
      'nid' => (int) $l->id(),
      'title' => $l->label(),
      'date_livraison' => $this->val($l, 'field_date_livraison') ?? date('Y-m-d', (int) $l->getCreatedTime()),
      'livreur' => [
        'nid' => $this->val($l, 'field_livreur') !== NULL ? (int) $this->val($l, 'field_livreur') : NULL,
        'nom' => (string) ($this->val($l, 'field_livreur_nom') ?? ''),
        'telephone' => (string) ($this->val($l, 'field_livreur_telephone') ?? ''),
      ],
      'nombre_colis' => (int) ($this->val($l, 'field_nombre_colis') ?? count($orders)),
      'notes' => (string) ($this->val($l, 'field_info') ?? ''),
      'orders_count' => count($orders),
      'created' => (int) $l->getCreatedTime(),
    ];
    if ($full) {
      $out['orders'] = [];
      foreach ($orders as $o) {
        $space = $o->bundle() === 'order_commande' ? 'commande' : 'boutique';
        $out['orders'][] = [
          'nid' => (int) $o->id(),
          'space' => $space,
          'title' => $o->label(),
          'status' => $this->val($o, self::SPACES[$space]['status_field']),
          'total' => (float) ($this->val($o, 'field_total') ?? 0),
          'avance' => (float) ($this->val($o, 'field_avance') ?? 0),
          'colis_adresse' => (string) ($this->val($o, 'field_colis_adresse') ?? ''),
        ];
      }
    }
    return $out;
  }

  /* ----------------------------------------------------------------- Caisse */

  public function caisse(Request $request): JsonResponse {
    [, $err] = $this->guard($request, TRUE);
    if ($err) {
      return $err;
    }
    $query = array_filter([
      'space' => $request->query->get('space'),
      'status' => $request->query->get('status'),
      'q' => $request->query->get('q'),
      'date_from' => $request->query->get('date_from'),
      'date_to' => $request->query->get('date_to'),
      'page' => $request->query->get('page'),
      'limit' => $request->query->get('limit'),
    ], fn ($v) => $v !== NULL && $v !== '');
    [$code, $data] = $this->delegate(CaisseController::class, 'list', [], $request, 'GET', $query);
    if ($e = $this->delegatedError($code, $data)) {
      return $e;
    }
    return $this->ok($data['rows'] ?? [], 200, [
      'total' => $data['count'] ?? 0,
      'total_montant' => $data['total_montant'] ?? 0,
      'total_by_status' => $data['total_by_status'] ?? [],
    ]);
  }

  /* ---------------------------------------------------------- Documentation */

  public function openapi(): JsonResponse {
    $file = \Drupal::service('extension.list.module')->getPath('mz_eroso_v2') . '/docs/openapi.v3.json';
    $spec = json_decode((string) @file_get_contents($file), TRUE) ?: [];
    $spec['servers'] = [['url' => \Drupal::request()->getSchemeAndHttpHost()]];
    $response = new JsonResponse($spec);
    $response->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $response;
  }

  public function docs(): Response {
    $file = \Drupal::service('extension.list.module')->getPath('mz_eroso_v2') . '/docs/API_V3.md';
    $md = htmlspecialchars((string) @file_get_contents($file), ENT_QUOTES);
    $html = '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
      . '<title>Eroso API v3</title><style>'
      . 'body{margin:0;background:#fafaf7;color:#1f2328;font:15px/1.6 system-ui,-apple-system,"Segoe UI",sans-serif}'
      . 'main{max-width:960px;margin:0 auto;padding:32px 20px}'
      . 'pre.md{white-space:pre-wrap;word-wrap:break-word;background:#fff;border:1px solid #e3e1da;border-radius:8px;padding:24px;font:13px/1.55 ui-monospace,Menlo,monospace}'
      . 'a{color:#0b5c4a}</style></head><body><main>'
      . '<p><a href="/api/v3/openapi.json">openapi.json</a> (Swagger / Postman / Insomnia)</p>'
      . '<pre class="md">' . $md . '</pre></main></body></html>';
    return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
  }

}
