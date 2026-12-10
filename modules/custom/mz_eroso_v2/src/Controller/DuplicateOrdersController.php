<?php

namespace Drupal\mz_eroso_v2\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\mz_eroso_v2\DuplicateOrderFinder;
use Symfony\Component\HttpFoundation\Request;

/**
 * Page admin : commandes en double (boutique + sur commande).
 *
 * GET /admin/eroso/order-doubles?hours=48&cancelled=0
 * Lecture seule ; chaque ligne propose un lien vers la page de confirmation
 * de suppression (/admin/eroso/order-delete/{space}/{nid}).
 */
class DuplicateOrdersController extends ControllerBase {

  private const SPACE_LABELS = ['boutique' => 'Boutique', 'commande' => 'Sur commande'];
  private const TYPE_LABELS = [
    'double' => 'DOUBLE',
    'probable' => 'PROBABLE',
    'croise' => 'BOUTIQUE ↔ COMMANDE',
    'croise_probable' => 'BOUTIQUE ↔ COMMANDE (probable)',
  ];

  public function page(Request $request): array {
    $hours = max(1, min(24 * 90, (int) $request->query->get('hours', 48)));
    $include_cancelled = (bool) $request->query->get('cancelled', 0);
    $finder = new DuplicateOrderFinder();
    $data = $finder->find($hours, $include_cancelled);
    $pairs = $finder->crossPairs($hours);
    // Chemin interne (sans préfixe de langue) pour ?destination=.
    $here = '/admin/eroso/order-doubles?hours=' . $hours . '&cancelled=' . (int) $include_cancelled;

    $build = ['#cache' => ['max-age' => 0]];

    $build['filters'] = [
      '#type' => 'inline_template',
      '#template' => '<form method="get" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin:0 0 16px">
        <label>Fenêtre : <select name="hours">{% for h, l in options %}<option value="{{ h }}"{{ h == hours ? " selected" }}>{{ l }}</option>{% endfor %}</select></label>
        <label><input type="checkbox" name="cancelled" value="1"{{ cancelled ? " checked" }}> Inclure annulées / demandes web</label>
        <button type="submit" class="button">Analyser</button>
      </form>',
      '#context' => [
        'hours' => $hours,
        'cancelled' => $include_cancelled,
        'options' => [24 => '24 h', 48 => '48 h', 168 => '7 jours', 720 => '30 jours'],
      ],
    ];

    $summary = [];
    foreach ($data as $space => $info) {
      $doubles = count(array_filter($info['groups'], static fn ($g) => $g['type'] === 'double'));
      $probables = count($info['groups']) - $doubles;
      $summary[] = [
        self::SPACE_LABELS[$space],
        $info['orders'],
        $doubles,
        $probables,
        count($info['shared']),
      ];
    }
    $build['summary'] = [
      '#type' => 'table',
      '#caption' => $this->t('Résumé (fenêtre @h h, @c)', ['@h' => $hours, '@c' => $include_cancelled ? 'annulées incluses' : 'annulées exclues']),
      '#header' => ['Espace', 'Commandes analysées', 'Groupes DOUBLE', 'Groupes PROBABLE', 'Lignes panier partagées'],
      '#rows' => $summary,
      '#footer' => [[
        ['data' => ['#markup' => '<strong>Boutique ↔ Sur commande</strong>']],
        ['data' => ['#markup' => '<strong>' . count($pairs) . ' paire(s)</strong> enregistrée(s) dans les deux espaces'], 'colspan' => 4],
      ]],
    ];

    // Entre espaces : même vente en boutique ET en sur commande.
    $cross_rows = [];
    foreach ($pairs as $k => $pair) {
      foreach (['boutique', 'commande'] as $i => $space) {
        $o = $pair[$space];
        $cross_rows[] = [
          'data' => array_values(array_filter([
            $i === 0 ? ['data' => ['#markup' => '<strong>Paire #' . ($k + 1) . '</strong><br><span style="font-size:12px">' . htmlspecialchars($pair['reason']) . '</span>'], 'rowspan' => 2] : NULL,
            self::SPACE_LABELS[$space],
            Link::fromTextAndUrl('#' . $o['nid'], Url::fromUserInput('/dashboard/commande/' . $space . '/' . $o['nid'], ['attributes' => ['target' => '_blank']])),
            date('d/m/Y H:i', $o['created']),
            $o['status'],
            ['data' => number_format($o['total'], 0, ',', ' ') . ' Ar', 'style' => 'white-space:nowrap;text-align:right'],
            ['data' => $o['avance'] > 0 ? number_format($o['avance'], 0, ',', ' ') . ' Ar' : '—', 'style' => 'white-space:nowrap;text-align:right'],
            $o['client'] !== '' ? $o['client'] : ($o['author'] ?: '—'),
            implode(' ; ', array_values($o['labels'])) ?: '—',
            ['data' => $this->actionCell($o, NULL, $here)],
          ], static fn ($c) => $c !== NULL)),
          'style' => 'background:' . ($pair['rank'] === 1 ? '#ede9fe' : '#f5f3ff'),
        ];
      }
    }
    $build['cross'] = [
      '#type' => 'table',
      '#caption' => $this->t('Entre espaces : même vente en boutique ET en sur commande — à vous de choisir laquelle supprimer'),
      '#header' => ['Paire / motif', 'Espace', 'Commande', 'Date', 'Statut', 'Total', 'Avance', 'Client / auteur', 'Articles', 'Action'],
      '#rows' => $cross_rows,
      '#empty' => $this->t('Aucune commande présente dans les deux espaces.'),
    ];

    // Groupes double / probable.
    $rows = [];
    $n = 0;
    foreach ($data as $space => $info) {
      foreach ($info['groups'] as $group) {
        $n++;
        $bg = $group['type'] === 'double' ? '#fef2f2' : '#fffbeb';
        foreach ($group['orders'] as $i => $o) {
          $keep = $i === 0;
          $rows[] = [
            'data' => [
              $i === 0 ? ['data' => ['#markup' => '<strong>' . self::TYPE_LABELS[$group['type']] . '</strong> #' . $n], 'rowspan' => count($group['orders'])] : NULL,
              self::SPACE_LABELS[$space],
              Link::fromTextAndUrl('#' . $o['nid'], Url::fromUserInput('/dashboard/commande/' . $space . '/' . $o['nid'], ['attributes' => ['target' => '_blank']])),
              date('d/m/Y H:i', $o['created']),
              $o['status'],
              ['data' => number_format($o['total'], 0, ',', ' ') . ' Ar', 'style' => 'white-space:nowrap;text-align:right'],
              $o['client'] !== '' ? $o['client'] : ($o['author'] ?: '—'),
              implode(' ; ', array_values($o['labels'])) ?: '—',
              ['data' => $this->actionCell($o, $keep, $here)],
            ],
            'style' => 'background:' . $bg,
          ];
        }
      }
    }
    // Retire les cellules NULL (rowspan).
    foreach ($rows as &$row) {
      $row['data'] = array_values(array_filter($row['data'], static fn ($c) => $c !== NULL));
    }
    unset($row);

    $build['groups'] = [
      '#type' => 'table',
      '#caption' => $this->t('Commandes en double — la plus ancienne de chaque groupe est « à garder »'),
      '#header' => ['Groupe', 'Espace', 'Commande', 'Date', 'Statut', 'Total', 'Client / auteur', 'Articles', 'Action'],
      '#rows' => $rows,
      '#empty' => $this->t('Aucune commande en double.'),
    ];

    // Lignes panier partagées.
    $shared_rows = [];
    foreach ($data as $space => $info) {
      foreach ($info['shared'] as $cart_nid => $order_nids) {
        $links = array_map(static fn ($nid) => Link::fromTextAndUrl('#' . $nid, Url::fromUserInput('/dashboard/commande/' . $space . '/' . $nid, ['attributes' => ['target' => '_blank']]))->toString(), $order_nids);
        $shared_rows[] = [
          self::SPACE_LABELS[$space],
          '#' . $cart_nid,
          ['data' => ['#markup' => implode(', ', $links)]],
        ];
      }
    }
    $build['shared'] = [
      '#type' => 'table',
      '#caption' => $this->t('Lignes panier rattachées à plusieurs commandes (non supprimées ni remises en stock lors d’une suppression)'),
      '#header' => ['Espace', 'Ligne panier', 'Commandes'],
      '#rows' => $shared_rows,
      '#empty' => $this->t('Aucune ligne partagée.'),
    ];

    return $build;
  }

