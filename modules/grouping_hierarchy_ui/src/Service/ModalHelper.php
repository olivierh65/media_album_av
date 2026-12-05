<?php

declare(strict_types=1);

namespace Drupal\grouping_hierarchy_ui\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\media_album_av_common\Service\TaxonomyHierarchyProvider as CommonProvider;

/**
 * Prépare la structure de données exposée à la modale d'ordonnancement.
 *
 * Construit, pour chaque niveau configuré, un tableau de termes déjà
 * réordonné selon l'état persisté. La sortie est prête à être rendue par
 * Twig et consommée par le behavior JS.
 */
class ModalHelper {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected HierarchyManager $hierarchyManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ?TaxonomyHierarchyProvider $provider = NULL,
    protected ?CommonProvider $commonProvider = NULL,
  ) {}

  /**
   * Provider canonique (common). Lazy pour compatibilité.
   */
  protected function commonProvider(): ?CommonProvider {
    if (!$this->commonProvider && \Drupal::hasService('media_album_av_common.taxonomy_hierarchy_provider')) {
      $this->commonProvider = \Drupal::service('media_album_av_common.taxonomy_hierarchy_provider');
    }
    return $this->commonProvider;
  }

  /**
   * Construit le tableau des niveaux + termes pour la modale.
   *
   * @return array
   *   [
   *     'max_levels' => int,
   *     'levels' => [
   *        [
   *          'level' => int,
   *          'field_id' => string,
   *          'vocabularies' => string[],
   *          'label' => string,
   *          'terms' => [ ['id'=>int,'label'=>string,'vid'=>string], ... ]
   *        ], ...
   *     ]
   *   ]
   */
  public function buildHierarchyData(): array {
    // Source unique de lecture : le provider canonique (common), toujours
    // disponible (même module que le widget). Aucun fallback legacy.
    // La modale globale n'a pas d'album : pas de filtre "utilisés"
    // (tous les termes des vocabulaires configurés).
    $common = $this->commonProvider();
    $ordered = $this->hierarchyManager->getOrderedLevels();
      $levels = [];
      $position = 1;
      $used_fields = [];
      foreach ($ordered as $level => $cfg) {
        if (empty($cfg['field_id'])) {
          continue;
        }
        $terms = $common->getTerms(
          $cfg['field_id'],
          $cfg['vocabularies'] ?? [],
          [],
          NULL,
          $this->hierarchyManager->getTermOrder($cfg['field_id'])
        );
        $levels[] = [
          'level' => $position,
          'field_id' => $cfg['field_id'],
          'prefixed_field' => $cfg['field_id'],
          'vocabularies' => $cfg['vocabularies'] ?? [],
          'label' => $this->buildLevelLabel($cfg),
          'terms' => $terms,
        ];
        $used_fields[$cfg['field_id']] = TRUE;
        $position++;
      }
      $pool = [];
      $taxonomies = [];
      foreach ($common->getAllTaxonomies() as $taxo) {
        $taxo['terms'] = $common->getTerms(
          $taxo['field_id'],
          $taxo['vocabularies'],
          [],
          NULL,
          $this->hierarchyManager->getTermOrder($taxo['field_id'])
        );
        $taxo['in_levels'] = isset($used_fields[$taxo['field_id']]);
        $taxonomies[] = $taxo;
        if (!isset($used_fields[$taxo['field_id']])) {
          $pool[] = $taxo;
        }
      }
      return [
        'max_levels' => $this->hierarchyManager->getMaxLevels(),
        'levels' => $levels,
        'pool' => $pool,
        'taxonomies' => $taxonomies,
        'album_id' => 0,
      ];
  }

  /**
   * Libellé lisible d'un niveau (vocabulaire principal + champ).
   */
  protected function buildLevelLabel(array $cfg): string {
    $vids = $cfg['vocabularies'] ?? [];
    $vname = '';
    if (!empty($vids)) {
      try {
        $vocab = $this->entityTypeManager
          ->getStorage('taxonomy_vocabulary')
          ->load(reset($vids));
        if ($vocab) {
          $vname = $vocab->label();
        }
      } catch (\Throwable $e) {
        $vname = reset($vids);
      }
    }
    $fieldId = $cfg['field_id'] ?? '';
    if ($vname !== '' && $fieldId !== '') {
      return $vname . ' (' . $fieldId . ')';
    }
    return $fieldId !== '' ? $fieldId : ('Niveau ' . ($cfg['level'] ?? 1));
  }

}
