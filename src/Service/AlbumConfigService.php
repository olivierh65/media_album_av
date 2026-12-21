<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Service to get album configuration settings.
 */
class AlbumConfigService {

  /**
   * Storage schemes allowed for album files.
   */
  const ALLOWED_STORAGE_SCHEMES = ['public', 'private', 'albumav'];

  /**
   * Checks whether a storage scheme is allowed for album files.
   *
   * @param string|null $scheme
   *   Scheme to check.
   *
   * @return bool
   *   TRUE if the scheme is one of 'public', 'private' or 'albumav'.
   */
  public static function isAllowedStorageScheme(?string $scheme): bool {
    return in_array($scheme, self::ALLOWED_STORAGE_SCHEMES, TRUE);
  }

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * Constructs an AlbumConfigService object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   */
  public function __construct(ConfigFactoryInterface $config_factory) {
    $this->configFactory = $config_factory;
  }

  /**
   * Get the configured album content type.
   *
   * @return string
   *   The content type ID (defaults to 'media_album_av').
   */
  public function getAlbumContentType(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    return $config->get('album_content_type') ?? 'media_album_av';
  }

  /**
   * Get the configured event vocabulary.
   *
   * @return string|null
   *   The vocabulary ID or NULL if not configured.
   */
  public function getEventVocabulary(): ?string {
    $config = $this->configFactory->get('media_album_av.settings');
    $vocab = $config->get('event_vocabulary');
    return !empty($vocab) ? $vocab : NULL;
  }

  /**
   * Get the configured event group vocabulary.
   *
   * Event groups are the parent terms of the event vocabulary by default,
   * but a dedicated vocabulary can be selected in the album settings.
   *
   * @return string|null
   *   The vocabulary ID or NULL if not configured.
   */
  public function getEventGroupVocabulary(): ?string {
    $config = $this->configFactory->get('media_album_av.settings');
    $vocab = $config->get('event_group_vocabulary');
    // Missing key: legacy sites fall back to the Event vocabulary. An
    // explicit empty string means "None" and disables the Event Group tree.
    if ($vocab === NULL) {
      $vocab = $config->get('event_vocabulary');
    }
    return ($vocab !== NULL && $vocab !== '') ? $vocab : NULL;
  }

  /**
   * Get the configured event group field name.
   *
   * @return string
   *   The field name (defaults to 'field_media_album_av_event_group').
   */
  public function getEventGroupField(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    return $config->get('event_group_field') ?? 'field_media_album_av_event_group';
  }

  /**
   * Get the default grouping hierarchy applied to new albums.
   *
   * @return string[]
   *   Ordered prefixed field names (e.g. "node:field_name" or
   *   "media:field_name").
   */
  public function getDefaultGroupingHierarchy(): array {
    $config = $this->configFactory->get('media_album_av.settings');
    $hierarchy = $config->get('default_grouping_hierarchy') ?? [];
    if (!is_array($hierarchy)) {
      return [];
    }
    return array_values(array_filter($hierarchy, static fn ($field) => is_string($field) && $field !== ''));
  }

  /**
   * Get the configured preferred media directory vocabulary.
   *
   * @return string|null
   *   The vocabulary ID or NULL if not configured.
   */
  public function getPreferredMediaDirectoryVocabulary(): ?string {
    $config = $this->configFactory->get('media_album_av.settings');
    $vocab = $config->get('prefered_media_directory');
    return !empty($vocab) ? $vocab : NULL;
  }

  /**
   * Get the configured date field name.
   *
   * @return string
   *   The field name (defaults to 'field_media_album_av_date').
   */
  public function getDateField(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    return $config->get('date_field') ?? 'field_media_album_av_date';
  }

  /**
   * Get the configured event field name.
   *
   * @return string
   *   The field name (defaults to 'field_media_album_av_event').
   */
  public function getEventField(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    return $config->get('event_field') ?? 'field_media_album_av_event';
  }

  /**
   * Get the configured caption field name.
   *
   * @return string
   *   The field name (defaults to 'field_media_album_av_description').
   */
  public function getCaptionField(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    return $config->get('caption_field') ?? 'field_media_album_av_description';
  }

  /**
   * Get the configured media caption field name.
   *
   * @return string
   *   The field key or field name, or an empty string when not configured.
   */
  public function getMediaCaptionField(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    return (string) ($config->get('media_caption_field') ?? '');
  }

  /**
   * Get the directory field name.
   *
   * @return string
   *   The field name (defaults to 'field_media_album_av_directory').
   */
  public function getDirectoryField(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    return $config->get('prefered_media_directory_field') ?? 'field_media_album_av_directory';
  }

  /**
   * Get the per-album storage field name.
   *
   * @return string
   *   The field name (defaults to 'field_media_album_av_storage').
   */
  public function getStorageField(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    return $config->get('storage_field') ?? 'field_media_album_av_storage';
  }

  /**
   * Get the per-album thumbnail storage field name.
   *
   * @return string
   * The field name (defaults to 'field_mav_thumbnail_storage').
   */
  public function getThumbnailStorageField(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    return $config->get('thumbnail_storage_field') ?? 'field_mav_thumbnail_storage';
  }

  /**
   * Get the global default storage location.
   *
   * Used as a fallback when an album does not define its own storage.
   *
   * @return string
   *   One of 'public', 'private' or 'albumav'.
   */
  public function getPreferredStorageLocation(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    $scheme = $config->get('prefered_storage_location');
    return self::isAllowedStorageScheme($scheme) ? $scheme : 'private';
  }

  /**
   * Get the global default thumbnail storage.
   *
   * @return string
   *   Either 'local' or 's3'.
   */
  public function getPreferredThumbnailStorage(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    $mode = $config->get('prefered_thumbnail_storage');
    return in_array($mode, ['local', 's3'], TRUE) ? $mode : 'local';
  }

  /**
   * Get the global default image style ID (lightbox display).
   *
   * Used as fallback default when an album does not define its own.
   *
   * @return string
   *   An image style ID or empty string.
   */
  public function getPreferredImageStyle(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    $style = $config->get('prefered_image_style');
    return is_string($style) ? $style : '';
  }

  /**
   * Get the global default thumbnail style ID (carousel).
   *
   * Used as fallback default when an album does not define its own.
   *
   * @return string
   *   An image style ID or empty string.
   */
  public function getPreferredThumbnailStyle(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    $style = $config->get('prefered_thumbnail_style');
    return is_string($style) ? $style : '';
  }

  /**
   * Get the global default image style ID for the media light table.
   *
   * Used as fallback default when an album does not define its own.
   *
   * @return string
   *   An image style ID or empty string.
   */
  public function getPreferredLightTableStyle(): string {
    $config = $this->configFactory->get('media_album_av.settings');
    $style = $config->get('prefered_light_table_style');
    return is_string($style) ? $style : '';
  }

}
