<?php

declare(strict_types=1);

namespace Drupal\grouping_hierarchy_ui\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\grouping_hierarchy_ui\Service\HierarchyManager;
use Drupal\grouping_hierarchy_ui\Service\ModalHelper;
use Drupal\grouping_hierarchy_ui\Service\TaxonomyHierarchySaver;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Rend la modale d'ordonnancement et expose l'endpoint de sauvegarde AJAX.
 */
class ModalController extends ControllerBase {

  public function __construct(
    protected ModalHelper $modalHelper,
    protected HierarchyManager $hierarchyManager,
    protected ?TaxonomyHierarchySaver $saver = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('grouping_hierarchy_ui.modal_helper'),
      $container->get('grouping_hierarchy_ui.hierarchy_manager'),
      $container->has('grouping_hierarchy_ui.taxonomy_saver') ? $container->get('grouping_hierarchy_ui.taxonomy_saver') : NULL
    );
  }

  /**
   * Rendu du contenu de la modale (HTML).
   */
  public function openModal() {
    $data = $this->modalHelper->buildHierarchyData();

    // Token CSRF pour le POST de sauvegarde.
    $token = \Drupal::getContainer()->get('csrf_token')->get('grouping_hierarchy_ui.save');

    $build = [
      '#theme' => 'grouping_hierarchy_ui_modal',
      '#hierarchy' => $data,
      '#attached' => [
        'library' => ['grouping_hierarchy_ui/grouping_hierarchy_ui.modal'],
        'drupalSettings' => [
          'grouping_hierarchy_ui' => [
            'saveUrl' => Url::fromRoute('grouping_hierarchy_ui.save')->toString(),
            'saveToken' => $token,
          ],
        ],
      ],
    ];

    // Le rendu AJAX Drupal attend une structure de commande: on renvoie
    // le render array directement; le MainViewSubscriber s'en occupe pour
    // une requête de type dialog. On ajoute des metas de cache.
    $build['#cache'] = [
      'tags' => ['config:grouping_hierarchy_ui.settings'],
      'max-age' => 0,
    ];
    return $build;
  }

  /**
   * Endpoint de sauvegarde AJAX (POST JSON).
   */
  public function saveOrders(Request $request): JsonResponse {
    // Vérification du token CSRF passé en header.
    $token = $request->headers->get('X-CSRF-Token', '');
    $valid = \Drupal::getContainer()->get('csrf_token')->validate($token, 'grouping_hierarchy_ui.save');
    if (!$valid) {
      return new JsonResponse([
        'status' => 'error',
        'message' => 'Token CSRF invalide.',
      ], 403);
    }

    $body = (string) $request->getContent();
    $payload = json_decode($body, TRUE);
    if (!is_array($payload)) {
      return new JsonResponse([
        'status' => 'error',
        'message' => 'Payload JSON invalide.',
      ], 400);
    }
    try {
      // Écriture centralisée dans le saver (source unique d'écriture).
      $result = $this->saver
        ? $this->saver->saveGlobalHierarchy($payload)
        : $this->hierarchyManager->saveFromPayload($payload);
      return new JsonResponse($result);
    } catch (\Throwable $e) {
      return new JsonResponse([
        'status' => 'error',
        'message' => $e->getMessage(),
      ], 500);
    }
  }

}
