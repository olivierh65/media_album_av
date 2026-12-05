<?php

declare(strict_types=1);

namespace Drupal\grouping_hierarchy_ui\Service;

use Drupal\media_album_av_common\Service\TaxonomyHierarchyProvider as CommonProvider;
use Drupal\node\NodeInterface;

/**
 * Alias de compatibilité vers le service canonique.
 *
 * @deprecated Utiliser media_album_av_common.taxonomy_hierarchy_provider
 *   (Drupal\media_album_av_common\Service\TaxonomyHierarchyProvider).
 *   Conservé pour ne pas casser les appelants existants.
 */
class TaxonomyHierarchyProvider extends CommonProvider {

  public function __construct(
    \Drupal\Core\Config\ConfigFactoryInterface $configFactory,
    \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager,
    \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager,
    \Drupal\media_album_av_common\Service\AlbumGroupingFieldsService $groupingFieldsService,
    protected ?HierarchyManager $hierarchyManager = NULL,
  ) {
    parent::__construct($configFactory, $entityTypeManager, $entityFieldManager, $groupingFieldsService);
  }

  /**
   * {@inheritdoc}
   *
   * Signature historique conservée : l'ordre global (State API) est
   * résolu ici via le HierarchyManager.
   */
  public function getTerms(string $field_id, array $vids, array $album_weights = [], ?array $used_tids = NULL, array $global_order = []): array {
    if (empty($global_order) && $this->hierarchyManager) {
      $global_order = $this->hierarchyManager->getTermOrder($field_id);
    }
    return parent::getTerms($field_id, $vids, $album_weights, $used_tids, $global_order);
  }

  /**
   * Payload global historique (sans album) : pas de filtre "utilisés".
   */
  public function buildGlobalPayload(): array {
    $ordered = $this->hierarchyManager ? $this->hierarchyManager->getOrderedLevels() : [];
    $levels = [];
    $position = 1;
    $used_fields = [];
    foreach ($ordered as $level => $cfg) {
      if (empty($cfg['field_id'])) {
        continue;
      }
      $terms = $this->getTerms($cfg['field_id'], $cfg['vocabularies'] ?? []);
      $levels[] = [
        'level' => $position,
        'field_id' => $cfg['field_id'],
        'prefixed_field' => $cfg['field_id'],
        'vocabularies' => $cfg['vocabularies'] ?? [],
        'label' => $cfg['field_id'],
        'terms' => $terms,
      ];
      $used_fields[$cfg['field_id']] = TRUE;
      $position++;
    }

    $pool = [];
    $taxonomies = [];
    foreach ($this->getAllTaxonomies() as $taxo) {
      $taxo['terms'] = $this->getTerms($taxo['field_id'], $taxo['vocabularies']);
      if (isset($used_fields[$taxo['field_id']])) {
        $taxo['in_levels'] = TRUE;
        $taxonomies[] = $taxo;
        continue;
      }
      $taxo['in_levels'] = FALSE;
      $pool[] = $taxo;
      $taxonomies[] = $taxo;
    }

    return [
      'max_levels' => $this->hierarchyManager ? $this->hierarchyManager->getMaxLevels() : 5,
      'levels' => $levels,
      'pool' => $pool,
      'taxonomies' => $taxonomies,
      'album_id' => 0,
    ];
  }

  /**
   * Payload album historique : filtre "termes utilisés" + ordres globaux.
   */
  public function buildAlbumPayload(NodeInterface $album, array $global_levels = [], int $max_levels = 5, array $global_term_orders = []): array {
    if (empty($global_levels) && $this->hierarchyManager) {
      $global_levels = $this->hierarchyManager->getOrderedLevels();
    }
    if ($max_levels === 5 && $this->hierarchyManager) {
      $max_levels = $this->hierarchyManager->getMaxLevels();
    }
    if (empty($global_term_orders) && $this->hierarchyManager) {
      foreach ($this->getAllTaxonomies() as $taxo) {
        $global_term_orders[$taxo['field_id']] = $this->hierarchyManager->getTermOrder($taxo['field_id']);
      }
    }
    return parent::buildAlbumPayload($album, $global_levels, $max_levels, $global_term_orders);
  }

}