  /**
   * Cellule action : « à garder » ou lien de suppression (avec confirmation).
   */
  private function actionCell(array $o, ?bool $keep, string $destination): array {
    $url = Url::fromRoute('mz_eroso_v2.order_delete_confirm', ['space' => $o['space'], 'nid' => $o['nid']], [
      'query' => ['destination' => $destination],
      'attributes' => [
        'class' => ['button', 'button--small', $keep === TRUE ? '' : 'button--danger'],
        'style' => 'margin:0',
      ],
    ]);
    $out = [];
    if ($keep === NULL) {
      // Entre espaces : pas de suggestion.
    }
    elseif ($keep) {
      $out['keep'] = ['#markup' => '<div style="color:#047857;font-weight:600;margin-bottom:4px">À garder</div>'];
    }
    else {
      $out['hint'] = ['#markup' => '<div style="color:#b91c1c;font-weight:600;margin-bottom:4px">Suggestion : supprimer</div>'];
    }
    $out['link'] = Link::fromTextAndUrl($this->t('Supprimer'), $url)->toRenderable();
    if (!empty($o['shared'])) {
      $out['shared'] = ['#markup' => '<div style="font-size:12px;color:#92400e">Ligne panier partagée : conservée</div>'];
    }
    return $out;
  }

}
