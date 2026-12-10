<?php

namespace Drupal\mz_eroso_v2\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\mz_eroso_v2\Controller\OrderLocalController;
use Drupal\node\Entity\Node;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirmation de suppression d'une commande (admin).
 *
 * /admin/eroso/order-delete/{space}/{nid}?destination=…
 * Même traitement que l'API /api/v2/order/delete
 * (OrderLocalController::deleteOrderNode).
 */
class OrderDeleteConfirmForm extends ConfirmFormBase {

  private const BUNDLES = ['boutique' => 'order_local', 'commande' => 'order_commande'];

  /**
   * @var \Drupal\node\Entity\Node|null
   */
  protected $order;

  /**
   * @var string
   */
  protected $space = '';

  public function getFormId() {
    return 'mz_eroso_v2_order_delete_confirm';
  }

  public function buildForm(array $form, FormStateInterface $form_state, $space = NULL, $nid = NULL) {
    $this->space = (string) $space;
    $order = Node::load((int) $nid);
    if (!isset(self::BUNDLES[$this->space]) || !$order || $order->bundle() !== self::BUNDLES[$this->space]) {
      throw new NotFoundHttpException();
    }
    $this->order = $order;

    $status_field = $this->space === 'boutique' ? 'field_status_local' : 'field_status_commande';
    $status = $order->hasField($status_field) ? (string) ($order->get($status_field)->value ?? '') : '';
    $total = $order->hasField('field_total') ? (float) ($order->get('field_total')->value ?? 0) : 0.0;
    $avance = $order->hasField('field_avance') ? (float) ($order->get('field_avance')->value ?? 0) : 0.0;

    $items = [];
    $shared = $this->sharedCartIds($order);
    foreach ($order->get('field_carts')->referencedEntities() as $cart) {
      $product = $cart->hasField('field_product_id') ? $cart->get('field_product_id')->entity : NULL;
      $qty = (int) ($cart->get('field_quantite')->value ?? 0);
      $label = ($product ? $product->label() : 'Ligne #' . $cart->id() . ' sans produit') . ' ×' . $qty;
      if (in_array((int) $cart->id(), $shared, TRUE)) {
        $label .= ' — ligne partagée avec une autre commande : conservée';
      }
      $items[] = $label;
    }

    $form['details'] = [
      '#type' => 'container',
      'info' => [
        '#theme' => 'item_list',
        '#items' => [
          $this->t('Commande : #@nid « @title »', ['@nid' => $order->id(), '@title' => $order->label()]),
          $this->t('Espace : @s', ['@s' => $this->space === 'boutique' ? 'Boutique' : 'Sur commande']),
          $this->t('Créée le : @d', ['@d' => date('d/m/Y H:i', (int) $order->getCreatedTime())]),
          $this->t('Statut : @s', ['@s' => $status ?: '—']),
          $this->t('Total : @t Ar', ['@t' => number_format($total, 0, ',', ' ')]),
          $avance > 0 ? $this->t('Avance : @a Ar (les lignes de caisse liées seront supprimées)', ['@a' => number_format($avance, 0, ',', ' ')]) : $this->t('Avance : aucune'),
        ],
      ],
      'items' => [
        '#theme' => 'item_list',
        '#title' => $this->t('Articles'),
        '#items' => $items ?: [$this->t('Aucun article')],
      ],
      'warning' => [
        '#markup' => '<p><strong>' . ($this->space === 'boutique' && !in_array($status, ['annuler', 'annule', 'demande_web'], TRUE)
          ? $this->t('Le stock des articles sera remis en boutique.')
          : $this->t('Aucun mouvement de stock.')) . '</strong> ' . $this->t('La commande est aussi retirée des livraisons.') . '</p>',
      ],
    ];

    return parent::buildForm($form, $form_state);
  }

  public function getQuestion() {
    return $this->t('Supprimer définitivement la commande #@nid ?', ['@nid' => $this->order ? $this->order->id() : '']);
  }

  public function getDescription() {
    return $this->t('Cette action est irréversible.');
  }

  public function getConfirmText() {
    return $this->t('Supprimer');
  }

  public function getCancelUrl() {
    return Url::fromRoute('mz_eroso_v2.order_doubles');
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $nid = (int) $this->order->id();
    try {
      $controller = OrderLocalController::create(\Drupal::getContainer());
      $result = $controller->deleteOrderNode($this->order, $this->space, $this->currentUser());
      $msg = $this->t('Commande #@nid supprimée.', ['@nid' => $nid]);
      if ($result['restored']) {
        $msg .= ' ' . $this->t('Stock remis : @r.', ['@r' => implode(', ', $result['restored'])]);
      }
      if ($result['caisse_deleted']) {
        $msg .= ' ' . $this->t('@n ligne(s) de caisse supprimée(s).', ['@n' => $result['caisse_deleted']]);
      }
      if ($result['kept_carts']) {
        $msg .= ' ' . $this->t('Lignes panier partagées conservées : #@c.', ['@c' => implode(', #', $result['kept_carts'])]);
      }
      $this->messenger()->addStatus($msg);
    }
    catch (\Throwable $e) {
      $this->getLogger('mz_eroso_v2')->error('Delete order (admin) #@nid: @msg', ['@nid' => $nid, '@msg' => $e->getMessage()]);
      $this->messenger()->addError($this->t('Erreur lors de la suppression : @m', ['@m' => $e->getMessage()]));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  /**
   * Lignes de cette commande aussi rattachées à une autre commande.
   */
  private function sharedCartIds(Node $order): array {
    $ids = array_map(static fn ($v) => (int) ($v['target_id'] ?? 0), $order->get('field_carts')->getValue());
    $ids = array_values(array_filter($ids));
    if (!$ids) {
      return [];
    }
    return array_map('intval', \Drupal::database()->select('node__field_carts', 'oc')
      ->fields('oc', ['field_carts_target_id'])
      ->condition('oc.field_carts_target_id', $ids, 'IN')
      ->condition('oc.entity_id', (int) $order->id(), '<>')
      ->condition('oc.deleted', 0)
      ->distinct()
      ->execute()
      ->fetchCol());
  }

}
