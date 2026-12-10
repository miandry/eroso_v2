<?php

namespace Drupal\mz_eroso_v2;

/**
 * Détection (lecture seule) des commandes en double.
 *
 * Boutique (order_local) et sur commande (order_commande) :
 *  - double   : mêmes articles (produit × quantité × attributs) + même total
 *               + même client (si connu), créées dans la fenêtre ;
 *  - probable : même client + même total dans la fenêtre, articles différents ;
 *  - panier   : ligne de panier rattachée à plusieurs commandes.
 *
 * Utilisé par la page /admin/eroso/order-doubles et le script
 * scripts/devel-check-order-doubles.php.
 */
class DuplicateOrderFinder {

  public const SPACES = [
    'boutique' => ['bundle' => 'order_local', 'status' => 'field_status_local', 'client' => FALSE],
    'commande' => ['bundle' => 'order_commande', 'status' => 'field_status_commande', 'client' => TRUE],
  ];

  /**
   * Analyse les commandes.
   *
   * @return array
   *   Par espace : ['orders' => int, 'groups' => [[type, orders[], articles[]]],
   *   'shared' => [cart_nid => order_nids[]]].
   */
  /**
   * Commandes analysées au dernier find(), par espace.
   *
   * @var array
   */
  private $orders = [];

  public function find(int $window_hours = 48, bool $include_cancelled = FALSE): array {
    $this->orders = [];
    $db = \Drupal::database();
    $schema = $db->schema();
    $window = max(1, $window_hours) * 3600;
    $skip_status = $include_cancelled ? [] : ['annuler', 'annule', 'demande_web'];
    $result = [];

    foreach (self::SPACES as $space => $def) {
      $bundle = $def['bundle'];

      $q = $db->select('node_field_data', 'n');
      $q->condition('n.type', $bundle)->condition('n.default_langcode', 1);
      $q->fields('n', ['nid', 'title', 'created']);
      $q->leftJoin('users_field_data', 'u', 'u.uid = n.uid');
      $q->addField('u', 'name', 'author');
      $q->leftJoin('node__field_total', 't', 't.entity_id = n.nid AND t.deleted = 0');
      $q->addField('t', 'field_total_value', 'total');
      $q->leftJoin('node__' . $def['status'], 's', 's.entity_id = n.nid AND s.deleted = 0');
      $q->addField('s', $def['status'] . '_value', 'status');
      $q->leftJoin('node__field_avance', 'av', 'av.entity_id = n.nid AND av.deleted = 0');
      $q->addField('av', 'field_avance_value', 'avance');
      $q->leftJoin('node__field_info', 'fi', 'fi.entity_id = n.nid AND fi.deleted = 0');
      $q->addField('fi', 'field_info_value', 'info');
      if ($def['client'] && $schema->tableExists('node__field_client')) {
        $q->leftJoin('node__field_client', 'fc', 'fc.entity_id = n.nid AND fc.deleted = 0');
        $q->leftJoin('node_field_data', 'cn', 'cn.nid = fc.field_client_target_id AND cn.default_langcode = 1');
        $q->addField('fc', 'field_client_target_id', 'client_nid');
        $q->addField('cn', 'title', 'client_name');
      }

      $orders = [];
      foreach ($q->execute() as $r) {
        if (isset($orders[$r->nid])) {
          continue;
        }
        $status = (string) ($r->status ?? '');
        if (in_array($status, $skip_status, TRUE)) {
          continue;
        }
        $from_info = self::clientFromInfo($r->info ?? '');
        $orders[(int) $r->nid] = [
          'nid' => (int) $r->nid,
          'space' => $space,
          'title' => (string) $r->title,
          'created' => (int) $r->created,
          'author' => (string) ($r->author ?? ''),
          'status' => $status !== '' ? $status : 'sans statut',
          'total' => round((float) ($r->total ?? 0), 2),
          'avance' => round((float) ($r->avance ?? 0), 2),
          'client' => !empty($r->client_name) ? (string) $r->client_name : $from_info,
          'client_key' => !empty($r->client_nid) ? 'c' . $r->client_nid : ($from_info !== '' ? 'i' . self::normalize($from_info) : ''),
          'lines' => [],
          'labels' => [],
          'title_lines' => [],
          'items' => [],
          'carts' => [],
          'shared' => FALSE,
        ];
      }

      // Lignes de panier (toutes, pour repérer les lignes partagées).
      $lq = $db->select('node__field_carts', 'oc');
      $lq->condition('oc.bundle', $bundle)->condition('oc.deleted', 0);
      $lq->addField('oc', 'entity_id', 'order_nid');
      $lq->addField('oc', 'field_carts_target_id', 'cart_nid');
      $lq->leftJoin('node__field_product_id', 'p', 'p.entity_id = oc.field_carts_target_id AND p.deleted = 0');
      $lq->addField('p', 'field_product_id_target_id', 'pid');
      $lq->leftJoin('node_field_data', 'pn', 'pn.nid = p.field_product_id_target_id AND pn.default_langcode = 1');
      $lq->addField('pn', 'title', 'product');
      $lq->leftJoin('node__field_quantite', 'qt', 'qt.entity_id = oc.field_carts_target_id AND qt.deleted = 0');
      $lq->addField('qt', 'field_quantite_value', 'qty');
      if ($schema->tableExists('node__field_sku')) {
        $lq->leftJoin('node__field_sku', 'sk', 'sk.entity_id = p.field_product_id_target_id AND sk.deleted = 0');
        $lq->addField('sk', 'field_sku_value', 'sku');
      }
      if ($schema->tableExists('node__field_attributs')) {
        $lq->leftJoin('node__field_attributs', 'a', 'a.entity_id = oc.field_carts_target_id AND a.deleted = 0');
        $lq->addField('a', 'field_attributs_value', 'attrs');
      }
      $cart_owners = [];
      foreach ($lq->execute() as $l) {
        $cart_owners[(int) $l->cart_nid][(int) $l->order_nid] = TRUE;
        if (!isset($orders[$l->order_nid])) {
          continue;
        }
        $attrs = '';
        if (!empty($l->attrs)) {
          $decoded = json_decode((string) $l->attrs, TRUE);
          if (is_array($decoded) && $decoded) {
            ksort($decoded);
            $attrs = implode(', ', array_map('strval', $decoded));
          }
        }
        $qty = (int) ($l->qty ?? 0);
        $key = (int) ($l->pid ?? 0) . 'x' . $qty . ($attrs !== '' ? '[' . $attrs . ']' : '');
        $name = $l->product ?: ((int) $l->pid ? 'produit #' . (int) $l->pid : 'ligne #' . (int) $l->cart_nid . ' sans produit');
        $orders[$l->order_nid]['lines'][] = $key;
        $orders[$l->order_nid]['carts'][] = (int) $l->cart_nid;
        $orders[$l->order_nid]['labels'][$key] = trim($name) . ($attrs !== '' ? " ($attrs)" : '') . " ×$qty";
        // Clé par nom de produit (les catalogues boutique / sur commande diffèrent).
        // Clé produit commune aux deux catalogues : SKU, sinon nom normalisé.
        $sku = self::normalize((string) ($l->sku ?? ''));
        $item = $sku !== '' ? 'sku:' . $sku : 'nom:' . self::normalize((string) ($l->product ?: '#' . (int) $l->cart_nid));
        $orders[$l->order_nid]['items'][] = $item;
        $orders[$l->order_nid]['title_lines'][] = $item . ($attrs !== '' ? '[' . self::normalize($attrs) . ']' : '') . 'x' . $qty;
      }

      $shared = [];
      foreach ($cart_owners as $cart_nid => $owners) {
        if (count($owners) > 1) {
          $shared[$cart_nid] = array_keys($owners);
          foreach ($owners as $onid => $_) {
            if (isset($orders[$onid])) {
              $orders[$onid]['shared'] = TRUE;
            }
          }
        }
      }

      $groups = [];

      // Doubles : mêmes articles + même total + même client (si connu).
      $by_sig = [];
      foreach ($orders as $o) {
        if (!$o['lines']) {
          continue;
        }
        $lines = $o['lines'];
        sort($lines);
        $by_sig[implode('|', $lines) . '#' . $o['total'] . '#' . $o['client_key']][] = $o;
      }
      $in_double = [];
      foreach ($this->clusters($by_sig, $window) as $group) {
        $groups[] = ['type' => 'double', 'orders' => $group, 'articles' => array_values($group[0]['labels'])];
        foreach ($group as $o) {
          $in_double[$o['nid']] = TRUE;
        }
      }

      // Probables : même client + même total, articles différents.
      $by_client = [];
      foreach ($orders as $o) {
        if ($o['client_key'] === '' || $o['total'] <= 0) {
          continue;
        }
        $by_client[$o['client_key'] . '#' . $o['total']][] = $o;
      }
      foreach ($this->clusters($by_client, $window) as $group) {
        $group = array_values(array_filter($group, static fn ($o) => empty($in_double[$o['nid']])));
        if (count($group) >= 2) {
          $groups[] = ['type' => 'probable', 'orders' => $group, 'articles' => []];
        }
      }

      $this->orders[$space] = $orders;
      $result[$space] = [
        'orders' => count($orders),
        'groups' => $groups,
        'shared' => $shared,
      ];
    }
    return $result;
  }

