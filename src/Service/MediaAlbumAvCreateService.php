<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Service that encapsulates album creation settings: storage policies
 * (source + derivative), field options and node data application.
 *
 * It takes over the logic of CreateAlbumForm (route /admin/content/media-album/create)
 * so that manual creation and import share one homogeneous code path.
 */
class MediaAlbumAvCreateService {

  /**
   * The config factory used to read module settings.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected ConfigFactoryInterface $config_factory;

  /**
   * The entity field manager (to check that node fields exist).
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected EntityFieldManagerInterface $entity_field_manager;

  public function __construct(ConfigFactoryInterface $config_factory, EntityFieldManagerInterface $entity_field_manager) {
    $this->config_factory = $config_factory;
    $this->entity_field_manager = $entity_field_manager;
  }

  /**
   * Get the configured per-album content type.
   *
   * @return string
   */
  public function getAlbumContentType(): string {
    return $this->config_factory->get('media_album_av.settings')->get('album_content_type') ?? 'media_album_av';
  }

  /**
   * Get the configured event vocabulary.
   *
   * @return string|null
   */
  public function getEventVocabulary(): ?string {
    $vocab = $this->config_factory->get('media_album_av.settings')->get('event_vocabulary');
    return !empty($vocab) ? $vocab : NULL;
  }

  /**
   * Get the configured preferred media directory vocabulary.
   *
   * @return string|null
   */
  public function getPreferredMediaDirectoryVocabulary(): ?string {
    $vocab = $this->config_factory->get('media_album_av.settings')->get('prefered_media_directory');
    return !empty($vocab) ? $vocab : NULL;
  }

  /**
   * Get the configured date field name.
   *
   * @return string
   */
  public function getDateField(): string {
    $config = $this->config_factory->get('media_album_av.settings');
    return $config->get('date_field') ?? 'field_media_album_av_date';
  }

  /**
   * Get the configured event field name.
   *
   * @return string
   */
  public function getEventField(): string {
    $config = $this->config_factory->get('media_album_av.settings');
    return $config->get('event_field') ?? 'field_media_album_av_event';
  }

  /**
   * Get the configured caption field name.
   *
   * @return string
   */
  public function getCaptionField(): string {
    $config = $this->config_factory->get('media_album_av.settings');
    return $config->get('caption_field') ?? 'field_media_album_av_description';
  }

  /**
   * Get the directory field name.
   *
   * @return string
   */
  public function getDirectoryField(): string {
    $config = $this->config_factory->get('media_album_av.settings');
    return $config->get('prefered_media_directory_field') ?? 'field_media_album_av_directory';
  }

  /**
   * Get the per-album storage field name.
   *
   * @return string
   */
  public function getStorageField(): string {
    $config = $this->config_factory->get('media_album_av.settings');
    return $config->get('storage_field') ?? 'field_media_album_av_storage';
  }

  /**
   * Get the per-album thumbnail/derivative storage field name.
   *
   * @return string
   */
  public function getThumbnailStorageField(): string {
    $config = $this->config_factory->get('media_album_av.settings');
    return $config->get('thumbnail_storage_field') ?? 'field_mav_thumbnail_storage';
  }

  /**
   * Get the global default storage location.
   *
   * Used as a fallback when an album does not define its own storage.
   *
   * @return string
   */
  public function getPreferredStorageLocation(): string {
    $scheme = $this->config_factory->get('media_album_av.settings')->get('prefered_storage_location');
    return in_array($scheme, ['public', 'private', 'albumav'], TRUE) ? $scheme : 'private';
  }

  /**
   * Get the global default thumbnail/derivative storage mode.
   *
   * @return string
   */
  public function getPreferredThumbnailStorage(): string {
    $mode = $this->config_factory->get('media_album_av.settings')->get('prefered_thumbnail_storage');
    return in_array($mode, ['local', 's3'], TRUE) ? $mode : 'local';
  }

  /**
   * Get available storage location options.
   *
   * "Album S3" (albumav://) is only offered when the Media Album S3 module is
   * enabled, because the stream wrapper is provided by that module.
   *
   * @return array
   */
  public function getStorageLocationOptions(): array {
    $options = [
      'public' => t('Public files (public://)'),
      'private' => t('Private files (private://)'),
    ];

    if (\Drupal::moduleHandler()->moduleExists('media_album_s3')) {
      $options['albumav'] = t('Album S3 (albumav://) - private S3 via Drupal');
    }

    return $options;
  }

