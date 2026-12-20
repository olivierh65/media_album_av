<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Service to retrieve configured media field names with fallback to defaults.
 */
class ConfiguredFieldsService {

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * Constructs the ConfiguredFieldsService.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory service.
   */
  public function __construct(ConfigFactoryInterface $config_factory) {
    $this->configFactory = $config_factory;
  }

  /**
   * Get the configured moment field for a media type.
   *
   * @param string $media_type_id
   *   The media type ID (e.g., 'media_album_av_photo').
   *
   * @return string|null
   *   The moment field name, or NULL if not configured.
   */
  public function getMomentField(string $media_type_id): ?string {
    $config = $this->configFactory->get('media_album_av.settings');
    $moment_fields = $config->get('moment_fields') ?? [];

    if (isset($moment_fields[$media_type_id])) {
      if (is_array($moment_fields[$media_type_id])) {
        return $moment_fields[$media_type_id]['field_name'] ?? NULL;
      }
      // Handle case where it might be stored as string (legacy).
      return $moment_fields[$media_type_id];
    }

    // Return default value for known media types.
    $defaults = [
      'media_album_av_photo' => 'field_media_album_av_moment',
      'media_album_av_video' => 'field_media_album_av_moment',
    ];

    return $defaults[$media_type_id] ?? NULL;
  }

  /**
   * Get the moment field configuration for a media type.
   *
   * @param string $media_type_id
   *   The media type ID (e.g., 'media_album_av_photo').
   *
   * @return array{field_name: string, autocreate: bool}|null
   *   Moment field configuration array with 'field_name' and 'autocreate' keys.
   */
  public function getMomentFieldConfig(string $media_type_id): ?array {
    $config = $this->configFactory->get('media_album_av.settings');
    $moment_fields = $config->get('moment_fields') ?? [];

    if (isset($moment_fields[$media_type_id])) {
      if (is_array($moment_fields[$media_type_id])) {
        return $moment_fields[$media_type_id];
      }
      // Handle legacy string format.
      return [
        'field_name' => $moment_fields[$media_type_id],
        'autocreate' => FALSE,
      ];
    }

    // Return defaults.
    $defaults = [
      'media_album_av_photo' => [
        'field_name' => 'field_media_album_av_moment',
        'autocreate' => FALSE,
      ],
      'media_album_av_video' => [
        'field_name' => 'field_media_album_av_moment',
        'autocreate' => FALSE,
      ],
    ];

    return $defaults[$media_type_id] ?? NULL;
  }

  /**
   * Get the configured author field for a media type.
   *
   * @param string $media_type_id
   *   The media type ID (e.g., 'media_album_av_photo').
   *
   * @return string|null
   *   The author field name, or NULL if not configured.
   */
  public function getAuthorField(string $media_type_id): ?string {
    $config = $this->configFactory->get('media_album_av.settings');
    $author_fields = $config->get('author_fields') ?? [];

    if (isset($author_fields[$media_type_id])) {
      if (is_array($author_fields[$media_type_id])) {
        return $author_fields[$media_type_id]['field_name'] ?? NULL;
      }
      // Handle legacy string format.
      return $author_fields[$media_type_id];
    }

    // Return default value for known media types.
    $defaults = [
      'media_album_av_photo' => 'field_media_album_av_author',
      'media_album_av_video' => 'field_media_album_av_author',
    ];

    return $defaults[$media_type_id] ?? NULL;
  }

  /**
   * Check if autocreate is enabled for moment field of a media type.
   *
   * @param string $media_type_id
   *   The media type ID.
   *
   * @return bool
   *   TRUE if autocreate is enabled, FALSE otherwise.
   */
  public function isMomentAutocreateEnabled(string $media_type_id): bool {
    $config = $this->configFactory->get('media_album_av.settings');
    $moment_fields = $config->get('moment_fields') ?? [];

    if (isset($moment_fields[$media_type_id])) {
      if (is_array($moment_fields[$media_type_id])) {
        return (bool) ($moment_fields[$media_type_id]['autocreate'] ?? FALSE);
      }
    }

    return FALSE;
  }

}
