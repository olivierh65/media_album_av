<?php

namespace Drupal\media_album_av\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\media_album_av\Service\AlbumConfigService;
use Drupal\media_album_av_common\Service\DirectoryService;
use Drupal\taxonomy\Entity\Vocabulary;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Controller for Taxonomy Manager modal and API.
 */
class TaxonomyManagerController extends ControllerBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The album config service.
   *
   * @var \Drupal\media_album_av\Service\AlbumConfigService
   */
  protected $albumConfig;

  /**
   * The directory service (from ).
   *
   * @var \Drupal\media_album_av_common\Service\DirectoryService
   */
  protected $directoryService;

  /**
   * Constructs a TaxonomyManagerController object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\media_album_av\Service\AlbumConfigService $album_config
   *   The album config service.
   * @param \Drupal\media_album_av_common\Service\DirectoryService $directory_service
   *   The directory service.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    AlbumConfigService $album_config,
    DirectoryService $directory_service,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->albumConfig = $album_config;
    $this->directoryService = $directory_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('media_album_av.album_config'),
      $container->get('media_album_av_common.directory_service')
    );
  }

  /**
   * Modal page for taxonomy manager.
   *
   * @param string $vocabulary_id
   *   The vocabulary ID.
   *
   * @return array
   *   Render array for modal.
   */
  public function modal($vocabulary_id) {
    if (!$this->isAllowedVocabulary($vocabulary_id)) {
      return ['#markup' => '<p>' . $this->t('Vocabulary not allowed.') . '</p>'];
    }
    // Verify vocabulary exists.
    try {
      $vocabulary = Vocabulary::load($vocabulary_id);
      if (!$vocabulary) {
        throw new \Exception('Vocabulary not found');
      }
    }
    catch (\Exception $e) {
      return [
        '#markup' => '<p>' . $this->t('Vocabulary not found.') . '</p>',
      ];
    }

    return [
      '#theme' => 'taxonomy_manager_modal',
      '#vocabulary_id' => $vocabulary_id,
      '#vocabulary_label' => $vocabulary->label(),
      '#attached' => [
        'library' => [
          'media_album_av/taxonomy-manager-modal',
          'media_album_av_common/jstree',
        ],
      ],
    ];
  }

  /**
   * Get tree data as JSON for jsTree.
   *
   * @param string $vocabulary_id
   *   The vocabulary ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response with tree data.
   */
  public function getTreeJson($vocabulary_id) {
    if (!$this->isAllowedVocabulary($vocabulary_id)) {
      return new JsonResponse(['error' => 'Vocabulary not allowed'], 403);
    }
    try {
      $vocabulary = Vocabulary::load($vocabulary_id);
      if (!$vocabulary) {
        return new JsonResponse(['error' => 'Vocabulary not found'], 404);
      }

      // Use DirectoryService to build tree structure.
      $tree = $this->directoryService->getDirectoryTreeData($vocabulary_id, NULL);

      return new JsonResponse($tree);
    }
    catch (\Exception $e) {
      return new JsonResponse([
        'error' => $e->getMessage(),
      ], 400);
    }
  }

  /**
   * Get modal content as HTML (for AJAX loading).
   *
   * @param string $vocabulary_id
   *   The vocabulary ID.
   *
   * @return array
   *   Render array for modal content only (no page wrapper).
   */
  public function modalContent($vocabulary_id) {
    if (!$this->isAllowedVocabulary($vocabulary_id)) {
      return ['#markup' => '<p>' . $this->t('Vocabulary not allowed.') . '</p>'];
    }
    // Verify vocabulary exists.
    try {
      $vocabulary = Vocabulary::load($vocabulary_id);
      if (!$vocabulary) {
        throw new \Exception('Vocabulary not found');
      }
    }
    catch (\Exception $e) {
      return [
        '#markup' => '<p>' . $this->t('Vocabulary not found.') . '</p>',
      ];
    }

    return [
      '#theme' => 'taxonomy_manager_modal',
      '#vocabulary_id' => $vocabulary_id,
      '#vocabulary_label' => $vocabulary->label(),
      '#attached' => [
        'library' => [
          'media_album_av/taxonomy-manager-modal',
          'media_album_av_common/jstree',
        ],
      ],
    ];
  }

  /**
   * Whether a vocabulary is allowed in the album taxonomy manager.
   *
   * SEC-11 : le modal ne doit pas exposer l'arbre de n'importe quel
   * vocabulaire (admin-only inclus). On se limite aux vocabulaires album.
   */
  private function isAllowedVocabulary(string $vocabulary_id): bool {
    $allowed = array_filter([
      $this->albumConfig->getEventVocabulary(),
      $this->albumConfig->getEventGroupVocabulary(),
      $this->albumConfig->getPreferredMediaDirectoryVocabulary(),
    ]);
    return in_array($vocabulary_id, $allowed, TRUE);
  }
}
