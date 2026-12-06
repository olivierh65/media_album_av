<?php

namespace Drupal\media_album_av\Form;

  use Drupal\Core\Batch\BatchBuilder;
  use Drupal\Core\Entity\EntityTypeManagerInterface;
  use Drupal\Core\File\FileSystemInterface;
  use Drupal\Core\Form\FormBase;
  use Drupal\Core\Form\FormStateInterface;
  use Drupal\image\Entity\ImageStyle;
  use Drupal\image\ImageStyleInterface;
  use Drupal\media_album_s3\Service\ThumbnailStorage;
  use Drupal\Core\Image\ImageFactory;
  use Drupal\Core\File\FileUrlGeneratorInterface;
  use Drupal\Core\StreamWrapper\StreamWrapperManager;
  use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
  use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
  use Symfony\Component\DependencyInjection\ContainerInterface;
  use Drupal\Core\Entity\EntityTypeManagerInterface as EntityTypeManagerInterfaceAlias;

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
   * The thumbnail storage service.
   *
   * @var \Drupal\media_album_s3\Service\ThumbnailStorage
   */
  protected $thumbnailStorage;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The image factory.
   *
   * @var \Drupal\Core\Image\ImageFactory
   */
  protected $imageFactory;

  /**
   * The file URL generator.
   *
   * @var \Drupal\Core\File\FileUrlGeneratorInterface
   */
  protected $fileUrlGenerator;

  /**
   * The stream wrapper manager.
   *
   * @var \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface
   */
  protected $streamWrapperManager;

  /**
   * Constructs a MediaAlbumAvRegenerateDerivativesForm object.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    ThumbnailStorage $thumbnail_storage,
    FileSystemInterface $file_system,
    ImageFactory $image_factory,
    FileUrlGeneratorInterface $file_url_generator,
    StreamWrapperManagerInterface $stream_wrapper_manager,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->thumbnailStorage = $thumbnail_storage;
    $this->fileSystem = $file_system;
    $this->imageFactory = $image_factory;
    $this->fileUrlGenerator = $file_url_generator;
    $this->streamWrapperManager = $stream_wrapper_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('media_album_s3.thumbnail_storage'),
      $container->get('file_system'),
      $container->get('image.factory'),
      $container->get('file_url_generator'),
      $container->get('stream_wrapper_manager'),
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

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('This form regenerates image style derivatives for all media in all albums. This is useful when you have changed image styles or when derivatives are missing/corrupted.') . '</p>',
    ];

    // Get available image styles.
    $image_styles = ImageStyle::loadMultiple();
    $style_options = [];
    foreach ($image_styles as $style) {
      $style_options[$style->id()] = $style->label() . ' (' . $style->id() . ')';
    }

    $form['styles'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Image styles to regenerate'),
      '#description' => $this->t('Select the image styles to regenerate. Leave empty to regenerate all styles.'),
      '#options' => $style_options,
      '#default_value' => [],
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

    // Build batch operations.
    $operations = [];

    // We'll process in batches. First, get all media files in albums.
    $operations[] = [$this, 'collectMediaFilesBatch'];
    foreach ($style_ids as $style_id) {
      $style = ImageStyle::load($style_id);
      if ($style) {
        $operations[] = [$this, 'regenerateStyleDerivativesBatch', [$style_id, $force, $limit]];
      }
    }
    $operations[] = [$this, 'finishBatch'];

    $batch = (new BatchBuilder())
      ->setTitle($this->t('Regenerating image derivatives'))
      ->setInitMessage($this->t('Starting...'))
      ->setProgressMessage($this->t('Processed @current out of @total.'))
      ->setErrorMessage($this->t('An error occurred.'))
      ->setFinishCallback([$this, 'batchFinished']);

    // First operation: collect media files.
    $batch->addOperation([$this, 'collectMediaFilesBatch'], []);

    // Operations for each style.
    foreach ($style_ids as $style_id) {
      $style = ImageStyle::load($style_id);
      if ($style) {
        $batch->addOperation([$this, 'regenerateStyleDerivativesBatch'], [$style_id, $force, $limit]);
      }
    }

    // Finish operation.
    $batch->addOperation([$this, 'finishBatch'], []);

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
    }

    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', 'media_album_av')
      ->condition('status', 1)
      ->accessCheck(FALSE);

    if (!isset($context['sandbox']['albums'])) {
      $nids = $query->execute();
      $context['sandbox']['albums'] = $nids;
      $context['sandbox']['max'] = count($nids);
    }

    $limit = 50;
    $albums = array_slice($context['sandbox']['albums'], $context['sandbox']['progress'], $limit);
    $media_files = &$context['sandbox']['media_files'];

    foreach ($albums as $nid) {
      $album = $this->entityTypeManager->getStorage('node')->load($nid);
      if (!$album) continue;

      if ($album->hasField('field_media_album_av_media') && !$album->get('field_media_album_av_media')->isEmpty()) {
        foreach ($album->get('field_media_album_av_media') as $item) {
          $media = $item->entity;
          if ($media && $media->hasField('field_media_album_av_photo')) {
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
        }
      }
    }

    $context['sandbox']['progress'] += count($albums);
    $context['sandbox']['current'] = $context['sandbox']['progress'];

    if ($context['sandbox']['progress'] >= $context['sandbox']['max']) {
      $context['finished'] = 1;
      // Transmet la liste aux opérations suivantes via results (le sandbox
      // est vidé entre chaque opération batch).
      $context['results']['media_files'] = array_values($context['sandbox']['media_files']);
      \Drupal::messenger()->addStatus($this->t('Collected @count media files from albums.', ['@count' => count($context['sandbox']['media_files'])]));
    }
    else {
      $context['finished'] = $context['sandbox']['progress'] / $context['sandbox']['max'];
    }
  }

  /**
   * Batch operation: regenerate derivatives for a specific style.
   */
  public function regenerateStyleDerivativesBatch(string $style_id, bool $force, int $limit, array &$context): void {
    // La liste des médias vient de l'opération précédente via results
    // (le sandbox est vidé entre chaque opération batch).
    $media_files = $context['results']['media_files'] ?? [];
    if (empty($context['sandbox'])) {
      $context['sandbox']['progress'] = 0;
      $context['sandbox']['current'] = 0;
      $context['sandbox']['max'] = count($media_files);
      $context['sandbox']['style_id'] = $style_id;
      $context['sandbox']['force'] = $force;
      $context['sandbox']['limit'] = $limit;
      $context['sandbox']['processed'] = 0;
      $context['sandbox']['errors'] = 0;
      $context['sandbox']['generated'] = 0;
    }

    $style = ImageStyle::load($style_id);
    if (!$style) {
      $context['finished'] = 1;
      return;
    }

    $total = count($media_files);
    $context['sandbox']['max'] = $total;

    $processed = 0;
    $start = $context['sandbox']['progress'];
    $end = min($start + $limit, $total);

    $keys = array_keys($media_files);
    for ($i = $start; $i < $end; $i++) {
      $key = $keys[$i];
      $media_file = $media_files[$key];

      try {
        $source_uri = $media_file['uri'];
        $fid = $media_file['fid'];
        $album_id = $media_file['album_id'] ?? NULL;

        // Résolution album par album : le stockage (local vs S3) dépend
        // de l'album propriétaire du fichier.
        $derivative_uri = $this->thumbnailStorage->getDerivativeUri($style, $source_uri, $album_id);

        if ($force) {
          // Delete existing derivative if it exists.
          if (file_exists($derivative_uri)) {
            @unlink($derivative_uri);
          }
        }

        // Check if derivative exists.
        if (!file_exists($derivative_uri)) {
          // Generate derivative.
          $image = $this->imageFactory->get($source_uri);
          if ($image->isValid()) {
            foreach ($style->getEffects() as $effect) {
              $effect->applyEffect($image);
            }
            if ($image->save($derivative_uri)) {
              $context['sandbox']['generated']++;
            }
          }
        }
        else {
          $context['sandbox']['generated']++;
        }

        $context['sandbox']['processed']++;
      }
      catch (\Throwable $e) {
        $context['sandbox']['errors']++;
        \Drupal::logger('media_album_av')->error('Error regenerating derivative for @style (FID @fid): @message', [
          '@style' => $style_id,
          '@fid' => $media_file['fid'] ?? 'unknown',
          '@message' => $e->getMessage(),
        ]);
      }
    }

    $context['sandbox']['progress'] = $end;
    $context['sandbox']['current'] = $context['sandbox']['processed'];

    if ($context['sandbox']['progress'] >= $total) {
      $context['finished'] = 1;
      \Drupal::messenger()->addStatus($this->t('Style @style: processed @processed, generated @generated, errors @errors', [
        '@style' => $style_id,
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
   * Batch operation: finish.
   */
  public function finishBatch(array &$context): void {
    // Nothing to do, just finish.
    $context['finished'] = 1;
  }

  /**
   * Batch finished callback.
   */
  public function batchFinished(bool $success, array $results, array $operations): void {
    if ($success) {
      \Drupal::messenger()->addStatus($this->t('Derivative regeneration completed successfully.'));
    }
    else {
      \Drupal::messenger()->addError($this->t('Derivative regeneration failed.'));
    }
  }

}