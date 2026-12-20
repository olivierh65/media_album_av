<?php

declare(strict_types=1);

namespace Drupal\grouping_hierarchy_ui\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\media_album_av_common\Service\AlbumGroupingFieldsService;
use Drupal\media_album_av_common\Service\TaxonomyHierarchyProvider as CommonProvider;
use Drupal\media_album_av_common\Service\TaxonomyHierarchySaver as CommonSaver;
use Drupal\node\NodeInterface;

/**
 * Reads and writes the per-album grouping hierarchy.
 *
 * The hierarchy is stored on the album node itself, in the JSON grouping
 * field (default: field_media_album_av_grouping), one item per level:
 * {"field": "node:xxx" | "media:yyy", "terms": {tid: weight, ...}}.
 * Non-grouping items (caption_field, image_style, ...) are preserved.
 *
 * This is the per-album counterpart of HierarchyManager (which stores a
 * global order in State API): the modal UI is shared, the persistence
 * differs.
 */
class AlbumHierarchyService {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected HierarchyManager $hierarchyManager,
    protected \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager,
    protected AlbumGroupingFieldsService $groupingFieldsService,
    protected ?CommonProvider $commonProvider = NULL,
    protected ?CommonSaver $commonSaver = NULL,
    protected ?TaxonomyHierarchyProvider $provider = NULL,
    protected ?TaxonomyHierarchySaver $saver = NULL,
  ) {}

  /**
   * Provider canonique (media_album_av_common, source unique).
   */
  protected function commonProvider(): CommonProvider {
    if (!$this->commonProvider) {
      $this->commonProvider = new CommonProvider(
        $this->configFactory,
        $this->entityTypeManager,
        $this->entityFieldManager,
        $this->groupingFieldsService,
      );
    }
    return $this->commonProvider;
  }

  /**
   * Provider (source unique de lecture). Lazy pour compatibilité.
   */
  protected function provider(): CommonProvider {
    return $this->commonProvider ?? $this->provider ?? $this->commonProvider();
  }

  /**
   * Saver canonique (media_album_av_common, écriture unique).
   */
  protected function commonSaver(): CommonSaver {
    if (!$this->commonSaver) {
      $this->commonSaver = new CommonSaver($this->commonProvider());
    }
    return $this->commonSaver;
  }

  /**
   * Saver (écriture). Lazy pour compatibilité.
   */
  protected function saver(): CommonSaver {
    return $this->commonSaver ?? $this->saver ?? $this->commonSaver();
  }

  /**
   * Name of the JSON grouping field on the album node.
   */
  public function getGroupingFieldName(): string {
    return $this->provider()->getGroupingFieldName();
  }

  /**
   * Load the grouping levels of an album.
   *
   * @return array
   *   List of ['field' => 'node:xxx'|'media:yyy', 'terms' => [tid => weight]].
   */
  public function getAlbumLevels(NodeInterface $album): array {
    return $this->provider()->getAlbumLevels($album);
  }

  /**
   * Build the hierarchy structure expected by the modal template.
   *
   * Levels come from the album (fallback: global config mapping). Terms of
   * each level are ordered by the album weights (fallback: global order,
   * then alphabetical).
   *
   * @return array
   *   ['max_levels' => int, 'levels' => [...], 'album_id' => int]
   */
  public function buildAlbumHierarchy(NodeInterface $album): array {
    // Source unique : le provider canonique (common) transmet TOUT
    // (taxos + termes utilisés + ordre). Le JS décide de l'affichage
    // (réservoir = nom seul, tri = taxo+termes).
    $global_levels = $this->hierarchyManager->getOrderedLevels();
    $global_orders = [];
    foreach ($this->commonProvider()->getAllTaxonomies() as $taxo) {
      $global_orders[$taxo['field_id']] = $this->hierarchyManager->getTermOrder($taxo['field_id']);
    }
    return $this->commonProvider()->buildAlbumPayload(
      $album,
      $global_levels,
      $this->hierarchyManager->getMaxLevels(),
      $global_orders
    );
  }

  /**
   * All taxonomy fields usable as grouping levels, minus those in use.
   *
   * Same source as the former content/edit widget (AlbumGroupingFieldsService:
   * node fields of the album + media fields of the accepted media bundles),
   * restricted to taxonomy reference fields. The pool only carries field
   * metadata (no terms): terms are loaded once the taxonomy is positioned
   * as a level.
   *
   * @param array $used_fields
   *   Champs préfixés (node:xxx, media:yyy) déjà utilisés.
   *
   * @return array
   *   List of ['field_id', 'prefixed_field', 'label', 'source',
   *   'vocabularies'].
   */
  public function buildTaxonomyPool(array $used_fields = []): array {
    // Délègue au provider (source unique), filtre les champs déjà utilisés
    // par champ préfixé (évite la collision node/media homonymes).
    $pool = [];
    foreach ($this->provider()->getAllTaxonomies() as $taxo) {
      if (isset($used_fields[$taxo['prefixed_field']])) {
        continue;
      }
      // Compat historique : pas de termes dans le pool "léger".
      // Le payload complet (buildAlbumPayload) inclut les termes.
      unset($taxo['terms']);
      $pool[] = $taxo;
    }
    return $pool;
  }

  /**
   * Load the field definition for a node/media grouping field.
   */
  protected function loadFieldDefinition(string $source, string $field_name): ?\Drupal\Core\Field\FieldDefinitionInterface {
    $bundles = $source === 'media'
      ? $this->getAcceptedMediaBundles()
      : ['media_album_av'];
    foreach ($bundles as $bundle) {
      try {
        $defs = $this->entityFieldManager->getFieldDefinitions($source, $bundle);
      }
      catch (\Throwable) {
        continue;
      }
      if (isset($defs[$field_name])) {
        return $defs[$field_name];
      }
    }
    return NULL;
  }

  /**
   * Media bundles accepted by the album media reference field.
   *
   * Mirrors AlbumGroupingFieldsService::getAcceptedMediaBundles().
   *
   * @return string[]
   */
  protected function getAcceptedMediaBundles(): array {
    try {
      $def = $this->entityFieldManager->getFieldDefinitions('node', 'media_album_av')['field_media_album_av_media'] ?? NULL;
      $bundles = $def ? array_keys($def->getSetting('handler_settings')['target_bundles'] ?? []) : [];
      if (!empty($bundles)) {
        return $bundles;
      }
    }
    catch (\Throwable) {
    }
    return ['media_album_av_photo', 'media_album_av_video'];
  }

  /**
   * Save the modal payload to the album node.
   *
   * @param \Drupal\node\NodeInterface $album
   *   The album node.
   * @param array $payload
   *   ['levels' => ['node:xxx'|'media:yyy', ...] (ordered prefixed fields),
   *   'terms' => [field_id => [tid, ...]]].
   *   Levels absent from the payload are removed; new prefixed fields are
   *   added with empty weights (terms filled from the payload when present).
   *
   * @return array
   *   ['status' => 'ok', 'levels' => int, 'terms' => int]
   */
  public function saveAlbumHierarchy(NodeInterface $album, array $payload): array {
    // Écriture centralisée dans le saver (source unique d'écriture).
    return $this->saver()->saveAlbumHierarchy($album, $payload);
  }

  /**
   * Ordered terms for one album level.
   *
   * @deprecated Utiliser TaxonomyHierarchyProvider::getTerms().
   *   Conservé pour compatibilité (délègue au provider).
   */
  protected function getOrderedTermsForAlbum(string $source, string $field_id, array $vids, array $album_weights, NodeInterface $album): array {
    return $this->provider()->getTerms($field_id, $vids, $album_weights);
  }

  /**
   * Load all term labels of the given vocabularies.
   *
   * @deprecated Utiliser TaxonomyHierarchyProvider::getTerms().
   */
  protected function loadTerms(array $vids): array {
    $out = [];
    foreach ($this->provider()->getTerms('', $vids) as $t) {
      if ($t['id'] !== 0) {
        $out[$t['id']] = $t['label'];
      }
    }
    return $out;
  }

  /**
   * Vocabulary of a term (for the badge in the modal).
   *
   * @deprecated Logique internalisée dans le provider.
   */
  protected function vidOf(int $tid, array $vids): string {
    return (string) reset($vids);
  }

  /**
   * Guess vocabularies from the field definition (fallback when the global
   * mapping does not cover this field).
   *
   * @deprecated Utiliser TaxonomyHierarchyProvider::guessVocabularies().
   */
  protected function guessVocabularies(string $source, string $field_id): array {
    return $this->provider()->guessVocabularies($source, $field_id);
  }

  /**
   * Human-readable level label.
   *
   * @deprecated Logique internalisée dans le provider.
   */
  protected function buildLevelLabel(string $source, string $field_id, array $vids): string {
    return $field_id . ($source === 'media' ? ' (Media)' : ' (Album)');
  }

  /**
   * Convert a bare field_id to the prefixed format used in album JSON.
   *
   * @deprecated Logique internalisée dans le provider.
   */
  protected function toPrefixedField(string $field_id): string {
    return 'node:' . $field_id;
  }

}
