<?php

namespace Drupal\media_album_av\Form;

  use Drupal\Core\Batch\BatchBuilder;
  use Drupal\Core\Entity\EntityTypeManagerInterface;
  use Drupal\Core\Form\FormBase;
  use Drupal\Core\Form\FormStateInterface;
  use Drupal\image\Entity\ImageStyle;
  use Drupal\image\ImageStyleInterface;
  use Drupal\media_album_av\Service\DerivativeGenerator;
  use Drupal\media_album_s3\Service\RemoteFileStatusService;
  use Drupal\media_album_av_common\Service\DerivativePlacementService;
  use Drupal\media_album_av\Service\VideoThumbnailGenerator;
  use Drupal\Core\StreamWrapper\StreamWrapperManager;
  use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
  use Drupal\Core\Url;
  use Drupal\file\FileInterface;
  use Symfony\Component\DependencyInjection\ContainerInterface;
  use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Form to regenerate image style derivatives for album media.
 */
class MediaAlbumAvRegenerateDerivativesForm extends FormBase implements ContainerInjectionInterface {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The derivative placement service (av_common, no S3 dependency).
   *
   * @var \Drupal\media_album_av_common\Service\DerivativePlacementService
   */
  protected $derivativePlacement;

  /**
   * The derivative generator.
   *
   * @var \Drupal\media_album_av\Service\DerivativeGenerator
   */
  protected $derivativeGenerator;

  /**
   * The video thumbnail generator.
   *
   * @var \Drupal\media_album_av\Service\VideoThumbnailGenerator
   */
  protected $videoThumbnailGenerator;

  /**
   * The authoritative remote file status service.
   *
   * @var \Drupal\media_album_s3\Service\RemoteFileStatusService|null
   */
  protected $remoteFileStatus;

  /**
   * The album grouping config service (per-album image/thumbnail styles).
   *
   * @var \Drupal\media_album_av_common\Service\AlbumGroupingConfigService|null
   */
  protected $groupingConfigService;