  /**
   * Doublons ENTRE ESPACES : la même vente enregistrée en boutique
   * (order_local) ET en sur commande (order_commande). À appeler après find().
   *
   * Paire boutique ↔ commande créées dans la fenêtre, si :
   *  (a) mêmes articles (SKU ou nom normalisé × quantité × attributs) ;
   *  (b) même client (nom normalisé) + même total ;
   *  (c) même total + au moins un article commun.
   *
   * @return array
   *   [['boutique' => order, 'commande' => order, 'rank' => 1..3, 'reason' => string]]
   *   triées par force du motif puis date.
   */
  public function crossPairs(int $window_hours = 48): array {
    $window = max(1, $window_hours) * 3600;
    $pairs = [];
    foreach ($this->orders['boutique'] ?? [] as $b) {
      $b_lines = $b['title_lines'];
      sort($b_lines);
      $b_client = self::normalize($b['client']);
      foreach ($this->orders['commande'] ?? [] as $c) {
        if (abs($b['created'] - $c['created']) > $window) {
          continue;
        }
        $c_lines = $c['title_lines'];
        sort($c_lines);
        $same_total = $b['total'] > 0 && $b['total'] == $c['total'];
        $reasons = [];
        if ($b_lines && $b_lines === $c_lines) {
          $reasons[1] = 'mêmes articles' . ($same_total ? ' + même total' : '');
        }
        if ($same_total && $b_client !== '' && $b_client === self::normalize($c['client'])) {
          $reasons[2] = 'même client + total';
        }
        if ($same_total && array_intersect($b['items'], $c['items'])) {
          $reasons[3] = 'même total + article commun';
        }
        if (!$reasons) {
          continue;
        }
        ksort($reasons);
        $pairs[] = [
          'boutique' => $b,
          'commande' => $c,
          'rank' => array_key_first($reasons),
          'reason' => implode(' ; ', $reasons),
        ];
      }
    }
    usort($pairs, static fn ($x, $y) => [$x['rank'], $x['boutique']['created']] <=> [$y['rank'], $y['boutique']['created']]);
    return $pairs;
  }