  /**
   * Get available derivative (thumbnail) storage options.
   *
   * "S3 albumav" is only offered when the Media Album S3 module is enabled.
   *
   * @return array
   */
  public function getThumbnailStorageOptions(): array {
    $options = [
      'local' => t('Local private files (private://albumav_thumbnails)'),
    ];

    if (\Drupal::moduleHandler()->moduleExists('media_album_s3')) {
      $options['s3'] = t('S3 albumav (albumav://thumbnails)');
    }

    return $options;
  }

  /**
   * Apply the storage policy to a node data array (by reference), exactly as
   * done in CreateAlbumForm::submitForm().
   *
   * Source storage location: $values['storage_location'] if it is one of the
   * known options; the field is set only if the node has that field.
   *
   * Derivative (thumbnail) storage: $values['thumbnail_storage'] if it is
   * one of the known options; the field is set only if the node has that field.
   *
   * @param array $node_data
   *   Node data (e.g. from node storage create()).
   * @param array $values
   *   Values with keys 'storage_location' and/or 'thumbnail_storage'.
   * @param string $content_type
   *   Node bundle machine name.
   *
   * @return void
   */
  public function applyStoragePolicy(array &$node_data, array $values, string $content_type): void {
    // If the chosen storage location is not available (e.g. "albumav"
    // without the Media Album S3 module), fall back to the configured
    // default from the settings.
    $available_locations = array_keys($this->getStorageLocationOptions());
    $storage_location = !empty($values['storage_location']) ? (string) $values['storage_location'] : '';
    if (!in_array($storage_location, $available_locations, TRUE)) {
      $storage_location = $this->getPreferredStorageLocation();
    }
    $storage_field = $this->getStorageField();
    if ($storage_location !== ''
      && $this->nodeHasField($content_type, $storage_field)) {
      $node_data[$storage_field] = [
        'value' => $storage_location,
      ];
    }

    // Same fallback for the derivative (thumbnail) storage mode.
    $available_thumbnail = array_keys($this->getThumbnailStorageOptions());
    $thumbnail_storage = !empty($values['thumbnail_storage']) ? (string) $values['thumbnail_storage'] : '';
    if (!in_array($thumbnail_storage, $available_thumbnail, TRUE)) {
      $thumbnail_storage = $this->getPreferredThumbnailStorage();
    }
    $thumbnail_storage_field = $this->getThumbnailStorageField();
    if ($thumbnail_storage !== ''
      && $this->nodeHasField($content_type, $thumbnail_storage_field)) {
      $node_data[$thumbnail_storage_field] = [
        'value' => $thumbnail_storage,
      ];
    }
  }

  /**
   * Checks whether a node bundle has a given field.
   */
  protected function nodeHasField(string $content_type, string $field_name): bool {
    if ($field_name === '') {
      return FALSE;
    }

    $field_definitions = $this->entity_field_manager->getFieldDefinitions('node', $content_type);
    return isset($field_definitions[$field_name]);
  }

  /**
   * Apply storage policy to an existing album node object.
   *
   * Sets storage_location and thumbnail_storage fields on the node if the
   * values are valid options and the node has those fields.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The album node to update.
   * @param array $storage_values
   *   Array with keys 'storage_location' and/or 'thumbnail_storage'.
   * @param bool $save
   *   Whether to save the node immediately. Pass FALSE when the caller wraps
   *   several field updates in its own save/transaction (BUG-8).
   *
   * @return void
   */
  public function applyStorageToNode(NodeInterface $node, array $storage_values, bool $save = TRUE): void {
    $content_type = $node->bundle();
    $available_locations = array_keys($this->getStorageLocationOptions());
    $storage_location = !empty($storage_values['storage_location']) ? (string) $storage_values['storage_location'] : '';
    if (!in_array($storage_location, $available_locations, TRUE)) {
      $storage_location = $this->getPreferredStorageLocation();
    }
    $storage_field = $this->getStorageField();
    if ($storage_location !== ''
      && $node->hasField($storage_field)) {
      $node->set($storage_field, [
        'value' => $storage_location,
      ]);
    }

    // Same fallback for the derivative (thumbnail) storage mode.
    $available_thumbnail = array_keys($this->getThumbnailStorageOptions());
    $thumbnail_storage = !empty($storage_values['thumbnail_storage']) ? (string) $storage_values['thumbnail_storage'] : '';
    if (!in_array($thumbnail_storage, $available_thumbnail, TRUE)) {
      $thumbnail_storage = $this->getPreferredThumbnailStorage();
    }
    $thumbnail_storage_field = $this->getThumbnailStorageField();
    if ($thumbnail_storage !== ''
      && $node->hasField($thumbnail_storage_field)) {
      $node->set($thumbnail_storage_field, [
        'value' => $thumbnail_storage,
      ]);
    }

    if ($save) {
      $node->save();
    }
  }

}