  /**
   * Constructs a MediaAlbumAvRegenerateDerivativesForm object.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    DerivativePlacementService $derivative_placement,
    ?DerivativeGenerator $derivative_generator = NULL,
    ?VideoThumbnailGenerator $video_thumbnail_generator = NULL,
    ?RemoteFileStatusService $remote_file_status = NULL,
    $grouping_config_service = NULL,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->derivativePlacement = $derivative_placement;
    $this->derivativeGenerator = $derivative_generator;
    $this->videoThumbnailGenerator = $video_thumbnail_generator;
    $this->remoteFileStatus = $remote_file_status;
    $this->groupingConfigService = $grouping_config_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('media_album_av_common.derivative_placement'),
      $container->get('media_album_av.derivative_generator'),
      $container->get('media_album_av.video_thumbnail_generator'),
      $container->has('media_album_s3.remote_file_status') ? $container->get('media_album_s3.remote_file_status') : NULL,
      $container->has('media_album_av_common.album_grouping_config') ? $container->get('media_album_av_common.album_grouping_config') : NULL,
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'media_album_av_regenerate_derivatives_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'core/drupal.ajax';

    // Check for album filter from query parameter.
    $album_id = \Drupal::request()->query->get('album');
    $target_albums = [];
    if (is_numeric($album_id) && (int) $album_id > 0) {
      $form_state->set('media_album_av_album_filter', (int) $album_id);
      $album = \Drupal\node\Entity\Node::load((int) $album_id);
      if ($album) {
        $target_albums = [$album];
      }
      // N12 (même classe que SEC-10) : ne pas divulguer le titre d'un album
      // que l'utilisateur ne peut pas voir.
      $album_title = ($album && $album->access('view')) ? $album->label() : $this->t('Album @id', ['@id' => $album_id]);
      $form['intro'] = [
        '#markup' => '<p>' . $this->t('This form regenerates image style derivatives for all media in the album <strong>@album</strong>. This is useful when you have changed image styles or when derivatives are missing/corrupted.', ['@album' => $album_title]) . '</p>',
      ];
    }
    else {
      $form_state->set('media_album_av_album_filter', NULL);
      $form['intro'] = [
        '#markup' => '<p>' . $this->t('This form regenerates image style derivatives for all media in all albums. This is useful when you have changed image styles or when derivatives are missing/corrupted.') . '</p>',
      ];
      // Scope matching the batch collection (published albums).
      $target_albums = array_values($this->entityTypeManager->getStorage('node')->loadMultiple(
        $this->entityTypeManager->getStorage('node')->getQuery()
          ->condition('type', 'media_album_av')
          ->condition('status', 1)
          ->accessCheck(FALSE)
          ->execute()
      ));
    }

    // Get available image styles.
    $image_styles = ImageStyle::loadMultiple();
    $style_options = [];
    foreach ($image_styles as $style) {
      $style_options[$style->id()] = $style->label() . ' (' . $style->id() . ')';
    }

    // Preselect the styles defined in the properties of the targeted
    // album(s) (image style + thumbnail style). Unchecked styles are
    // simply not regenerated; leaving everything unchecked still means
    // "all styles" (see submitForm()).
    $preselected_styles = array_values(array_intersect(
      $this->getAlbumDefinedStyleIds($target_albums),
      array_keys($style_options)
    ));

    $form['styles'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Image styles to regenerate'),
      '#description' => $preselected_styles !== []
        ? $this->t('Styles defined in the targeted album(s) properties are preselected. Adjust as needed; leave empty to regenerate all styles.')
        : $this->t('Select the image styles to regenerate. Leave empty to regenerate all styles.'),
      '#options' => $style_options,
      '#default_value' => $preselected_styles,
    ];

    $form['force'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Force regeneration'),
      '#description' => $this->t('If checked, existing derivatives will be deleted before regeneration. If unchecked, only missing derivatives will be generated.'),
      '#default_value' => FALSE,
    ];

    $form['limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Limit (media per batch)'),
      '#description' => $this->t('Number of media items to process per batch operation. Set to 0 for no limit.'),
      '#default_value' => 50,
      '#min' => 0,
      '#max' => 500,
    ];

    $form['progress'] = [
      '#type' => 'details',
      '#title' => $this->t('Progress'),
      '#open' => TRUE,
    ];

    $form['progress']['status'] = [
      '#type' => 'markup',
      '#markup' => '<div id="media-album-av-regen-status"><p>' . $this->t('Ready to start.') . '</p></div>',
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['back_to_dashboard'] = [
      '#type' => 'link',
      '#title' => $this->t('Retour au dashboard'),
      '#url' => Url::fromRoute('media_album_av.dashboard'),
      '#attributes' => ['class' => ['button']],
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Regenerate Derivatives'),
      '#attributes' => [
        'class' => ['button--primary'],
      ],
    ];

    return $form;
  }

  /**
   * Returns the image style IDs defined in the properties of the albums.
   *
   * Per album: the dedicated image style and thumbnail style fields
   * (with their legacy grouping-config JSON fallback, via
   * AlbumGroupingConfigService, no default fallback). Only styles that
   * still exist are kept.
   *
   * @param \Drupal\node\NodeInterface[] $albums
   *   Targeted album nodes.
   *
   * @return string[]
   *   Unique style IDs defined by at least one album.
   */
  protected function getAlbumDefinedStyleIds(array $albums): array {
    $service = $this->groupingConfigService
      ?? (\Drupal::service('module_handler')->moduleExists('media_album_av_common')
        ? \Drupal::service('media_album_av_common.album_grouping_config')
        : NULL);
    $ids = [];
    foreach ($albums as $album) {
      if ($service !== NULL) {
        foreach ([
          $service->getNodeImageStyleConfig($album, FALSE),
          $service->getNodeThumbnailStyleConfig($album, FALSE),
          $service->getNodeLightTableStyleConfig($album, FALSE),
        ] as $style_id) {
          if (is_string($style_id) && $style_id !== '' && ImageStyle::load($style_id)) {
            $ids[$style_id] = TRUE;
          }
        }
      }
      else {
        // Fallback without av_common: dedicated fields only.
        foreach (['field_mav_image_style', 'field_mav_thumbnail_style', 'field_mav_light_table_style'] as $field_name) {
          if ($album->hasField($field_name) && !$album->get($field_name)->isEmpty()) {
            $style_id = (string) $album->get($field_name)->value;
            if ($style_id !== '' && ImageStyle::load($style_id)) {
              $ids[$style_id] = TRUE;
            }
          }
        }
      }
    }
    return array_keys($ids);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $values = $form_state->getValues();
    $selected_styles = array_filter($values['styles'] ?? []);
    $force = (bool) ($values['force'] ?? FALSE);
    $limit = (int) ($values['limit'] ?? 50);

    // Get selected image style IDs.
    $style_ids = array_keys($selected_styles);
    if (empty($style_ids)) {
      // All styles.
      $styles = ImageStyle::loadMultiple();
      $style_ids = array_keys($styles);
    }

    // Store album filter in tempstore for batch operations.
    $album_filter = $form_state->get('media_album_av_album_filter');
    $tempstore = \Drupal::service('tempstore.private')->get('media_album_av');
    if ($album_filter) {
      $tempstore->set('regenerate_album_filter', $album_filter);
    }
    else {
      $tempstore->delete('regenerate_album_filter');
    }

    $batch = (new BatchBuilder())
      ->setTitle($this->t('Regenerating image derivatives'))
      ->setInitMessage($this->t('Starting...'))
      ->setProgressMessage($this->t('Processed @current out of @total.'))
      ->setErrorMessage($this->t('An error occurred.'))
      ->setFinishCallback([$this, 'batchFinished']);

    // First operation: collect media files.
    $batch->addOperation([$this, 'collectMediaFilesBatch'], []);

    // One operation for all media: each source is read once and every
    // requested style is generated from it.
    if (!empty($style_ids)) {
      $batch->addOperation([$this, 'regenerateMediaDerivativesBatch'], [$style_ids, $force, $limit]);
    }

    // Video thumbnail regeneration operation (FFMpeg-backed generator).
    if (!empty($style_ids) && $this->videoThumbnailGenerator !== NULL) {
      $batch->addOperation([$this, 'regenerateVideoThumbnailsBatch'], [$force, $style_ids]);
    }

    batch_set($batch->toArray());
    $form_state->setRebuild(TRUE);
  }