  /**
   * Commandes récentes semblables à une commande en cours de saisie.
   *
   * Cherche dans les DEUX espaces (annulées / demandes web exclues), parmi
   * les commandes créées depuis $hours heures.
   *
   * @param string $space
   *   'boutique' ou 'commande' (espace de la nouvelle commande).
   * @param array $items
   *   [['product_nid' => int, 'quantity' => int, 'prix_unitaire' => float, 'attributes' => [nom => valeur]]]
   * @param string $client
   *   Nom du client (sur commande) ou notes (boutique : client lu dans les notes).
   * @param int $client_nid
   *   Client (sur commande) s'il est connu.
   *
   * @return array
   *   Au plus $limit commandes, les plus proches d'abord, avec 'reason' et 'rank'.
   */
  public function similarTo(string $space, array $items, string $client = '', int $client_nid = 0, int $hours = 48, int $limit = 5): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $lines = $title_lines = $keys = [];
    $total = 0.0;
    foreach ($items as $item) {
      $pid = (int) ($item['product_nid'] ?? $item['product_id'] ?? 0);
      $qty = (int) ($item['quantity'] ?? 0);
      if ($pid <= 0 || $qty <= 0) {
        continue;
      }
      $total += (float) ($item['prix_unitaire'] ?? 0) * $qty;
      $attrs_map = is_array($item['attributes'] ?? NULL) ? $item['attributes'] : [];
      ksort($attrs_map);
      $attrs = implode(', ', array_map('strval', $attrs_map));
      $lines[] = $pid . 'x' . $qty . ($attrs !== '' ? '[' . $attrs . ']' : '');
      $product = $storage->load($pid);
      $sku = ($product && $product->hasField('field_sku')) ? self::normalize((string) ($product->get('field_sku')->value ?? '')) : '';
      $key = $sku !== '' ? 'sku:' . $sku : 'nom:' . self::normalize($product ? $product->label() : '#' . $pid);
      $keys[] = $key;
      $title_lines[] = $key . ($attrs !== '' ? '[' . self::normalize($attrs) . ']' : '') . 'x' . $qty;
    }
    if (!$lines) {
      return [];
    }
    sort($lines);
    sort($title_lines);
    $total = round($total, 2);
    $client_name = $space === 'boutique' ? self::clientFromInfo($client) : trim($client);
    if ($client_nid > 0 && ($c = $storage->load($client_nid))) {
      $client_name = $c->label();
    }
    $client_norm = self::normalize($client_name);

