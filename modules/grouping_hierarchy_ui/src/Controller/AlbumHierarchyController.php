<?php

declare(strict_types=1);

namespace Drupal\grouping_hierarchy_ui\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\grouping_hierarchy_ui\Service\AlbumHierarchyService;
use Drupal\grouping_hierarchy_ui\Service\TaxonomyHierarchySaver;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Per-album hierarchy modal: renders and saves the grouping order of one
 * album (stored in its JSON grouping field).
 */
class AlbumHierarchyController extends ControllerBase {

  public function __construct(
    protected AlbumHierarchyService $albumHierarchy,
    protected ?TaxonomyHierarchySaver $saver = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('grouping_hierarchy_ui.album_hierarchy'),
      $container->has('grouping_hierarchy_ui.taxonomy_saver') ? $container->get('grouping_hierarchy_ui.taxonomy_saver') : NULL
    );
  }

  /**
   * Renders the modal content for an album.
   */
  public function openModal(NodeInterface $node) {
    if ($node->bundle() !== 'media_album_av') {
      throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }
    $data = $this->albumHierarchy->buildAlbumHierarchy($node);

    $token = \Drupal::csrfToken()->get('grouping_hierarchy_ui.album_save');

    $build = [
      '#theme' => 'grouping_hierarchy_ui_modal',
      '#hierarchy' => $data,
      '#attached' => [
        'library' => ['grouping_hierarchy_ui/grouping_hierarchy_ui.modal'],
        'drupalSettings' => [
          'grouping_hierarchy_ui' => [
            'saveUrl' => Url::fromRoute('grouping_hierarchy_ui.album_save', ['node' => $node->id()])->toString(),
            'saveToken' => $token,
            'termsUrl' => Url::fromRoute('media_album_av_common.hierarchy_terms', [
              'node' => $node->id(),
              'prefixed_field' => 'FIELD',
            ])->toString(),
          ],
        ],
      ],
    ];
    $build['#cache'] = [
      'tags' => $node->getCacheTags(),
      'contexts' => ['user.permissions'],
      'max-age' => 0,
    ];
    return $build;
  }

  /**
   * AJAX endpoint saving the album hierarchy (POST JSON).
   */
  public function saveOrders(NodeInterface $node, Request $request): JsonResponse {
    if ($node->bundle() !== 'media_album_av') {
      return new JsonResponse(['status' => 'error', 'message' => 'Not an album.'], 404);
    }
    if (!$node->access('update')) {
      return new JsonResponse(['status' => 'error', 'message' => 'Access denied.'], 403);
    }
    $token = $request->headers->get('X-CSRF-Token', '');
    if (!\Drupal::csrfToken()->validate($token, 'grouping_hierarchy_ui.album_save')) {
      return new JsonResponse(['status' => 'error', 'message' => 'Token CSRF invalide.'], 403);
    }
    $payload = json_decode((string) $request->getContent(), TRUE);
    if (!is_array($payload)) {
      return new JsonResponse(['status' => 'error', 'message' => 'Payload JSON invalide.'], 400);
    }
    try {
      // Écriture centralisée dans le saver (source unique d'écriture).
      $result = $this->saver
        ? $this->saver->saveAlbumHierarchy($node, $payload)
        : $this->albumHierarchy->saveAlbumHierarchy($node, $payload);
      return new JsonResponse($result);
    }
    catch (\Throwable $e) {
      return new JsonResponse(['status' => 'error', 'message' => $e->getMessage()], 500);
    }
  }

}
