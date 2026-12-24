<?php

namespace Drupal\media_album_av\Form;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Component\Utility\Bytes;
use Drupal\Component\Utility\Html;
use Drupal\media_album_av\Service\AlbumConfigService;
use Drupal\media_album_av_common\Service\CaptionFieldsProvider;

/**
 * Configuration form for Media Album AV settings.
 */
class MediaAlbumAvSettingsForm extends ConfigFormBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The entity field manager.
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected EntityFieldManagerInterface $entityFieldManager;

  /**
   * Constructs a MediaAlbumAvSettingsForm object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entity_field_manager
   *   The entity field manager.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, EntityFieldManagerInterface $entity_field_manager) {
    $this->entityTypeManager = $entity_type_manager;
    $this->entityFieldManager = $entity_field_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('entity_field.manager')
    );
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string>
   */
  protected function getEditableConfigNames(): array {
    return ['media_album_av.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'media_album_av_settings_form';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *
   * @return array<string, mixed>
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('media_album_av.settings');
    $field_manager = $this->entityFieldManager;

    $form['#tree'] = TRUE;

    // Create vertical tabs container.
    $form['tabs'] = [
      '#type' => 'vertical_tabs',
      '#default_tab' => 'edit-global',
    ];

    // ==========================================
    // 1. CONFIGURATION GLOBALE
    // ==========================================
    $form['global'] = [
      '#type' => 'details',
      '#title' => $this->t('Global Settings'),
      '#group' => 'tabs',
      '#open' => TRUE,
    ];

    $form['global']['description'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Configure author field mapping for media types.') . '</p>',
    ];

    $album_content_type = $config->get('album_content_type') ?? 'media_album_av';

    // Get available fields for the configured album content type.
    $node_author_field = $this->getNodeAuthorFields($album_content_type);

    $form['global']['node_authors_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Node Authors Field'),
      '#description' => $this->t('Select which field in the node will be populated with the authors from media.'),
      '#options' => $node_author_field,
      '#default_value' => $config->get('node_authors_field') ?? 'field_media_album_av_authors',
      '#required' => TRUE,
    ];

    // ==========================================
    // 1a. ALBUM GROUPING SETTINGS
    // ==========================================
    $form['grouping'] = [
      '#type' => 'details',
      '#title' => $this->t('Album Grouping Settings'),
      '#group' => 'tabs',
      '#open' => FALSE,
    ];

    $form['grouping']['description'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Configure the field that stores grouping and term ordering configuration for albums.') . '</p>',
    ];

    // Get available fields for the node that can store grouping configuration.
    $node_grouping_config_field = $this->getNodeStringLongFields($album_content_type);

    $form['grouping']['grouping_config_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Grouping Configuration Field'),
      '#description' => $this->t('Select which field in the node stores the grouping hierarchy and term weights. Should be a "Long text" field.'),
      '#options' => $node_grouping_config_field,
      '#default_value' => $config->get('grouping_config_field') ?? 'field_media_album_av_grouping',
      '#required' => TRUE,
    ];

    // Default hierarchy applied when a new album is created. The order of
    // the rows is the grouping order (level 1 first).
    $grouping_field_options = ['' => '- ' . $this->t('None') . ' -'];
    try {
      $grouping_field_options += \Drupal::service('media_album_av_common.taxonomy_hierarchy_provider')
        ->getGroupingFieldOptions(FALSE);
    }
    catch (\Throwable $e) {
      \Drupal::logger('media_album_av')->warning('Unable to load grouping field options: @message', ['@message' => $e->getMessage()]);
    }

    $default_hierarchy = $config->get('default_grouping_hierarchy') ?? [];
    $max_levels = 5;
    try {
      $max_levels = (int) \Drupal::service('media_album_av_common.grouping_fields')->getMaxGroupingLevels();
    }
    catch (\Throwable) {
      // Keep the 5-level fallback when the common service is unavailable.
    }

    $form['grouping']['default_grouping_hierarchy_help'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Default hierarchy applied to new albums. Leave a level empty to stop at that level.') . '</p>',
    ];
    $form['grouping']['default_grouping_hierarchy'] = [
      '#type' => 'table',
      '#header' => [$this->t('Level'), $this->t('Grouping field')],
    ];
    for ($delta = 0; $delta < $max_levels; $delta++) {
      $form['grouping']['default_grouping_hierarchy'][$delta]['level'] = [
        '#markup' => '<strong>' . $this->t('Level @level', ['@level' => $delta + 1]) . '</strong>',
      ];
      $form['grouping']['default_grouping_hierarchy'][$delta]['field'] = [
        '#type' => 'select',
        '#title' => $this->t('Field for level @level', ['@level' => $delta + 1]),
        '#title_display' => 'invisible',
        '#options' => $grouping_field_options,
        '#default_value' => $default_hierarchy[$delta] ?? '',
      ];
    }

    // Multi-album grouping: used when more than one album is displayed.
    // Only taxonomies (album/media fields + [G] global entries) are listed;
    // the term order of each level is stored with the hierarchy.
    $multi_album_options = ['' => '- ' . $this->t('None') . ' -'];
    try {
      $multi_album_options += \Drupal::service('media_album_av_common.taxonomy_hierarchy_provider')
        ->getGroupingFieldOptions(TRUE, FALSE);
    }
    catch (\Throwable $e) {
      \Drupal::logger('media_album_av')->warning('Unable to load multi-album taxonomy options: @message', ['@message' => $e->getMessage()]);
    }

    $multi_album_hierarchy = $config->get('multi_album_grouping_hierarchy') ?? [];
    $form['grouping']['multi_album'] = [
      '#type' => 'details',
      '#title' => $this->t('Multi-album grouping'),
      '#open' => FALSE,
    ];
    $form['grouping']['multi_album']['help'] = [
      '#markup' => '<p>' . $this->t('Hierarchy used when several albums are displayed. Drag the terms to set their display order. Global taxonomies [G] contain all terms of their vocabulary.') . '</p>',
    ];
    $form['grouping']['multi_album']['levels'] = [
      '#tree' => TRUE,
    ];
    for ($delta = 0; $delta < $max_levels; $delta++) {
      $stored_row = is_array($multi_album_hierarchy[$delta] ?? NULL) ? $multi_album_hierarchy[$delta] : [];
      $stored_field = (string) ($stored_row['field'] ?? '');
      $current_field = (string) $form_state->getValue(
        ['grouping', 'multi_album', 'levels', $delta, 'field'],
        $stored_field
      );
      $submitted_order = $form_state->getValue(
        ['grouping', 'multi_album', 'levels', $delta, 'terms', 'order']
      );
      if ($current_field === $stored_field) {
        $stored_terms = $submitted_order !== NULL
          ? $this->parseTermOrder((string) $submitted_order)
          : (array) ($stored_row['terms'] ?? []);
      }
      else {
        // Champ changé : l'ancien ordre ne s'applique plus.
        $stored_terms = [];
      }

      $form['grouping']['multi_album']['levels'][$delta]['field'] = [
        '#type' => 'select',
        '#title' => $this->t('Level @level', ['@level' => $delta + 1]),
        '#options' => $multi_album_options,
        '#default_value' => $current_field,
        '#ajax' => [
          'callback' => [static::class, 'updateMultiAlbumTermsAjax'],
          'wrapper' => 'mav-multi-album-terms-' . $delta,
          'event' => 'change',
        ],
      ];
      $form['grouping']['multi_album']['levels'][$delta]['terms'] = $this->buildMultiAlbumTermOrderElement($delta, $current_field, $stored_terms);
    }
    $form['#attached']['library'][] = 'media_album_av/multi-album-hierarchy';

    // ==========================================
    // 1b. ALBUM CREATION SETTINGS
    // ==========================================
    $form['album'] = [
      '#type' => 'details',
      '#title' => $this->t('Album Creation Settings'),
      '#group' => 'tabs',
      '#open' => FALSE,
    ];

    $form['album']['description'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Configure the content type and taxonomies to use for album creation.') . '</p>',
    ];

    // Get available content types.
    $content_types = $this->getContentTypes();

    $form['album']['album_content_type'] = [
      '#type' => 'select',
      '#title' => $this->t('Album Content Type'),
      '#description' => $this->t('Select the content type to use for creating new albums.'),
      '#options' => $content_types,
      '#default_value' => $config->get('album_content_type') ??
      (array_key_exists('media_album_av', $content_types) ? 'media_album_av' : NULL) ?? '',
      '#required' => TRUE,
    ];

    // Get available vocabularies.
    $vocabularies = $this->getVocabularies();

    $form['album']['event_vocabulary'] = [
      '#type' => 'select',
      '#title' => $this->t('Event Vocabulary'),
      '#description' => $this->t('Select the taxonomy vocabulary to use for Event (optional).'),
      '#options' => ['' => '- ' . $this->t('None') . ' -'] + $vocabularies,
      '#default_value' => $config->get('event_vocabulary') ??
      (array_key_exists('media_album_av_event', $vocabularies) ? 'media_album_av_event' : NULL) ?? '',
      '#required' => FALSE,
    ];

    $form['album']['event_group_vocabulary'] = [
      '#type' => 'select',
      '#title' => $this->t('Event Group Vocabulary'),
      '#description' => $this->t('Select the taxonomy vocabulary that stores Event Group terms. Defaults to the Event vocabulary (event groups are its parent terms).'),
      '#options' => ['' => '- ' . $this->t('None') . ' -'] + $vocabularies,
      '#default_value' => $config->get('event_group_vocabulary') ??
      $config->get('event_vocabulary') ??
      (array_key_exists('media_album_av_event', $vocabularies) ? 'media_album_av_event' : NULL) ?? '',
      '#required' => FALSE,
    ];

    $caption_fields_provider = \Drupal::service('media_album_av_common.caption_fields');
    $cover_caption_options = $caption_fields_provider->getCoverCaptionFieldOptions($album_content_type);
    $media_caption_options = $caption_fields_provider->getMediaCaptionFieldOptions($album_content_type);

    $form['album']['caption_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Cover caption field'),
      '#description' => $this->t('Default field used as caption for the cover image: an album field ([A]) or a field of the cover media ([M]).'),
      '#options' => ['' => '- ' . $this->t('None') . ' -'] + $cover_caption_options,
      '#default_value' => $caption_fields_provider->resolveCaptionFieldKey(
        $cover_caption_options,
        $config->get('caption_field'),
        CaptionFieldsProvider::SOURCE_ALBUM
      ),
      '#required' => FALSE,
    ];

    $form['album']['media_caption_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Media caption field'),
      '#description' => $this->t('Default field used as caption for album medias: a media field ([M]) or an album field ([A]).'),
      '#options' => ['' => '- ' . $this->t('None') . ' -'] + $media_caption_options,
      '#default_value' => $caption_fields_provider->resolveCaptionFieldKey(
        $media_caption_options,
        $config->get('media_caption_field'),
        CaptionFieldsProvider::SOURCE_MEDIA
      ),
      '#required' => FALSE,
    ];

    // Get available media types by category.
    $photo_media_types = $this->getMediaTypesByCategory('image');
    $video_media_types = $this->getMediaTypesByCategory('video');

    $form['album']['prefered_media_type_photo'] = [
      '#type' => 'select',
      '#title' => $this->t('Preferred Media Type for Photos'),
      '#description' => $this->t('Select the default media type to use for uploaded photos/images.'),
      '#options' => ['' => '- ' . $this->t('None') . ' -'] + $photo_media_types,
      '#default_value' => $config->get('prefered_media_type_photo') ??
      (array_key_exists('media_album_av_photo', $photo_media_types) ? 'media_album_av_photo' : NULL) ?? '',
      '#required' => FALSE,
    ];

    $form['album']['prefered_media_type_video'] = [
      '#type' => 'select',
      '#title' => $this->t('Preferred Media Type for Videos'),
      '#description' => $this->t('Select the default media type to use for uploaded videos.'),
      '#options' => ['' => '- ' . $this->t('None') . ' -'] + $video_media_types,
      '#default_value' => $config->get('prefered_media_type_video') ??
      (array_key_exists('media_album_av_video', $video_media_types) ? 'media_album_av_video' : NULL) ?? '',
      '#required' => FALSE,
    ];

    // Get available stream wrappers.
    $stream_wrappers = $this->getStreamWrappers();
    $storage_options = [
      'public' => $this->t('Public files (public://)'),
      'private' => $this->t('Private files (private://)'),
    ];
    if (isset($stream_wrappers['albumav'])) {
      $storage_options['albumav'] = $stream_wrappers['albumav'];
    }

    $form['album']['prefered_storage_location'] = [
      '#type' => 'select',
      '#title' => $this->t('Preferred Storage Location'),
      '#description' => $this->t('Default storage location for media files. Each album can override this in its creation/edit form. Albumav requires the Media Album S3 module and serves files through Drupal, never through a direct S3 URL.'),
      '#options' => $storage_options,
      '#default_value' => $config->get('prefered_storage_location') ?? 'private',
      '#required' => FALSE,
    ];

    $thumbnail_storage_options = [
      'local' => $this->t('Local private files (private://albumav_thumbnails)'),
      's3' => $this->t('S3 albumav (albumav://thumbnails)'),
    ];
    $form['album']['thumbnail_storage'] = [
      '#type' => 'select',
      '#title' => $this->t('Preferred Derivatives storage location'),
      '#description' => $this->t('Default location for generated thumbnails and image style derivatives. Each album can override this in its creation/edit form. This setting is used when the Media Album S3 module is enabled.'),
      '#options' => $thumbnail_storage_options,
      '#default_value' => $config->get('prefered_thumbnail_storage') ?? 'local',
      '#required' => FALSE,
    ];

    $image_style_options = [];
    $styles = $this->entityTypeManager->getStorage('image_style')->loadMultiple();
    foreach ($styles as $style) {
      $image_style_options[$style->id()] = $style->label();
    }

    $form['album']['prefered_image_style'] = [
      '#type' => 'select',
      '#title' => $this->t('Image style (lightbox display)'),
      '#description' => $this->t('Default image style used for lightbox display when creating an album. The album form can override this.'),
      '#options' => ['' => '- ' . $this->t('None') . ' -'] + $image_style_options,
      '#default_value' => $config->get('prefered_image_style') ?? '',
      '#required' => FALSE,
    ];

    $form['album']['prefered_thumbnail_style'] = [
      '#type' => 'select',
      '#title' => $this->t('Thumbnail style (carousel)'),
      '#description' => $this->t('Default thumbnail style used for the album carousel when creating an album. The album form can override this.'),
      '#options' => ['' => '- ' . $this->t('None') . ' -'] + $image_style_options,
      '#default_value' => $config->get('prefered_thumbnail_style') ?? '',
      '#required' => FALSE,
    ];

    $form['album']['prefered_light_table_style'] = [
      '#type' => 'select',
      '#title' => $this->t('Light table image style'),
      '#description' => $this->t('Default derivative used for thumbnails in the media light table (a single image is loaded for every zoom level). The album form can override this.'),
      '#options' => ['' => '- ' . $this->t('None') . ' -'] + $image_style_options,
      '#default_value' => $config->get('prefered_light_table_style') ?? '',
      '#required' => FALSE,
    ];

    $form['album']['prefered_media_directory'] = [
      '#type' => 'select',
      '#title' => $this->t('Preferred Media Directory'),
      '#description' => $this->t('Select taxonomy containing directories to store medias.'),
      '#options' => ['' => '- ' . $this->t('None') . ' -'] + $vocabularies,
      '#default_value' => $config->get('prefered_media_directory') ??
      (array_key_exists('media_album_av_folders', $vocabularies) ? 'media_album_av_folders' : NULL) ?? 'private',
      '#required' => FALSE,
    ];

    $form['album']['browser_initial_directory'] = [
      '#type' => 'select',
      '#title' => $this->t('Media Browser Initial Directory'),
      '#description' => $this->t('Select which directory the "Select media" browser opens on. "Album directory" uses the directory field of the edited album when available. "Root" keeps the current behavior and can be slow because it lists every media.'),
      '#options' => [
        'album' => $this->t('Album directory (recommended)'),
        'root' => $this->t('Root (all media)'),
      ],
      '#default_value' => $config->get('browser_initial_directory') ?? 'album',
      '#required' => FALSE,
    ];

    // ==========================================
    // 1c. EXPORT RETENTION (cron purge)
    // ==========================================
    $form['export_retention'] = [
      '#type' => 'details',
      '#title' => $this->t('Export Retention'),
      '#group' => 'tabs',
      '#open' => FALSE,
    ];

    $form['export_retention']['description'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Exports are stored under private://album-export. A new export of an album deletes the previous export of the same album. Older exports are deleted by cron after the retention period. Only files tracked in the export history are ever deleted.') . '</p>',
    ];

    $form['export_retention']['export_retention_hours'] = [
      '#type' => 'number',
      '#title' => $this->t('Keep exports for (hours)'),
      '#description' => $this->t('Exports older than this are deleted by cron (0 = delete on next cron run). Default: 24.'),
      '#default_value' => $config->get('export_retention_hours') ?? 24,
      '#min' => 0,
      '#max' => 8760,
      '#required' => TRUE,
    ];

    // ==========================================
    // 1d. SECURITY (download tokens)
    // ==========================================
    $form['security'] = [
      '#type' => 'details',
      '#title' => $this->t('Security'),
      '#group' => 'tabs',
      '#open' => FALSE,
    ];

    $form['security']['secure_token_ttl'] = [
      '#type' => 'number',
      '#title' => $this->t('Download token lifetime (seconds)'),
      '#description' => $this->t('How long signed file download URLs stay valid. Shorter is safer against leaked URLs. Default: 3600 (1 hour), max: 86400 (24 hours).'),
      '#default_value' => $config->get('secure_token_ttl') ?? 3600,
      '#min' => 60,
      '#max' => 86400,
      '#required' => TRUE,
    ];

    // ==========================================
    // 1e. CACHE (LiteSpeed / LSCache headers)
    // ==========================================
    $form['cache'] = [
      '#type' => 'details',
      '#title' => $this->t('Cache (LiteSpeed)'),
      '#group' => 'tabs',
      '#open' => FALSE,
    ];

    $form['cache']['description'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Inject LiteSpeed cache headers directly on album image responses. The Drupal lscache module is not required; LiteSpeed must have CacheLookup configured. This does not cache full HTML pages.') . '</p>',
    ];

    $form['cache']['lscache_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable LiteSpeed cache headers'),
      '#description' => $this->t('Adds X-LiteSpeed-Cache-Control and vary headers on image responses served by the album proxy controllers (private cache, per session). Disable if the site is not served by LiteSpeed.'),
      '#default_value' => (bool) ($config->get('lscache_enabled') ?? TRUE),
    ];

    // ==========================================
    // 1f. UPLOAD (chunk size)
    // ==========================================
    $form['upload'] = [
      '#type' => 'details',
      '#title' => $this->t('Upload'),
      '#group' => 'tabs',
      '#open' => FALSE,
    ];

    $form['upload']['upload_chunk_size_mb'] = [
      '#type' => 'number',
      '#title' => $this->t('Chunk size (MB)'),
      '#description' => $this->t('Files are sent in chunks of this size. Larger chunks mean fewer HTTP requests (faster for big files) but each request must stay below the PHP limits. Current server limits: upload_max_filesize @upload, post_max_size @post.', [
        '@upload' => ini_get('upload_max_filesize') ?: '-',
        '@post' => ini_get('post_max_size') ?: '-',
      ]),
      '#default_value' => $config->get('upload_chunk_size_mb') ?? 2,
      '#min' => 1,
      '#max' => 64,
      '#required' => TRUE,
    ];

    // ==========================================
    // 1f. VIDEO (encodeur + diagnostic)
    // ==========================================
    $form['video'] = [
      '#type' => 'details',
      '#title' => $this->t('Video'),
      '#group' => 'tabs',
      '#open' => FALSE,
    ];

    $form['video']['description'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Encoder used to re-encode non browser-readable videos (H.264/AAC faststart). Availability depends on the ffmpeg build of each environment.') . '</p>',
    ];

    $form['video']['video_encoder'] = [
      '#type' => 'select',
      '#title' => $this->t('Video encoder'),
      '#description' => $this->t('libx264: best quality (needs full ffmpeg build). libopenh264: open-source H.264, slightly larger files. mpeg4: universal fallback. auto: best available.'),
      '#options' => [
        'auto' => $this->t('Auto (best available)'),
        'libx264' => 'libx264 (H.264, best quality)',
        'libopenh264' => 'libopenh264 (H.264, open-source)',
        'mpeg4' => 'mpeg4 (universal fallback)',
      ],
      '#default_value' => $config->get('video_encoder') ?? 'auto',
      '#required' => TRUE,
    ];

    // ==========================================
    // 1e. LOGS (niveau par module)
    // ==========================================
    $form['logs'] = [
      '#type' => 'details',
      '#title' => $this->t('Logs'),
      '#group' => 'tabs',
      '#open' => FALSE,
    ];

    $form['logs']['description'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Minimum log level per module channel. Messages below the threshold are dropped before watchdog. "Debug" logs every READRANGE/proxy call — useful for diagnosis, noisy in production.') . '</p>',
    ];

    $log_levels = $config->get('log_levels') ?? [];
    $level_options = [
      'debug' => $this->t('Debug (tout)'),
      'info' => $this->t('Info et plus'),
      'notice' => $this->t('Notice et plus'),
      'warning' => $this->t('Avertissements et erreurs'),
      'error' => $this->t('Erreurs uniquement'),
      'none' => $this->t('Aucun log'),
    ];
    foreach ([
      'media_album_av' => $this->t('Media Album AV (formulaires, batch)'),
      'media_album_av_common' => $this->t('Media Album AV Common (services)'),
      'media_album_s3' => $this->t('Media Album S3 (proxy, READRANGE)'),
    ] as $channel => $title) {
      $form['logs']['log_levels'][$channel] = [
        '#type' => 'select',
        '#title' => $title,
        '#options' => $level_options,
        '#default_value' => $log_levels[$channel] ?? 'warning',
        '#required' => TRUE,
      ];
    }

    // ==========================================
    // 2. CONFIGURATION PAR TYPE DE MÉDIA
    // ==========================================
    $form['media_authors'] = [
      '#type' => 'details',
      '#title' => $this->t('Media Type Author Fields'),
      '#group' => 'tabs',
      '#open' => FALSE,
      '#tree' => TRUE,
    ];

    $form['media_authors']['description'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Configure which field should be used as "Author" for each media type.') . '</p>',
    ];

    // Get the accepted media bundle types from the node field configuration.
    $accepted_bundles = $this->getAcceptedMediaBundles($album_content_type);

    if (empty($accepted_bundles)) {
      $form['media_authors']['no_media_types'] = [
        '#type' => 'markup',
        '#markup' => '<p>' . $this->t('No media types are configured for this content type.') . '</p>',
      ];
      return parent::buildForm($form, $form_state);
    }

    // Load only the accepted media types.
    $media_types = $this->entityTypeManager->getStorage('media_type')->loadMultiple($accepted_bundles);
    $media_types_options = [];
    foreach ($media_types as $media_type) {
      $media_types_options[$media_type->id()] = $media_type->label();
    }

    if (empty($media_types_options)) {
      $form['media_authors']['no_media_types'] = [
        '#type' => 'markup',
        '#markup' => '<p>' . $this->t('No media types available.') . '</p>',
      ];
      return parent::buildForm($form, $form_state);
    }

    // Create fieldset for each media type inside the media_authors tab.
    foreach ($media_types_options as $media_type_id => $media_type_label) {
      $form['media_authors']['author_fields_' . $media_type_id] = [
        '#type' => 'details',
        '#title' => $this->t('Author field for @media_type', ['@media_type' => $media_type_label]),
        '#open' => FALSE,
      ];

      // Get available fields for this media type.
      $media_fields = $field_manager->getFieldDefinitions('media', $media_type_id);
      $field_options = [];

      foreach ($media_fields as $field_name => $field_def) {
        // Only offer string and taxonomy reference fields.
        if ($field_def->getType() === 'string' ||
            ($field_def->getType() === 'entity_reference' &&
             $field_def->getSetting('target_type') === 'taxonomy_term')) {
          $field_options[$field_name . '|' . $media_type_id] = $field_def->getLabel() ?: $field_name;
        }
      }

      if (empty($field_options)) {
        $form['media_authors']['author_fields_' . $media_type_id]['no_fields'] = [
          '#type' => 'markup',
          '#markup' => '<p>' . $this->t('No suitable fields found for this media type.') . '</p>',
        ];
        continue;
      }

      // Add select field for author field selection.
      $form['media_authors']['author_fields_' . $media_type_id]['field_name'] = [
        '#type' => 'select',
        '#title' => $this->t('Select author field'),
        '#options' => ['' => $this->t('- None -')] + $field_options,
        // BUG-1 : l'ancien code utilisait `$value . '|' . $id ?? $fallback`,
        // où ?? a une précédence plus faible que la concaténation : le
        // fallback n'était jamais utilisé et la config valait '|media_type'.
        '#default_value' => $this->defaultTaxonomyField('author_fields', $media_type_id, $this->getDefaultAuthorField($media_type_id)),
        '#description' => $this->t('Select the field to use as author for this media type.'),
      ];

      $form['media_authors']['author_fields_' . $media_type_id]['autocreate'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Allow auto-creation of new authors'),
        '#default_value' => $config->get('author_fields.' . $media_type_id . '.autocreate') ?? FALSE,
        '#description' => $this->t('If checked, typing a new author name will automatically create it in the vocabulary.'),
        '#states' => [
          'invisible' => [
            ':input[name="media_authors[author_fields_' . $media_type_id . '][field_name]"]' => ['value' => ''],
          ],
        ],
      ];
    }

    // ==========================================
    // 3. MEDIA MOMENT FIELDS
    // ==========================================
    $form['media_moments'] = [
      '#type' => 'details',
      '#title' => $this->t('Media Type Moment Fields'),
      '#group' => 'tabs',
      '#open' => FALSE,
      '#tree' => TRUE,
    ];

    $form['media_moments']['description'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Configure which taxonomy field stores the "Moment" for each media type, and whether new terms can be auto-created.') . '</p>',
    ];

    foreach ($media_types_options as $media_type_id => $media_type_label) {
      $form['media_moments']['moment_fields_' . $media_type_id] = [
        '#type' => 'details',
        '#title' => $this->t('Moment field for @media_type', ['@media_type' => $media_type_label]),
        '#open' => FALSE,
      ];

      // Récupérer uniquement les champs entity_reference → taxonomy_term.
      $media_fields = $field_manager->getFieldDefinitions('media', $media_type_id);
      $taxonomy_field_options = ['' => $this->t('- None -')];

      foreach ($media_fields as $field_name => $field_def) {
        if ($field_def->getType() === 'entity_reference' &&
        $field_def->getSetting('target_type') === 'taxonomy_term') {
          $taxonomy_field_options[$field_name . '|' . $media_type_id] = $field_def->getLabel() ?: $field_name;
        }
      }

      $form['media_moments']['moment_fields_' . $media_type_id]['field_name'] = [
        '#type' => 'select',
        '#title' => $this->t('Moment field'),
        '#options' => $taxonomy_field_options,
        // BUG-1 : même bug de précédence ?? que pour les champs auteur.
        '#default_value' => $this->defaultTaxonomyField('moment_fields', $media_type_id, $this->getDefaultMomentField($media_type_id)),
        '#description' => $this->t('Taxonomy field used as "Moment" for this media type.'),
      ];

      $form['media_moments']['moment_fields_' . $media_type_id]['autocreate'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Allow auto-creation of new terms'),
        '#default_value' => $config->get('moment_fields.' . $media_type_id . '.autocreate') ?? FALSE,
        '#description' => $this->t('If checked, typing a new term name will automatically create it in the vocabulary.'),
        '#states' => [
          'invisible' => [
            ':input[name="media_moments[moment_fields_' . $media_type_id . '][field_name]"]' => ['value' => ''],
          ],
        ],
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * Builds a "field|media_type" select default without ?? precedence bugs.
   *
   * @param string $group
   *   Config group: "author_fields" or "moment_fields".
   * @param string $media_type_id
   *   The media type ID.
   * @param string $default_field
   *   Fallback field name when the config is empty.
   *
   * @return string
   *   The value matching an option key, or '' for "- None -".
   */
  private function defaultTaxonomyField(string $group, string $media_type_id, string $default_field): string {
    $field = (string) $this->config('media_album_av.settings')
      ->get($group . '.' . $media_type_id . '.field_name');
    if ($field === '') {
      $field = $default_field;
    }
    return $field !== '' ? $field . '|' . $media_type_id : '';
  }

  /**
   * Get default author field for a media type.
   *
   * @param string $media_type_id
   *   The media type ID.
   *
   * @return string
   *   The default author field name, or empty string if none.
   */
  private function getDefaultAuthorField(string $media_type_id): string {
    $defaults = [
      'media_album_av_photo' => 'field_media_album_av_author',
      'media_album_av_video' => 'field_media_album_av_author',
    ];

    return $defaults[$media_type_id] ?? '';
  }

  /**
   * Get text/string fields available in the media_album_av node.
   *
   * @return array<string, string>
   *   Array of field names suitable for storing authors.
   */
  private function getNodeAuthorFields(string $content_type = 'media_album_av'): array {
    $field_manager = $this->entityFieldManager;
    $node_fields = $field_manager->getFieldDefinitions('node', $content_type);
    $field_options = [];

    foreach ($node_fields as $field_name => $field_def) {
      // Only offer string and text fields.
      if ($field_def->getType() === 'string' ||
          $field_def->getType() === 'string_long' ||
          $field_def->getType() === 'text' ||
          $field_def->getType() === 'text_long') {
        $field_options[$field_name] = $field_def->getLabel() ?: $field_name;
      }
    }

    return $field_options;
  }

  /**
   * Get default moment field for a media type.
   *
   * @param string $media_type_id
   *   The media type ID.
   *
   * @return string
   *   The default moment field name, or empty string if none.
   */
  private function getDefaultMomentField(string $media_type_id): string {
    $defaults = [
      'media_album_av_photo' => 'field_media_album_av_moment',
      'media_album_av_video' => 'field_media_album_av_moment',
    ];

    return $defaults[$media_type_id] ?? '';
  }

  /**
   * Get the media bundle types accepted by the media_album_av node type.
   *
   * @return array<string>
   *   Array of accepted media bundle IDs.
   */
  private function getAcceptedMediaBundles(string $content_type = 'media_album_av'): array {
    $field_manager = $this->entityFieldManager;

    // Get field definitions for the media_album_av node type.
    $node_fields = $field_manager->getFieldDefinitions('node', $content_type);

    // Find the media reference field.
    foreach ($node_fields as $field_name => $field_def) {
      if (($field_def->getType() === 'entity_reference' || $field_def->getType() === 'media_album_media_reference') &&
          $field_def->getSetting('target_type') === 'media') {

        // Get the handler settings which contains target bundles.
        $handler_settings = $field_def->getSetting('handler_settings') ?? [];
        $target_bundles = $handler_settings['target_bundles'] ?? [];

        if (!empty($target_bundles)) {
          return array_keys($target_bundles);
        }
      }
    }

    return [];
  }

  /**
   * Build the draggable term order list for one multi-album level.
   *
   * @param int $delta
   *   Level delta (0-based).
   * @param string $field
   *   Prefixed grouping field (global:vid, node:xxx, media:yyy).
   * @param array $stored_terms
   *   Previously stored term IDs (order).
   *
   * @return array
   *   Form element (container with hidden order + draggable list).
   */
  protected function buildMultiAlbumTermOrderElement(int $delta, string $field, array $stored_terms): array {
    $element = [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'mav-multi-album-terms-' . $delta,
        'class' => ['mav-multi-album-terms'],
      ],
    ];
    if ($field === '') {
      $element['empty'] = [
        '#markup' => '<em>' . $this->t('Select a taxonomy to configure its term order.') . '</em>',
      ];
      return $element;
    }

    $taxo = $this->getTaxonomyDefinition($field);
    if (!$taxo || empty($taxo['is_taxonomy'])) {
      $element['empty'] = [
        '#markup' => '<em>' . $this->t('This field is not a taxonomy.') . '</em>',
      ];
      return $element;
    }

    $weights = [];
    foreach (array_values($stored_terms) as $weight => $tid) {
      $weights[(string) (int) $tid] = $weight;
    }
    try {
      $terms = \Drupal::service('media_album_av_common.taxonomy_hierarchy_provider')
        ->getTerms($field, (array) ($taxo['vocabularies'] ?? []), $weights, NULL);
    }
    catch (\Throwable) {
      $terms = [];
    }

    $order_id = 'mav-term-order-' . $delta;
    $element['order'] = [
      '#type' => 'hidden',
      '#id' => $order_id,
      '#attributes' => ['id' => $order_id],
      // #default_value (not #value) so the order updated by Sortable in the
      // browser is actually submitted; #value is immutable by design.
      '#default_value' => implode(',', array_map(static fn($term) => (int) $term['id'], $terms)),
    ];

    $items = '';
    foreach ($terms as $term) {
      $label = Html::escape((string) ($term['label'] ?? ''));
      $vid = Html::escape((string) ($term['vid'] ?? ''));
      $items .= '<li class="mav-term-item" data-tid="' . (int) $term['id'] . '">'
        . '<span class="mav-term-handle" aria-hidden="true">⠿</span>'
        . '<span class="mav-term-label">' . $label . '</span>'
        . ($vid !== '' ? '<span class="mav-term-vid">' . $vid . '</span>' : '')
        . '</li>';
    }
    if ($items === '') {
      $element['list'] = [
        '#markup' => '<em>' . $this->t('No term in this taxonomy.') . '</em>',
      ];
      return $element;
    }
    $element['list'] = [
      '#markup' => '<ul class="mav-term-list" data-order-id="' . Html::escape($order_id) . '">' . $items . '</ul>',
    ];
    return $element;
  }

  /**
   * Find a grouping taxonomy definition by prefixed field.
   */
  protected function getTaxonomyDefinition(string $field): ?array {
    try {
      foreach (\Drupal::service('media_album_av_common.taxonomy_hierarchy_provider')
        ->getGroupingTaxonomies(TRUE) as $taxo) {
        if (($taxo['prefixed_field'] ?? '') === $field) {
          return $taxo;
        }
      }
    }
    catch (\Throwable) {
    }
    return NULL;
  }

  /**
   * Parse a comma-separated term order.
   *
   * @return int[]
   */
  protected function parseTermOrder(string $raw): array {
    $tids = [];
    foreach (explode(',', $raw) as $part) {
      $part = trim($part);
      if ($part === '') {
        continue;
      }
      $tid = (int) $part;
      if (!in_array($tid, $tids, TRUE)) {
        $tids[] = $tid;
      }
    }
    return $tids;
  }

  /**
   * AJAX callback: rebuild the term order list of a multi-album level.
   */
  public static function updateMultiAlbumTermsAjax(array &$form, FormStateInterface $form_state): array {
    $trigger = $form_state->getTriggeringElement() ?? [];
    $parents = $trigger['#array_parents'] ?? [];
    $delta = count($parents) >= 2 ? (int) $parents[count($parents) - 2] : 0;
    return $form['grouping']['multi_album']['levels'][$delta]['terms']
      ?? $form['grouping']['multi_album'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $chunk_mb = (int) $form_state->getValue(['upload', 'upload_chunk_size_mb']);
    if ($chunk_mb <= 0) {
      return;
    }
    $limit = PHP_INT_MAX;
    foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
      $raw = ini_get($setting);
      if ($raw === FALSE || $raw === '') {
        continue;
      }
      $bytes = Bytes::toNumber($raw);
      // 0 means "no limit" for post_max_size.
      if ($bytes > 0) {
        $limit = min($limit, $bytes);
      }
    }
    if ($limit !== PHP_INT_MAX && $chunk_mb * 1024 * 1024 >= $limit) {
      $form_state->setErrorByName('upload][upload_chunk_size_mb', $this->t('The chunk size must be smaller than the PHP limits (upload_max_filesize @upload, post_max_size @post).', [
        '@upload' => ini_get('upload_max_filesize') ?: '-',
        '@post' => ini_get('post_max_size') ?: '-',
      ]));
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('media_album_av.settings');
    $values = $form_state->getValues();

    // Save the node authors field selection.
    $config->set('node_authors_field', $values['global']['node_authors_field']);

    // Save grouping settings.
    $config->set('grouping_config_field', $values['grouping']['grouping_config_field']);
    $default_hierarchy = [];
    foreach ($values['grouping']['default_grouping_hierarchy'] ?? [] as $row) {
      $field = $row['field'] ?? '';
      if ($field !== '' && !in_array($field, $default_hierarchy, TRUE)) {
        $default_hierarchy[] = $field;
      }
    }
    $config->set('default_grouping_hierarchy', $default_hierarchy);

    // Multi-album grouping hierarchy + term order.
    $multi_hierarchy = [];
    foreach ($values['grouping']['multi_album']['levels'] ?? [] as $row) {
      $field = trim((string) ($row['field'] ?? ''));
      if ($field === '') {
        continue;
      }
      $taxo = $this->getTaxonomyDefinition($field);
      $vids = array_values((array) ($taxo['vocabularies'] ?? []));
      $is_taxonomy = !empty($taxo['is_taxonomy']);
      $allowed = [0 => TRUE];
      if ($is_taxonomy) {
        try {
          $provider = \Drupal::service('media_album_av_common.taxonomy_hierarchy_provider');
          foreach ($vids as $vid) {
            foreach ($provider->getAllTermIds((string) $vid) as $tid) {
              $allowed[(int) $tid] = TRUE;
            }
          }
        }
        catch (\Throwable) {
        }
      }
      $terms = [];
      if ($is_taxonomy) {
        foreach ($this->parseTermOrder((string) ($row['terms']['order'] ?? '')) as $tid) {
          if (isset($allowed[(int) $tid]) && !in_array((int) $tid, $terms, TRUE)) {
            $terms[] = (int) $tid;
          }
        }
        // Complète avec les termes non listés (nouveaux termes, Non classé).
        foreach (array_keys($allowed) as $tid) {
          if (!in_array((int) $tid, $terms, TRUE)) {
            $terms[] = (int) $tid;
          }
        }
      }
      $multi_hierarchy[] = [
        'field' => $field,
        'vocabularies' => $vids,
        'terms' => $terms,
      ];
    }
    $config->set('multi_album_grouping_hierarchy', $multi_hierarchy);

    // Save album settings.
    $config->set('album_content_type', $values['album']['album_content_type']);
    $config->set('event_vocabulary', $values['album']['event_vocabulary']);
    $config->set('event_group_vocabulary', $values['album']['event_group_vocabulary'] ?? '');
    $config->set('caption_field', $values['album']['caption_field']);
    $config->set('media_caption_field', $values['album']['media_caption_field'] ?? '');
    $config->set('prefered_media_type_photo', $values['album']['prefered_media_type_photo']);
    $config->set('prefered_media_type_video', $values['album']['prefered_media_type_video']);
    $config->set('prefered_storage_location', $values['album']['prefered_storage_location']);
    $config->set('prefered_image_style', $values['album']['prefered_image_style'] ?? '');
    $config->set('prefered_thumbnail_style', $values['album']['prefered_thumbnail_style'] ?? '');
    $config->set('prefered_light_table_style', $values['album']['prefered_light_table_style'] ?? '');
    $config->set('prefered_media_directory', $values['album']['prefered_media_directory']);
    $config->set('browser_initial_directory', $values['album']['browser_initial_directory'] ?? 'album');
    $config->set('export_retention_hours', max(0, (int) ($values['export_retention']['export_retention_hours'] ?? 24)));
    $config->set('secure_token_ttl', max(60, min(86400, (int) ($values['security']['secure_token_ttl'] ?? 3600))));
    $config->set('lscache_enabled', (bool) ($values['cache']['lscache_enabled'] ?? FALSE));
    $config->set('upload_chunk_size_mb', max(1, min(64, (int) ($values['upload']['upload_chunk_size_mb'] ?? 2))));
    $config->set('video_encoder', $values['video']['video_encoder'] ?? 'auto');
    $allowed_levels = ['debug', 'info', 'notice', 'warning', 'error', 'none'];
    $log_levels = [];
    foreach (['media_album_av', 'media_album_av_common', 'media_album_s3'] as $channel) {
      $level = $values['logs']['log_levels'][$channel] ?? 'warning';
      $log_levels[$channel] = in_array($level, $allowed_levels, TRUE) ? $level : 'warning';
    }
    $config->set('log_levels', $log_levels);
    $config->set('prefered_thumbnail_storage', $values['album']['thumbnail_storage'] ?? 'local');
    $this->applyStorageLocation($values['album']['prefered_storage_location'] ?? 'private');

    // Extract the author_fields from the nested structure.
    $author_fields = $values['media_authors'] ?? [];

    // Clean up: only keep entries with non-empty field_name values.
    $cleaned_author_fields = [];
    foreach ($author_fields as $key => $settings) {
      if (isset($settings['field_name']) && !empty($settings['field_name'])) {
        // Extract media type ID from key if present and field name from value.
        $parts = explode('|', $settings['field_name']);
        // Fallback to key if no media type ID in field_name.
        $media_type_id = array_pop($parts) ?? $key;
        $field_name = implode('|', $parts);
        $autocreate = (bool) ($settings['autocreate'] ?? FALSE);
        // N15 : même guard que moment_fields — ne jamais stocker un
        // field_name vide (clé corrompue '|media_type_id').
        if (!empty($field_name)) {
          $cleaned_author_fields[$media_type_id] = [
            'field_name' => $field_name,
            'autocreate' => $autocreate,
          ];
        }
      }
    }
    $config->set('author_fields', $cleaned_author_fields)->save();

    // Moment fields - iterate over the actual structure.
    $moment_fields_raw = $values['media_moments'] ?? [];
    $cleaned_moment_fields = [];
    foreach ($moment_fields_raw as $key => $settings) {
      // Only process entries that have field_name and autocreate (i.e., actual field config, not metadata)
      if (isset($settings['field_name']) && !empty($settings['field_name'])) {
        // Extract media type ID from key if present and field name from value.
        $parts = explode('|', $settings['field_name']);
        // Fallback to key if no media type ID in field_name.
        $media_type_id = array_pop($parts) ?? $key;
        $field_name = implode('|', $parts);
        $autocreate = (bool) ($settings['autocreate'] ?? FALSE);
        if (!empty($field_name)) {
          $cleaned_moment_fields[$media_type_id] = [
            'field_name' => $field_name,
            'autocreate' => $autocreate,
          ];
        }
      }
    }

    $config->set('moment_fields', $cleaned_moment_fields)->save();

    // Keep the album Event Group field aligned with the selected
    // vocabulary so the autocomplete and taxonomy tree stay consistent.
    $event_group_vocabulary = $values['album']['event_group_vocabulary'] ?? '';
    $field = \Drupal::entityTypeManager()->getStorage('field_config')
      ->load('node.' . $values['album']['album_content_type'] . '.field_media_album_av_event_group');
    if ($field) {
      $handler_settings = $field->getSetting('handler_settings') ?? [];
      $handler_settings['target_bundles'] = $event_group_vocabulary !== ''
        ? [$event_group_vocabulary => $event_group_vocabulary]
        : [];
      $field->setSetting('handler_settings', $handler_settings);
      $field->save();
    }

    parent::submitForm($form, $form_state);
  }

  /**
   * Get available content types.
   *
   * @return array<string, string>
   *   Array of content type options.
   */
  private function getContentTypes(): array {
    $options = [];
    $content_types = $this->entityTypeManager->getStorage('node_type')->loadMultiple();

    foreach ($content_types as $type) {
      $options[$type->id()] = $type->label();
    }

    return $options;
  }

  /**
   * Get available vocabularies.
   *
   * @return array<string, string>
   *   Array of vocabulary options.
   */
  private function getVocabularies(): array {
    $options = [];
    $vocabularies = $this->entityTypeManager->getStorage('taxonomy_vocabulary')->loadMultiple();

    foreach ($vocabularies as $vocab) {
      $options[$vocab->id()] = $vocab->label();
    }

    return $options;
  }

/**
   * Get media types by MIME category.
   *
   * @param string $category
   *   The MIME category (e.g., 'image', 'video').
   *
   * @return array<string, string>
   *   Array of media type options matching the category.
   */
  private function getMediaTypesByCategory(string $category): array {
    $options = [];
    $media_types = $this->entityTypeManager->getStorage('media_type')->loadMultiple();

    foreach ($media_types as $media_type) {
      $bundle_id = $media_type->id();

      // Determine if this media type is for image or video based on bundle name.
      $is_image = stripos($bundle_id, 'image') !== FALSE ||
                  stripos($bundle_id, 'photo') !== FALSE ||
                  stripos($bundle_id, 'picture') !== FALSE;

      $is_video = stripos($bundle_id, 'video') !== FALSE ||
                  stripos($bundle_id, 'mov') !== FALSE;

      // Add to options if it matches the requested category.
      if (($category === 'image' && $is_image) || ($category === 'video' && $is_video)) {
        $options[$media_type->id()] = $media_type->label();
      }
    }

    return $options;
  }

  /**
   * Get available stream wrappers.
   *
   * @return array<string, string>
   *   Array of stream wrapper options.
   */
  private function getStreamWrappers(): array {
    $options = [];
    $stream_wrappers = \Drupal::service('stream_wrapper_manager')->getWrappers(StreamWrapperInterface::VISIBLE);

    foreach ($stream_wrappers as $scheme => $wrapper_info) {
      $label = $wrapper_info['name'] ?? ucfirst($scheme);
      $options[$scheme] = $label . ' (' . $scheme . '://)';
    }

    return $options;
  }

  /**
   * Applies the selected storage scheme to album media file fields.
   *
   * This is what makes the setting effective for new uploads: media_directories
   * builds its upload location from the field storage "uri_scheme".
   *
   * @param string $scheme
   *   "public", "private" or "albumav".
   */
  private function applyStorageLocation(string $scheme): void {
    if (!AlbumConfigService::isAllowedStorageScheme($scheme)) {
      $scheme = 'private';
    }

    if ($scheme === 'albumav' && !\Drupal::moduleHandler()->moduleExists('media_album_s3')) {
      $scheme = 'private';
    }

    $field_storage = \Drupal::entityTypeManager()->getStorage('field_storage_config');
    foreach (['field_media_album_av_photo', 'field_media_album_av_video'] as $field_name) {
      $storage = $field_storage->load('media.' . $field_name);
      if ($storage && $storage->getSetting('uri_scheme') !== $scheme) {
        $storage->setSetting('uri_scheme', $scheme);
        $storage->save();
      }
    }
  }

/**
   * Get string_long fields available in the media_album_av node.
   *
   * @return array<string, string>
   *   Array of string_long field options.
   */
  private function getNodeStringLongFields(string $content_type = 'media_album_av'): array {
    $options = [];

    $field_definitions = $this->entityFieldManager->getFieldDefinitions('node', $content_type);

    foreach ($field_definitions as $field_name => $field_def) {
      if ($field_def->getType() === 'string_long') {
        $options[$field_name] = $field_def->getLabel() ?: $field_name;
      }
    }

    return $options;
  }

}