    $this->find($hours, FALSE);
    $since = \Drupal::time()->getRequestTime() - max(1, $hours) * 3600;
    $found = [];
    foreach ($this->orders as $o_space => $orders) {
      foreach ($orders as $o) {
        if ($o['created'] < $since) {
          continue;
        }
        $same_space = $o_space === $space;
        $o_lines = $same_space ? $o['lines'] : $o['title_lines'];
        sort($o_lines);
        $same_total = $total > 0 && $o['total'] == $total;
        $same_client = ($client_nid > 0 && $o['client_key'] === 'c' . $client_nid)
          || ($client_norm !== '' && $client_norm === self::normalize($o['client']));
        $reasons = [];
        if ($o_lines === ($same_space ? $lines : $title_lines)) {
          $reasons[1] = 'mêmes articles' . ($same_total ? ' + même total' : '');
        }
        if ($same_client && $same_total) {
          $reasons[2] = 'même client + même total';
        }
        if ($same_total && array_intersect($keys, $o['items'])) {
          $reasons[3] = 'même total + article commun';
        }
        if (!$reasons) {
          continue;
        }
        ksort($reasons);
        $found[] = [
          'space' => $o_space,
          'nid' => $o['nid'],
          'created' => $o['created'],
          'status' => $o['status'],
          'total' => $o['total'],
          'avance' => $o['avance'],
          'client' => $o['client'] !== '' ? $o['client'] : $o['author'],
          'items' => array_values($o['labels']),
          'rank' => array_key_first($reasons),
          'reason' => implode(' ; ', $reasons),
        ];
      }
    }
    usort($found, static fn ($a, $b) => [$a['rank'], -$a['created']] <=> [$b['rank'], -$b['created']]);
    return array_slice($found, 0, $limit);
  }

  /**
   * Regroupe par clé puis découpe en grappes dans la fenêtre (plus ancienne d'abord).
   */
  private function clusters(array $by_key, int $window): array {
    $out = [];
    foreach ($by_key as $list) {
      if (count($list) < 2) {
        continue;
      }
      usort($list, static fn ($a, $b) => [$a['created'], $a['nid']] <=> [$b['created'], $b['nid']]);
      $group = [array_shift($list)];
      foreach ($list as $o) {
        if ($o['created'] - end($group)['created'] <= $window) {
          $group[] = $o;
        }
        else {
          if (count($group) > 1) {
            $out[] = $group;
          }
          $group = [$o];
        }
      }
      if (count($group) > 1) {
        $out[] = $group;
      }
    }
    return $out;
  }

  /**
   * Nom du client tiré des notes : « Client : … », sinon 1re ligne non-article.
   */
  public static function clientFromInfo($info): string {
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $info))));
    foreach ($lines as $line) {
      if (preg_match('/^client\s*:\s*(.+)$/iu', $line, $m)) {
        return trim($m[1]);
      }
    }
    foreach ($lines as $line) {
      if (!preg_match('/\bx\s*\d+\b.*\bar\b/iu', $line)) {
        return $line;
      }
    }
    return '';
  }

  private static function normalize(string $text): string {
    $text = mb_strtolower(trim($text));
    if (function_exists('transliterator_transliterate')) {
      $text = (string) transliterator_transliterate('Any-Latin; Latin-ASCII', $text);
    }
    elseif (class_exists('\Drupal')) {
      $text = \Drupal::transliteration()->transliterate($text, 'fr');
    }
    return (string) preg_replace('/\s+/u', ' ', $text);
  }

}
