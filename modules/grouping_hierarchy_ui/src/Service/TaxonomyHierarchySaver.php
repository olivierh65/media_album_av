<?php

declare(strict_types=1);

namespace Drupal\grouping_hierarchy_ui\Service;

use Drupal\media_album_av_common\Service\TaxonomyHierarchySaver as CommonSaver;
use Drupal\node\NodeInterface;

/**
 * Alias de compatibilité vers le service canonique.
 *
 * @deprecated Utiliser media_album_av_common.taxonomy_hierarchy_saver
 *   (Drupal\media_album_av_common\Service\TaxonomyHierarchySaver).
 */
class TaxonomyHierarchySaver extends CommonSaver {

  public function __construct(
    TaxonomyHierarchyProvider $provider,
    protected ?HierarchyManager $hierarchyManager = NULL,
  ) {
    parent::__construct($provider);
  }

  /**
   * Sauve l'ordre global (modale globale, State API).
   */
  public function saveGlobalHierarchy(array $payload): array {
    if ($this->hierarchyManager) {
      return $this->hierarchyManager->saveFromPayload($payload);
    }
    return ['status' => 'ok', 'levels' => 0, 'terms' => 0];
  }

  /**
   * {@inheritdoc}
   */
  public function saveAlbumHierarchy(NodeInterface $album, array $payload): array {
    return parent::saveAlbumHierarchy($album, $payload);
  }

}