  /**
   * Batch operation: collect all media files from albums.
   */
  public function collectMediaFilesBatch(array &$context): void {
    if (empty($context['sandbox'])) {
      $context['sandbox']['progress'] = 0;
      $context['sandbox']['current'] = 0;
      $context['sandbox']['max'] = 0;
      $context['sandbox']['media_files'] = [];
      $context['sandbox']['video_files'] = [];
    }

    $album_filter = \Drupal::service('tempstore.private')->get('media_album_av')->get('regenerate_album_filter') ?? NULL;
    // Also check form_state via batch context? The form_state is not available in batch operations.
    // We'll store the filter in tempstore during submitForm.
    // For now, fallback to request query (but batch runs on separate requests).
    // We'll set it in submitForm.

    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', 'media_album_av')
      ->condition('status', 1)
      ->accessCheck(FALSE);

    if ($album_filter) {
      $query->condition('nid', $album_filter);
    }

    if (!isset($context['sandbox']['albums'])) {
      $nids = $query->execute();
      $context['sandbox']['albums'] = $nids;
      $context['sandbox']['max'] = count($nids);
    }

    $limit = 50;
    $albums = array_slice($context['sandbox']['albums'], $context['sandbox']['progress'], $limit);
    $media_files = &$context['sandbox']['media_files'];
    $video_files = &$context['sandbox']['video_files'];

    foreach ($albums as $nid) {
      $album = $this->entityTypeManager->getStorage('node')->load($nid);
      if (!$album) continue;

      if ($album->hasField('field_media_album_av_media') && !$album->get('field_media_album_av_media')->isEmpty()) {
        foreach ($album->get('field_media_album_av_media') as $item) {
          $media = $item->entity;
          if ($media) {
            // Photos
            if ($media->hasField('field_media_album_av_photo')) {
              $photo_item = $media->get('field_media_album_av_photo')->first();
              if ($photo_item && $photo_item->entity) {
                $file = $photo_item->entity;
                $source_uri = $file->getFileUri();
                if ($source_uri && StreamWrapperManager::getScheme($source_uri) === 'albumav') {
                  $media_files[$file->id()] = [
                    'fid' => $file->id(),
                    'uri' => $source_uri,
                    'filename' => $file->getFilename(),
                    'album_id' => (int) $nid,
                  ];
                }
              }
            }
            // Videos
            if ($media->hasField('field_media_album_av_video')) {
              $video_item = $media->get('field_media_album_av_video')->first();
              if ($video_item && $video_item->entity) {
                $file = $video_item->entity;
                $source_uri = $file->getFileUri();
                if ($source_uri && StreamWrapperManager::getScheme($source_uri) === 'albumav') {
                  $video_files[$file->id()] = [
                    'fid' => $file->id(),
                    'mid' => (int) $media->id(),
                    'uri' => $source_uri,
                    'filename' => $file->getFilename(),
                    'album_id' => (int) $nid,
                  ];
                }
              }
            }
          }
        }
      }
    }

    $context['sandbox']['progress'] += count($albums);
    $context['sandbox']['current'] = $context['sandbox']['progress'];

    // Periodic progress message.
    if ($context['sandbox']['progress'] % 100 === 0 || $context['sandbox']['progress'] >= $context['sandbox']['max']) {
      \Drupal::messenger()->addStatus($this->t('Collected @count media files (@photo photos, @video videos) from @processed of @total albums.', [
        '@count' => count($media_files) + count($video_files),
        '@photo' => count($media_files),
        '@video' => count($video_files),
        '@processed' => $context['sandbox']['progress'],
        '@total' => $context['sandbox']['max'],
      ]));
    }

    if ($context['sandbox']['progress'] >= $context['sandbox']['max']) {
      $context['finished'] = 1;
      // Transmet la liste aux opérations suivantes via results.
      $context['results']['media_files'] = array_values($context['sandbox']['media_files']);
      $context['results']['video_files'] = array_values($context['sandbox']['video_files']);
      // Rapport agrégé, affiché sur le dashboard par batchFinished().
      $context['results']['regenerate_report']['collection'] = [
        'albums' => (int) $context['sandbox']['max'],
        'photos' => count($media_files),
        'videos' => count($video_files),
      ];
      \Drupal::messenger()->addStatus($this->t('Collection complete: @photo photos, @video videos from @total albums.', [
        '@photo' => count($media_files),
        '@video' => count($video_files),
        '@total' => $context['sandbox']['max'],
      ]));
    }
    else {
      $context['finished'] = $context['sandbox']['progress'] / $context['sandbox']['max'];
    }
  }

