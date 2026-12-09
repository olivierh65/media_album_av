<?php

namespace Drupal\media_album_av_phash\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\media_album_av_phash\Service\PerceptualHashService;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Reorders an album's medias by visual similarity (nearest-neighbour).
 *
 * The resulting order is the delta order of the node's media reference
 * field — the same order the light table drag & drop persists — so the
 * reordered album is immediately visible in the light table, where the
 * medias are now chained from most to least similar.
 */
class SimilarityReorderForm extends FormBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The perceptual hash service.
   *
   * @var \Drupal\media_album_av_phash\Service\PerceptualHashService
   */
  protected $hashService;

  /**
   * Constructs a SimilarityReorderForm.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, PerceptualHashService $hash_service) {
    $this->entityTypeManager = $entity_type_manager;
    $this->hashService = $hash_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('entity_type.manager'), $container->get('media_album_av_phash.hash'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'media_album_av_phash_reorder_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $storage = $form_state->getStorage();
    $form['node'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Album (nœud)'),
      '#target_type' => 'node',
      '#default_value' => isset($storage['nid']) ? $this->entityTypeManager->getStorage('node')->load($storage['nid']) : NULL,
      '#required' => TRUE,
      '#description' => $this->t("Album dont les médias seront réordonnés par similarité visuelle."),
    ];
    $form['compute_missing'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Calculer les empreintes manquantes (génère les dérivés medium si besoin)'),
      '#default_value' => $storage['compute_missing'] ?? TRUE,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['preview'] = [
      '#type' => 'submit',
      '#value' => $this->t('Aperçu'),
      '#submit' => ['::previewSubmit'],
    ];
    if (!empty($storage['preview'])) {
      $form['preview'] = $storage['preview'];
      $form['actions']['apply'] = [
        '#type' => 'submit',
        '#value' => $this->t('Appliquer ce nouvel ordre'),
        '#button_type' => 'primary',
        '#submit' => ['::applySubmit'],
      ];
    }
    return $form;
  }

  /**
   * Validates the selected node (must have a media reference field).
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $node = $this->loadNode($form_state);
    if ($node === NULL) {
      $form_state->setErrorByName('node', $this->t('Album introuvable.'));
      return;
    }
    if ($this->hashService->findMediaReferenceField($node) === NULL) {
      $form_state->setErrorByName('node', $this->t("Ce nœud n'a pas de champ de référence vers des médias."));
    }
  }

  /**
   * Preview handler: stores the computed preview and rebuilds.
   */
  public function previewSubmit(array &$form, FormStateInterface $form_state) {
    $node = $this->loadNode($form_state);
    $compute_missing = (bool) $form_state->getValue('compute_missing');
    $preview = $this->buildPreview($node, $compute_missing);
    $form_state->setStorage([
      'nid' => (int) $node->id(),
      'compute_missing' => $compute_missing,
      'preview' => $preview,
    ]);
    $form_state->setRebuild(TRUE);
  }

  /**
   * Apply handler: persists the similarity order on the node.
   */
  public function applySubmit(array &$form, FormStateInterface $form_state) {
    $node = $this->loadNode($form_state);
    $compute_missing = (bool) $form_state->getValue('compute_missing');
    $summary = $this->hashService->reorderNodeBySimilarity($node, $compute_missing);
    if ($summary['success']) {
      $this->messenger()->addStatus($this->t('@msg (@total médias, @computed empreintes calculées, @missing sans empreinte).', [
        '@msg' => $summary['message'],
        '@total' => $summary['total'],
        '@computed' => $summary['computed'],
        '@missing' => $summary['missing'],
      ]));
    }
    else {
      $this->messenger()->addError($this->t('Échec : @msg', ['@msg' => $summary['message']]));
    }
    $form_state->setStorage([]);
    $form_state->setRebuild(TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // Default submit button is a no-op: preview/apply handle the flow.
  }

  /**
   * Loads the node from the form value.
   */
  protected function loadNode(FormStateInterface $form_state): ?NodeInterface {
    $nid = $form_state->getValue('node');
    if (is_object($nid)) {
      $nid = $nid->id();
    }
    if ($nid === NULL || $nid === '') {
      return NULL;
    }
    $node = $this->entityTypeManager->getStorage('node')->load((int) $nid);
    return $node instanceof NodeInterface ? $node : NULL;
  }

  /**
   * Builds the preview element for an album.
   */
  protected function buildPreview(NodeInterface $node, bool $compute_missing): array {
    $field = $this->hashService->findMediaReferenceField($node);
    $ids = [];
    foreach ($node->get($field)->getValue() as $item) {
      if (!empty($item['target_id'])) {
        $ids[] = (int) $item['target_id'];
      }
    }
    $medias = $this->entityTypeManager->getStorage('media')->loadMultiple($ids);
    $hashes = [];
    $known = 0;
    foreach ($ids as $mid) {
      $hash = isset($medias[$mid]) ? $this->hashService->getMediaHash($medias[$mid]) : NULL;
      $hashes[$mid] = $hash;
      $known += $hash !== NULL ? 1 : 0;
    }
    $ordered = $this->hashService->orderIdsBySimilarity($hashes, $ids);
    $changed = $ordered !== $ids;
    $preview_ids = array_slice($ordered, 0, 10);
    $element = [
      '#type' => 'details',
      '#title' => $this->t('Aperçu — @total médias, @known avec empreinte', [
        '@total' => count($ids),
        '@known' => $known,
      ]),
      '#open' => TRUE,
    ];
    $element['summary'] = [
      '#markup' => $changed
        ? $this->t("L'ordre actuel sera modifié. Premiers médias après tri : @ids", ['@ids' => implode(', ', $preview_ids)])
        : $this->t("L'ordre actuel est déjà l'ordre de similarité (premiers : @ids).", ['@ids' => implode(', ', $preview_ids)]),
    ];
    if ($known < count($ids)) {
      $element['missing_note'] = [
        '#markup' => $compute_missing
          ? $this->t("@missing médias sans empreinte : elles seront calculées à l'application.", ['@missing' => count($ids) - $known])
          : $this->t("@missing médias sans empreinte : ils resteront en fin d'album. Lancez d'abord le calcul en batch pour un meilleur résultat.", ['@missing' => count($ids) - $known]),
      ];
    }
    return $element;
  }

}