  /**
   * Batch operation: regenerate derivatives for every collected media file.
   *
   * Processes media files (not styles) so a given source is read once per
   * request: DerivativeGenerator memoises its local copy, and every
   * requested style is generated from it. Style-level counters keep the
   * dashboard report shape unchanged.
   *
   * @param string[] $style_ids
   *   The image style IDs to generate for each media file.
   * @param bool $force
   *   Whether existing derivatives must be replaced.
   * @param int $limit
   *   Number of media items to process per batch operation (0 = all).
   * @param array $context
   *   The batch context.
   */
  public function regenerateMediaDerivativesBatch(array $style_ids, bool $force, int $limit, array &$context): void {
    // La liste des médias vient de l'opération précédente via results
    // (le sandbox est vidé entre chaque opération batch).
    $media_files = $context['results']['media_files'] ?? [];
    if (empty($context['sandbox'])) {
      $context['sandbox']['progress'] = 0;
      $context['sandbox']['current'] = 0;
      $context['sandbox']['max'] = count($media_files);
      $context['sandbox']['force'] = $force;
      $context['sandbox']['styles'] = [];
      foreach ($style_ids as $style_id) {
        $context['sandbox']['styles'][$style_id] = [
          'processed' => 0,
          'generated' => 0,
          'errors' => 0,
          'failed_files' => [],
        ];
      }
    }

    $styles = [];
    foreach ($style_ids as $style_id) {
      $style = ImageStyle::load($style_id);
      if ($style) {
        $styles[$style_id] = $style;
      }
    }

    $total = count($media_files);
    $context['sandbox']['max'] = $total;

    $start = $context['sandbox']['progress'];
    $chunk = $limit > 0 ? $limit : $total;
    $end = min($start + $chunk, $total);
    $keys = array_keys($media_files);

    for ($i = $start; $i < $end; $i++) {
      $media_file = $media_files[$keys[$i]];
      $source_uri = $media_file['uri'];
      $album_id = $media_file['album_id'] ?? NULL;

      foreach ($styles as $style_id => $style) {
        try {
          // Résolution album par album : le stockage (local vs S3) dépend
          // de l'album propriétaire du fichier.
          $derivative_uri = $this->derivativePlacement->getDerivativeUri($style, $source_uri, $album_id);

          if ($force && file_exists($derivative_uri)) {
            try { \Drupal::service('file_system')->delete($derivative_uri); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
          }

          // Generate the derivative through the shared generator when
          // available (S3-aware); core fallback otherwise (public/private
          // sources write through their stream wrapper directly).
          $generated = $this->derivativeGenerator !== NULL
            ? $this->derivativeGenerator->generate($style, $source_uri, $derivative_uri)
            : $style->createDerivative($source_uri, $derivative_uri);
          if ($generated) {
            $context['sandbox']['styles'][$style_id]['generated']++;
          }
          else {
            $context['sandbox']['styles'][$style_id]['errors']++;
            if (count($context['sandbox']['styles'][$style_id]['failed_files']) < 20) {
              $context['sandbox']['styles'][$style_id]['failed_files'][] = $media_file['filename'] ?? $source_uri;
            }
          }
        }
        catch (\Throwable $e) {
          $context['sandbox']['styles'][$style_id]['errors']++;
          if (count($context['sandbox']['styles'][$style_id]['failed_files']) < 20) {
            $context['sandbox']['styles'][$style_id]['failed_files'][] = $media_file['filename'] ?? $source_uri;
          }
          \Drupal::logger('media_album_av')->error('Error regenerating @style derivative for FID @fid: @message', [
            '@style' => $style_id,
            '@fid' => $media_file['fid'] ?? 'unknown',
            '@message' => $e->getMessage(),
          ]);
        }
        $context['sandbox']['styles'][$style_id]['processed']++;
      }
    }

    $context['sandbox']['progress'] = $end;
    $context['sandbox']['current'] = $context['sandbox']['progress'];

    if ($context['sandbox']['progress'] >= $total) {
      $context['finished'] = 1;
      // Rapport agrégé, affiché sur le dashboard par batchFinished().
      foreach ($context['sandbox']['styles'] as $style_id => $stats) {
        $context['results']['regenerate_report']['styles'][$style_id] = [
          'processed' => (int) $stats['processed'],
          'generated' => (int) $stats['generated'],
          'errors' => (int) $stats['errors'],
          'failed_files' => array_values($stats['failed_files'] ?? []),
        ];
        \Drupal::messenger()->addStatus($this->t('Style @style: processed @processed, generated @generated, errors @errors', [
          '@style' => $style_id,
          '@processed' => $stats['processed'],
          '@generated' => $stats['generated'],
          '@errors' => $stats['errors'],
        ]));
        if (!empty($stats['failed_files'])) {
          \Drupal::messenger()->addWarning($this->t('Style @style: skipped files (possibly corrupted sources): @files', [
            '@style' => $style_id,
            '@files' => implode(', ', $stats['failed_files']),
          ]));
        }
      }
    }
    else {
      $context['finished'] = $context['sandbox']['progress'] / $total;
    }
  }

  /**
   * Batch operation: regenerate video thumbnails.
   *
   * @param bool $force
   *   Whether existing thumbnails and derivatives must be replaced.
   * @param string[] $style_ids
   *   The image style IDs to generate for the thumbnails.
   * @param array $context
   *   The batch context.
   */
  public function regenerateVideoThumbnailsBatch(bool $force, array $style_ids, array &$context): void {
    if ($this->videoThumbnailGenerator === NULL) {
      $context['finished'] = 1;
      return;
    }
    $video_files = $context['results']['video_files'] ?? [];
    // Initialize video-specific sandbox keys (may not exist if sandbox was
    // populated by previous batch operations).
    $context['sandbox']['processed'] = $context['sandbox']['processed'] ?? 0;
    $context['sandbox']['errors'] = $context['sandbox']['errors'] ?? 0;
    $context['sandbox']['generated'] = $context['sandbox']['generated'] ?? 0;
    if (empty($context['sandbox']['progress'])) {
      $context['sandbox']['progress'] = 0;
      $context['sandbox']['current'] = 0;
      $context['sandbox']['max'] = count($video_files);
      $context['sandbox']['force'] = $force;
    }

    $total = count($video_files);
    $context['sandbox']['max'] = $total;

    $start = $context['sandbox']['progress'];
    $end = min($start + 10, $total); // Smaller batch for videos.

    $keys = array_keys($video_files);
    for ($i = $start; $i < $end; $i++) {
      $key = $keys[$i];
      $video_file = $video_files[$key];

      try {
        $source_uri = $video_file['uri'];
        $fid = $video_file['fid'];
        $album_id = $video_file['album_id'] ?? NULL;

        // If force, delete existing thumbnail.
        if ($force) {
          $existing_uri = $this->derivativePlacement->getVideoThumbnailUri($source_uri, $album_id);
          $file_system = \Drupal::service('file_system');
          // FileSystemInterface has no exists() method on Drupal 10 (and
          // s3fs' S3fsFileSystemD103 does not provide one either): calling
          // it fatals. Use the authoritative status service instead, and
          // only skip the deletion when the file is known to be absent.
          $known_missing = $this->remoteFileStatus !== NULL
            ? $this->remoteFileStatus->isKnownMissing($existing_uri)
            : !@file_exists($existing_uri);
          if (!$known_missing) {
            $file_system->delete($existing_uri);
            // Also delete file entity if exists.
            $existing_files = \Drupal::entityTypeManager()->getStorage('file')->loadByProperties(['uri' => $existing_uri]);
            foreach ($existing_files as $ef) {
              $ef->delete();
            }
            // Drop memoised listings so the regeneration below does not
            // see the just-deleted thumbnail as still present.
            $this->remoteFileStatus?->invalidate($existing_uri);
          }
        }

        // Generate thumbnail.
        $file = $this->videoThumbnailGenerator->generateThumbnail($source_uri, $album_id);
        if ($file) {
          $context['sandbox']['generated']++;
          // The generator only writes the PNG: assign it to the media and
          // build the requested image style derivatives, like photos.
          $this->saveVideoThumbnailDerivatives($file, $video_file, $style_ids, $force);
        }
        else {
          $context['sandbox']['errors']++;
        }

        $context['sandbox']['processed']++;
      }
      catch (\Throwable $e) {
        $context['sandbox']['errors']++;
        \Drupal::logger('media_album_av')->error('Error regenerating video thumbnail for FID @fid: @message', [
          '@fid' => $video_file['fid'] ?? 'unknown',
          '@message' => $e->getMessage(),
        ]);
      }
    }

    $context['sandbox']['progress'] = $end;
    $context['sandbox']['current'] = $context['sandbox']['processed'];

    if ($context['sandbox']['progress'] >= $total) {
      $context['finished'] = 1;
      // Rapport agrégé, affiché sur le dashboard par batchFinished().
      $context['results']['regenerate_report']['video_thumbnails'] = [
        'processed' => (int) $context['sandbox']['processed'],
        'generated' => (int) $context['sandbox']['generated'],
        'errors' => (int) $context['sandbox']['errors'],
      ];
      \Drupal::messenger()->addStatus($this->t('Video thumbnails: processed @processed, generated @generated, errors @errors', [
        '@processed' => $context['sandbox']['processed'],
        '@generated' => $context['sandbox']['generated'],
        '@errors' => $context['sandbox']['errors'],
      ]));
    }
    else {
      $context['finished'] = $context['sandbox']['progress'] / $total;
    }
  }

  /**
   * Assigns a generated video thumbnail to its media and builds derivatives.
   *
   * @param \Drupal\file\FileInterface $file
   *   The generated thumbnail file.
   * @param array<string, mixed> $video_file
   *   The collected video entry (mid, album_id, ...).
   * @param string[] $style_ids
   *   The image style IDs to generate for the thumbnail.
   * @param bool $force
   *   Whether existing derivatives must be replaced.
   */
  protected function saveVideoThumbnailDerivatives(FileInterface $file, array $video_file, array $style_ids, bool $force): void {
    $album_id = isset($video_file['album_id']) ? (int) $video_file['album_id'] : NULL;
    $mid = (int) ($video_file['mid'] ?? 0);

    // Point the media thumbnail to the generated PNG so the light table and
    // the galleries display it instead of Drupal's generic video icon.
    if ($mid > 0) {
      $media = $this->entityTypeManager->getStorage('media')->load($mid);
      if ($media && $media->hasField('thumbnail') && (int) ($media->get('thumbnail')->target_id ?? 0) !== (int) $file->id()) {
        $media->set('thumbnail', ['target_id' => (int) $file->id()]);
        $media->save();
      }
    }

    foreach ($style_ids as $style_id) {
      $style = ImageStyle::load($style_id);
      if (!$style) {
        continue;
      }
      $derivative_uri = $this->derivativePlacement->getDerivativeUri($style, $file->getFileUri(), $album_id);
      if ($force && file_exists($derivative_uri)) {
        try {
          \Drupal::service('file_system')->delete($derivative_uri);
        }
        catch (\Exception $e) {
          // Best-effort cleanup only.
        }
      }
      try {
        if ($this->derivativeGenerator !== NULL) {
          $this->derivativeGenerator->generate($style, $file->getFileUri(), $derivative_uri);
        }
        else {
          $style->createDerivative($file->getFileUri(), $derivative_uri);
        }
      }
      catch (\Throwable $e) {
        \Drupal::logger('media_album_av')->error('Error generating @style derivative for video thumbnail @uri: @message', [
          '@style' => $style_id,
          '@uri' => $file->getFileUri(),
          '@message' => $e->getMessage(),
        ]);
      }
    }
  }

  /**
   * Batch finished callback.
   *
   * Stocke le rapport d'exécution en tempstore (consommé puis effacé
   * par la page dashboard) et retourne une redirection vers le
   * dashboard. Le RedirectResponse doit être RETOURNÉ au core
   * (_batch_finished() l'utilise) : l'envoyer via send() ici est sans
   * effet sous batch AJAX et faisait retomber sur la page du
   * formulaire, d'où le détour par le menu pour revenir au dashboard.
   */
  public function batchFinished(bool $success, array $results, array $operations, ?string $elapsed = NULL): RedirectResponse {
    if ($success) {
      \Drupal::messenger()->addStatus($this->t('Derivative regeneration completed successfully.'));
    }
    else {
      \Drupal::messenger()->addError($this->t('Derivative regeneration failed.'));
    }

    try {
      \Drupal::service('tempstore.private')->get('media_album_av')->set(
        'dashboard_batch_report',
        $this->buildRegenerateReport($success, $results, $elapsed)
      );
    }
    catch (\Throwable $e) {
      \Drupal::logger('media_album_av')->warning('Could not store batch report for dashboard: @error', ['@error' => $e->getMessage()]);
    }

    return new RedirectResponse(Url::fromRoute('media_album_av.dashboard')->toString());
  }

  /**
   * Construit le rapport d'exécution stocké pour la page dashboard.
   */
  protected function buildRegenerateReport(bool $success, array $results, ?string $elapsed = NULL): array {
    $raw = $results['regenerate_report'] ?? [];
    $totals = ['processed' => 0, 'generated' => 0, 'errors' => 0];
    $styles = [];
    foreach (($raw['styles'] ?? []) as $style_id => $style_stats) {
      try {
        $style = ImageStyle::load($style_id);
        $label = $style ? $style->label() : (string) $style_id;
      }
      catch (\Throwable $e) {
        $label = (string) $style_id;
      }
      $styles[$style_id] = [
        'label' => $label,
        'processed' => (int) ($style_stats['processed'] ?? 0),
        'generated' => (int) ($style_stats['generated'] ?? 0),
        'errors' => (int) ($style_stats['errors'] ?? 0),
        'failed_files' => array_values(array_filter((array) ($style_stats['failed_files'] ?? []), 'is_string')),
      ];
      foreach ($totals as $key => $value) {
        $totals[$key] += $styles[$style_id][$key];
      }
    }

    $video = $raw['video_thumbnails'] ?? [];
    $video_thumbnails = [
      'processed' => (int) ($video['processed'] ?? 0),
      'generated' => (int) ($video['generated'] ?? 0),
      'errors' => (int) ($video['errors'] ?? 0),
    ];
    foreach ($totals as $key => $value) {
      $totals[$key] += $video_thumbnails[$key];
    }

    $collection = $raw['collection'] ?? [];

    return [
      'type' => 'regenerate_derivatives',
      'success' => $success,
      'created' => time(),
      'elapsed' => $elapsed,
      'collection' => [
        'albums' => (int) ($collection['albums'] ?? 0),
        'photos' => (int) ($collection['photos'] ?? 0),
        'videos' => (int) ($collection['videos'] ?? 0),
      ],
      'styles' => $styles,
      'video_thumbnails' => $video_thumbnails,
      'totals' => $totals,
    ];
  }
}
