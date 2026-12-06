<?php

namespace Drupal\media_album_av\Form;

use Drupal\Core\Url;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\media_album_av\Service\AlbumConfigService;
use Drupal\views\Views;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Form for creating a new media album with taxonomies and node.
 */
class CreateAlbumForm extends FormBase {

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
   * The renderer service.
   *
   * @var \Drupal\Core\Render\RendererInterface
   */
  protected RendererInterface $renderer;

  /**
   * The album config service.
   *
   * @var \Drupal\media_album_av\Service\AlbumConfigService
   */
  protected AlbumConfigService $albumConfig;

  /**
   * Constructs a CreateAlbumForm object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entity_field_manager
   *   The entity field manager.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   The renderer service.
   * @param \Drupal\media_album_av\Service\AlbumConfigService $album_config
   *   The album config service.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    EntityFieldManagerInterface $entity_field_manager,
    RendererInterface $renderer,
    AlbumConfigService $album_config,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->entityFieldManager = $entity_field_manager;
    $this->renderer = $renderer;
    $this->albumConfig = $album_config;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('entity_field.manager'),
      $container->get('renderer'),
      $container->get('media_album_av.album_config'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'media_album_av_create_album_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['#tree'] = TRUE;
    $form['#attributes']['id'] = 'media-album-av-create-album-form';
    $form['#attributes']['class'][] = 'media-album-av-create-form';

    // Attach libraries.
    $form['#attached']['library'][] = 'media_album_av/album-forms';

    // ==========================================
    // 1. ALBUM BASIC INFO
    // ==========================================
    $form['album_info'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Album Information'),
      '#collapsible' => FALSE,
    ];

    $form['album_info']['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Album Title'),
      '#required' => TRUE,
      '#maxlength' => 255,
      '#description' => $this->t('Enter the name of the album.'),
    ];

    $form['album_info']['date'] = [
      '#type' => 'date',
      '#title' => $this->t('Album Date'),
      '#required' => FALSE,
      '#description' => $this->t('Select the date for the album (without time).'),
    ];

    $content_type = $this->albumConfig->getAlbumContentType();
    $grouping_config_field = $this->getGroupingConfigField();
    $grouping_defaults = $this->getGroupingDefaultsFromContentType($content_type, $grouping_config_field);

    $caption_fields = $this->getAlbumTextFields($content_type);
    $default_caption_field = $grouping_defaults['caption_field'] ?: $this->albumConfig->getCaptionField();
    // Default may be stored as plain field_name (legacy); find matching key.
    $default_caption_key = isset($caption_fields[$default_caption_field]) ? $default_caption_field : '';
    if (empty($default_caption_key)) {
      foreach (array_keys($caption_fields) as $key) {
        if (substr($key, strpos($key, '|') + 1) === $default_caption_field) {
          $default_caption_key = $key;
          break;
        }
      }
    }

    $form['album_info']['caption_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Cover caption field'),
      '#options' => ['' => $this->t('- None -')] + $caption_fields,
      '#default_value' => $default_caption_key,
      '#required' => FALSE,
      '#description' => $this->t('Select the node field used as caption for the cover image only.'),
    ];

    $media_caption_fields = $this->getMediaCaptionFields($content_type);
    $default_media_caption = $grouping_defaults['media_caption_field'];
    $default_media_caption_key = isset($media_caption_fields[$default_media_caption]) ? $default_media_caption : '';
    if (empty($default_media_caption_key) && !empty($default_media_caption)) {
      foreach (array_keys($media_caption_fields) as $key) {
        if (substr($key, strpos($key, '|') + 1) === $default_media_caption) {
          $default_media_caption_key = $key;
          break;
        }
      }
    }

    $form['album_info']['media_caption_field'] = [
      '#type' => 'select',
      '#title' => $this->t('Media caption field'),
      '#options' => ['' => $this->t('- None -')] + $media_caption_fields,
      '#default_value' => $default_media_caption_key,
      '#required' => FALSE,
      '#description' => $this->t('Select the media field used as caption for album medias.'),
    ];

    $image_style_options = $this->getImageStyleOptions();
    $default_image_style = $grouping_defaults['image_style'] ?: 'media_album_av';
    if (!isset($image_style_options[$default_image_style])) {
      $default_image_style = '';
    }

    $form['album_info']['image_style'] = [
      '#type' => 'select',
      '#title' => $this->t('Image style (lightbox display)'),
      '#options' => ['' => $this->t('- None -')] + $image_style_options,
      '#default_value' => $default_image_style,
      '#required' => FALSE,
      '#description' => $this->t('Derivative used for the large image displayed in the lightbox when clicking a carousel thumbnail.'),
    ];

    $default_thumbnail_style = $grouping_defaults['thumbnail_style'] ?: 'medium';
    if (!isset($image_style_options[$default_thumbnail_style])) {
      $default_thumbnail_style = '';
    }

    $form['album_info']['thumbnail_style'] = [
      '#type' => 'select',
      '#title' => $this->t('Thumbnail style (carousel)'),
      '#options' => ['' => $this->t('- None -')] + $image_style_options,
      '#default_value' => $default_thumbnail_style,
      '#required' => FALSE,
      '#description' => $this->t('Derivative used for thumbnails in the album carousel/grid.'),
    ];

    // ==========================================
    // 1b. MEDIA STORAGE (per album)
    // ==========================================
    $form['media_storage'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Media Storage'),
      '#description' => $this->t('Choose where the media files and their generated derivatives are stored for this album. The defaults come from the module settings.'),
      '#collapsible' => FALSE,
    ];

    $storage_location_options = $this->getStorageLocationOptions();
    $default_storage_location = $this->albumConfig->getPreferredStorageLocation();
    if (!isset($storage_location_options[$default_storage_location])) {
      $default_storage_location = 'private';
    }

    $form['media_storage']['storage_location'] = [
      '#type' => 'select',
      '#title' => $this->t('Media storage location'),
      '#options' => $storage_location_options,
      '#default_value' => $default_storage_location,
      '#required' => FALSE,
      '#description' => $this->t('Where media files uploaded to this album are stored. "Album S3" (albumav://) requires the Media Album S3 module and is always served through Drupal, never through a direct S3 URL.'),
    ];

    $thumbnail_storage_options = $this->getThumbnailStorageOptions();
    $default_thumbnail_storage = $this->albumConfig->getPreferredThumbnailStorage();
    if (!isset($thumbnail_storage_options[$default_thumbnail_storage])) {
      $default_thumbnail_storage = 'local';
    }

    $form['media_storage']['thumbnail_storage'] = [
      '#type' => 'select',
      '#title' => $this->t('Derivatives storage'),
      '#options' => $thumbnail_storage_options,
      '#default_value' => $default_thumbnail_storage,
      '#required' => FALSE,
      '#description' => $this->t('Where generated thumbnails and image style derivatives for this album are stored.'),
    ];

    // ==========================================
    // 2. TAXONOMY REFERENCES - With integrated jsTree
    // ==========================================
    $form['taxonomy'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Event '),
      '#description' => $this->t('Select the event associated with this album. You can also manage the taxonomy terms directly from the tree (add, edit, delete, rearrange).'),
      '#collapsible' => FALSE,
    ];

    // Attach jsTree library.
    $form['#attached']['library'][] = 'media_album_av_common/jstree';
    $form['#attached']['library'][] = 'media_album_av/taxonomy-manager-inline';

    // Get configured vocabularies.
    $event_vocab = $this->albumConfig->getEventVocabulary();

    // Event Taxonomy - Single column container.
    $form['taxonomy']['trees'] = [
      '#type' => 'container',
      '#tree' => TRUE,
      '#attributes' => ['class' => ['taxonomy-inline-one-column']],
    ];

    // Event Taxonomy - Integrated jsTree.
    if ($event_vocab) {
      $form['taxonomy']['trees']['event'] = [
        '#type' => 'container',
        '#tree' => TRUE,
        '#attributes' => ['class' => ['form-group', 'taxonomy-inline-tree', 'taxonomy-column']],
      ];

      $form['taxonomy']['trees']['event']['title'] = [
        '#type' => 'markup',
        '#markup' => '<label>' . $this->t('Event') . '</label>',
      ];

      $form['taxonomy']['trees']['event']['tree'] = [
        '#type' => 'container',
        '#attributes' => [
          'id' => 'taxonomy-tree-event',
          'class' => ['taxonomy-inline-tree-container'],
          'data-vocabulary-id' => $event_vocab,
          'data-vocabulary-label' => 'Event',
        ],
      ];

      $form['taxonomy']['trees']['event']['selected'] = [
        '#type' => 'hidden',
        '#default_value' => '',
        '#attributes' => [
          'id' => 'event-selected',
          'class' => ['taxonomy-selected-value'],
          'data-vocabulary-id' => $event_vocab,
        ],
      ];
    }

    // ==========================================
    // 3. MEDIA DIRECTORY (STORE)
    // ==========================================
    $form['storage'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Preferred Media Directory'),
      '#description' => $this->t('Select the preferred media directory for this album. You can also manage the directories directly from the tree (add, edit, delete, rearrange).'),
      '#collapsible' => FALSE,
    ];

    // Attach jsTree library.
    $form['#attached']['library'][] = 'media_album_av_common/jstree';
    $form['#attached']['library'][] = 'media_album_av/taxonomy-manager-inline';

    $directory_vocab = $this->getDirectoryVocabulary();

    if ($directory_vocab) {
      $form['storage']['title'] = [
        '#type' => 'markup',
        '#markup' => '<label>' . $this->t('Select Directory') . '</label>',
      ];

      $form['storage']['tree'] = [
        '#type' => 'container',
        '#tree' => TRUE,
        '#attributes' => [
          'id' => 'storage-directory-tree',
          'class' => ['taxonomy-inline-tree-container', 'storage-tree-container'],
          'data-vocabulary-id' => $directory_vocab,
          'data-vocabulary-label' => 'Directory',
        ],
      ];

      $form['storage']['selected'] = [
        '#type' => 'hidden',
        '#default_value' => '',
        '#attributes' => [
          'id' => 'storage-directory-selected',
          'class' => ['storage-selected-value'],
          'data-vocabulary-id' => $directory_vocab,
        ],
      ];
    }
    else {
      $form['storage']['no_directories'] = [
        '#type' => 'markup',
        '#markup' => '<p>' . $this->t('No storage directories available.') . '</p>',
      ];
    }

    // ==========================================
    // 4. ACTIONS
    // ==========================================
    $form['actions'] = [
      '#type' => 'actions',
    ];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Create Album'),
      '#button_type' => 'primary',
    ];

    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute('media_album_av.settings'),
      '#attributes' => [
        'class' => ['button'],
      ],
    ];

    return $form;
  }

  /**
   * Get vocabulary terms organized hierarchically.
   *
   * @param string $vocabulary_id
   *   The vocabulary ID.
   *
   * @return array
   *   Array of terms with hierarchy.
   */
  private function getVocabularyTerms($vocabulary_id) {
    try {
      $terms = $this->entityTypeManager
        ->getStorage('taxonomy_term')
        ->loadByProperties(['vid' => $vocabulary_id]);

      return $terms;
    }
    catch (\Exception $e) {
      return [];
    }
  }

  /**
   * Format taxonomy terms for select element with hierarchy.
   *
   * @param array $terms
   *   Array of taxonomy terms.
   *
   * @return array
   *   Formatted options array.
   */
  private function formatTermsForSelect(array $terms) {
    $options = [];

    // Group by parent.
    $by_parent = [];
    foreach ($terms as $term) {
      $parent = $term->parent ? $term->parent->target_id : 0;
      if (!isset($by_parent[$parent])) {
        $by_parent[$parent] = [];
      }
      $by_parent[$parent][] = $term;
    }

    // Build hierarchy.
    $this->buildTermOptions($options, $by_parent, 0, '');

    return $options;
  }

  /**
   * Recursively build term options with indentation.
   *
   * @param array $options
   *   Options array to populate.
   * @param array $by_parent
   *   Terms grouped by parent.
   * @param int $parent_id
   *   Current parent ID.
   * @param string $prefix
   *   Prefix for indentation.
   */
  private function buildTermOptions(array &$options, array $by_parent, $parent_id = 0, $prefix = '') {
    if (isset($by_parent[$parent_id])) {
      foreach ($by_parent[$parent_id] as $term) {
        $options[$term->id()] = $prefix . $term->getName();
        $this->buildTermOptions($options, $by_parent, $term->id(), $prefix . '-- ');
      }
    }
  }

  /**
   * Get the directory vocabulary ID.
   *
   * @return string|null
   *   The vocabulary ID, or NULL if not configured.
   */
  private function getDirectoryVocabulary() {
    try {
      $config = $this->config('media_directories.settings');
      $directory_taxonomy = $config->get('directory_taxonomy');

      if (!$directory_taxonomy) {
        return NULL;
      }

      // Verify vocabulary exists.
      $vocabulary = $this->entityTypeManager
        ->getStorage('taxonomy_vocabulary')
        ->load($directory_taxonomy);

      if (!$vocabulary) {
        return NULL;
      }

      return $directory_taxonomy;
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $values = $form_state->getValues();

    try {
      // Get configured content type and vocabularies.
      $content_type = $this->albumConfig->getAlbumContentType();
      $event_vocab = $this->albumConfig->getEventVocabulary();
      $directory_vocab = $this->albumConfig->getPreferredMediaDirectoryVocabulary();

      // Get the selected taxonomy terms from hidden fields.
      $event_selected = NULL;
      $directory_selected = NULL;

      if ($event_vocab && isset($values['taxonomy']['trees']['event']['selected'])) {
        $event_selected = $values['taxonomy']['trees']['event']['selected'];
      }
      if (isset($values['storage']['selected'])) {
        $directory_selected = $values['storage']['selected'];
      }

      // Parse JSON if available, otherwise use old format (backward compatibility).
      $event_data = $this->parseHierarchyData($event_selected);
      $directory_data = $this->parseHierarchyData($directory_selected);

      $event_id = $event_data['selected_id'];
      $directory_selected = $directory_data['selected_id'];

      // Validate that we have selected terms if vocabularies are configured.
      if ($event_vocab && !$event_id) {
        $this->messenger()->addError(
          $this->t('Please select an Event from the taxonomy tree.')
        );
        return;
      }

      if (!$directory_selected) {
        $this->messenger()->addError(
          $this->t('Please select a storage directory.')
        );
        return;
      }
      // Apply hierarchy changes to taxonomy terms are made in the tree.
      // Build node field mapping.
      $node_data = [
        'type' => $content_type,
        'title' => $values['album_info']['title'],
        'status' => 1,
      ];

      // Add date if provided.
      if (!empty($values['album_info']['date'])) {
        $date_field = $this->albumConfig->getDateField();
        $node_data[$date_field] = [
          'value' => $values['album_info']['date'],
        ];
      }
      else {
        // Set to 0 if no date provided.
        $date_field = $this->albumConfig->getDateField();
        $node_data[$date_field] = 0;
      }

      // Add taxonomy references if configured.
      if ($event_vocab && $event_id) {
        $event_field = $this->albumConfig->getEventField();
        $node_data[$event_field] = [
          'target_id' => $event_id,
        ];
      }

      if ($directory_selected) {
        $directory_field = $this->albumConfig->getDirectoryField();
        $node_data[$directory_field] = [
          'target_id' => $directory_selected,
        ];
      }

      // Per-album storage policy. Empty or invalid values fall back to the
      // global defaults through the album storage resolver.
      $storage_location = $values['media_storage']['storage_location'] ?? '';
      $storage_field = $this->albumConfig->getStorageField();
      if (in_array($storage_location, array_keys($this->getStorageLocationOptions()), TRUE)
        && $this->nodeHasField($content_type, $storage_field)) {
        $node_data[$storage_field] = [
          'value' => $storage_location,
        ];
      }

      $thumbnail_storage = $values['media_storage']['thumbnail_storage'] ?? '';
      $thumbnail_storage_field = $this->albumConfig->getThumbnailStorageField();
      if (in_array($thumbnail_storage, array_keys($this->getThumbnailStorageOptions()), TRUE)
        && $this->nodeHasField($content_type, $thumbnail_storage_field)) {
        $node_data[$thumbnail_storage_field] = [
          'value' => $thumbnail_storage,
        ];
      }

      $grouping_config_field = $this->getGroupingConfigField();
      $grouping_config_values = [];
      if (!empty($values['album_info']['caption_field'])) {
        $grouping_config_values[] = [
          'value' => json_encode(['caption_field' => $values['album_info']['caption_field']]),
        ];
      }
      if (!empty($values['album_info']['media_caption_field'])) {
        $grouping_config_values[] = [
          'value' => json_encode(['media_caption_field' => $values['album_info']['media_caption_field']]),
        ];
      }
      if (array_key_exists('image_style', $values['album_info'])) {
        $grouping_config_values[] = [
          'value' => json_encode(['image_style' => $values['album_info']['image_style'] ?? '']),
        ];
      }
      if (array_key_exists('thumbnail_style', $values['album_info'])) {
        $grouping_config_values[] = [
          'value' => json_encode(['thumbnail_style' => $values['album_info']['thumbnail_style'] ?? '']),
        ];
      }
      if (!empty($grouping_config_values)) {
        $node_data[$grouping_config_field] = $grouping_config_values;
      }

      // Dedicated image style fields (visible in admin, validated).
      if (array_key_exists('image_style', $values['album_info']) && $values['album_info']['image_style'] !== '') {
        $node_data['field_mav_image_style'] = [
          'value' => $values['album_info']['image_style'],
        ];
      }
      if (array_key_exists('thumbnail_style', $values['album_info']) && $values['album_info']['thumbnail_style'] !== '') {
        $node_data['field_mav_thumbnail_style'] = [
          'value' => $values['album_info']['thumbnail_style'],
        ];
      }

      // Create the node.
      $node = $this->entityTypeManager->getStorage('node')->create($node_data);

      $node->save();

      $this->messenger()->addMessage(
        $this->t('Album "@title" has been created successfully.', [
          '@title' => $values['album_info']['title'],
        ])
      );

      $form_state->setRedirect('entity.node.canonical', [
        'node' => $node->id(),
      ]);
    }
    catch (\Exception $e) {
      $this->messenger()->addError(
        $this->t('Error creating album: @error', [
          '@error' => $e->getMessage(),
        ])
      );
    }
  }

  /**
   * Get text-compatible fields for the configured album content type.
   *
   * @param string $content_type
   *   The content type machine name.
   *
   * @return array
   *   A list of eligible fields keyed by machine name.
   */
  private function getAlbumTextFields(string $content_type): array {
    $field_options = [];
    $field_definitions = $this->entityFieldManager
      ->getFieldDefinitions('node', $content_type);

    foreach ($field_definitions as $field_name => $field_def) {
      $field_type = $field_def->getType();
      $is_text = in_array($field_type, ['string', 'string_long', 'text', 'text_long', 'text_with_summary']);
      $is_date = in_array($field_type, ['datetime', 'daterange', 'timestamp', 'created', 'changed']);
      $is_taxo = $field_type === 'entity_reference' && $field_def->getSetting('target_type') === 'taxonomy_term';
      if ($is_text || $is_date || $is_taxo) {
        $field_options[$field_type . '|' . $field_name] = $field_def->getLabel() ?: $field_name;
      }
    }

    return $field_options;
  }

  /**
   * Get text/date/taxonomy fields available on accepted media bundles.
   *
   * @param string $content_type
   *   The album content type.
   *
   * @return array
   *   Eligible media caption fields keyed by "type|field_name".
   */
  private function getMediaCaptionFields(string $content_type): array {
    $options = [];
    $node_fields = $this->entityFieldManager->getFieldDefinitions('node', $content_type);
    $media_bundles = [];

    foreach ($node_fields as $field_def) {
      if (($field_def->getType() === 'entity_reference' || $field_def->getType() === 'media_album_media_reference')
        && $field_def->getSetting('target_type') === 'media') {
        $handler_settings = $field_def->getSetting('handler_settings') ?? [];
        foreach (($handler_settings['target_bundles'] ?? []) as $bundle) {
          $media_bundles[$bundle] = $bundle;
        }
      }
    }

    foreach (array_keys($media_bundles) as $media_bundle) {
      $media_fields = $this->entityFieldManager->getFieldDefinitions('media', $media_bundle);
      foreach ($media_fields as $field_name => $field_def) {
        $field_type = $field_def->getType();
        $is_text = in_array($field_type, ['string', 'string_long', 'text', 'text_long', 'text_with_summary']);
        $is_date = in_array($field_type, ['datetime', 'daterange', 'timestamp', 'created', 'changed']);
        $is_taxo = $field_type === 'entity_reference' && $field_def->getSetting('target_type') === 'taxonomy_term';
        if ($is_text || $is_date || $is_taxo) {
          $key = $field_type . '|' . $field_name;
          if (!isset($options[$key])) {
            $options[$key] = $field_def->getLabel() ?: $field_name;
          }
        }
      }
    }

    return $options;
  }

  /**
   * Get available image style options.
   *
   * @return array
   *   Image style options keyed by style ID.
   */
  private function getImageStyleOptions(): array {
    $options = [];
    $styles = $this->entityTypeManager->getStorage('image_style')->loadMultiple();
    foreach ($styles as $style) {
      $options[$style->id()] = $style->label();
    }
    return $options;
  }

  /**
   * Get default image style IDs from the fancybox gallery view configuration.
   *
   * @return array
   *   Array with 'image_style' and 'thumbnail_style' keys.
   */
  protected function getDefaultStylesFromView(): array {
    $defaults = ['image_style' => 'media_album_av', 'thumbnail_style' => 'medium'];
    $view = Views::getView('media_album_av');
    if (!$view) {
      return $defaults;
    }
    $view->setDisplay('media_album_av');
    $style_options = $view->display_handler->getOption('style');
    $options = $style_options['options']['image'] ?? [];
    if (isset($options['image_full_style']) && $options['image_full_style']) {
      $defaults['image_style'] = $options['image_full_style'];
    }
    if (isset($options['image_thumbnail_style']) && $options['image_thumbnail_style']) {
      $defaults['thumbnail_style'] = $options['image_thumbnail_style'];
    }
    return $defaults;
  }

  /**
   * Get the available media storage location options.
   *
   * "Album S3" (albumav://) is only offered when the Media Album S3 module is
   * enabled, because the stream wrapper is provided by that module.
   *
   * @return array
   *   Storage scheme options keyed by scheme.
   */
  private function getStorageLocationOptions(): array {
    $options = [
      'public' => $this->t('Public files (public://)'),
      'private' => $this->t('Private files (private://)'),
    ];

    if (\Drupal::moduleHandler()->moduleExists('media_album_s3')) {
      $options['albumav'] = $this->t('Album S3 (albumav://)');
    }

    return $options;
  }

  /**
   * Get the available derivative storage options.
   *
   * "S3 albumav" is only offered when the Media Album S3 module is enabled.
   *
   * @return array
   *   Derivative storage options keyed by mode ("local" or "s3").
   */
  private function getThumbnailStorageOptions(): array {
    $options = [
      'local' => $this->t('Local private files (private://albumav_thumbnails)'),
    ];

    if (\Drupal::moduleHandler()->moduleExists('media_album_s3')) {
      $options['s3'] = $this->t('S3 albumav (albumav://thumbnails)');
    }

    return $options;
  }

  /**
   * Checks whether a node bundle has a given field.
   *
   * @param string $content_type
   *   The node content type machine name.
   * @param string $field_name
   *   The field machine name.
   *
   * @return bool
   *   TRUE when the field exists on the bundle.
   */
  private function nodeHasField(string $content_type, string $field_name): bool {
    if ($field_name === '') {
      return FALSE;
    }

    $field_definitions = $this->entityFieldManager->getFieldDefinitions('node', $content_type);
    return isset($field_definitions[$field_name]);
  }

  /**
   * Resolve grouping configuration field name from settings.
   *
   * @return string
   *   Grouping configuration field machine name.
   */
  private function getGroupingConfigField(): string {
    return $this->config('media_album_av.settings')->get('grouping_config_field')
      ?? 'field_media_album_av_grouping';
  }

  /**
   * Read default grouping options from the node content type field defaults,
   * falling back to the fancybox gallery view configuration.
   *
   * @param string $content_type
   *   Content type machine name.
   * @param string $grouping_field
   *   Grouping config field machine name.
   *
   * @return array
   *   Defaults for caption and style keys.
   */
  private function getGroupingDefaultsFromContentType(string $content_type, string $grouping_field): array {
    $defaults = [
      'caption_field' => '',
      'media_caption_field' => '',
      'image_style' => '',
      'thumbnail_style' => '',
    ];

    // First, get view-level defaults as base fallback.
    $view_defaults = $this->getDefaultStylesFromView();
    $defaults['image_style'] = $view_defaults['image_style'];
    $defaults['thumbnail_style'] = $view_defaults['thumbnail_style'];

    $field_definitions = $this->entityFieldManager->getFieldDefinitions('node', $content_type);
    if (empty($field_definitions[$grouping_field])) {
      return $defaults;
    }

    try {
      $default_values = $field_definitions[$grouping_field]->getDefaultValueLiteral();
      foreach ($default_values as $item) {
        $value = $item['value'] ?? '';
        if (empty($value)) {
          continue;
        }
        $decoded = json_decode($value, TRUE);
        if (!is_array($decoded)) {
          continue;
        }
        foreach (array_keys($defaults) as $key) {
          if (array_key_exists($key, $decoded) && $decoded[$key] !== '') {
            $defaults[$key] = (string) $decoded[$key];
          }
        }
      }
    }
    catch (\Exception $e) {
      // Keep view defaults when field default values are not readable.
    }

    return $defaults;
  }

  /**
   * Parse hierarchy data from JSON or return ID only.
   *
   * @param string $data
   *   The hidden field value (JSON or simple ID).
   *
   * @return array
   *   Array with 'selected_id' and 'hierarchy' keys.
   */
  private function parseHierarchyData($data) {
    if (empty($data)) {
      return ['selected_id' => NULL, 'hierarchy' => []];
    }

    // Try to parse as JSON.
    $decoded = json_decode($data, TRUE);
    if ($decoded && isset($decoded['selected_id'])) {
      return [
        'selected_id' => $decoded['selected_id'],
        'hierarchy' => $decoded['hierarchy'] ?? [],
      ];
    }

    // Fall back to simple numeric ID.
    return [
      'selected_id' => is_numeric($data) ? (int) $data : NULL,
      'hierarchy' => [],
    ];
  }

  /**
   * Apply hierarchy changes to taxonomy terms.
   *
   * @param array $hierarchy
   *   Array of term objects with id, parent_id, and weight.
   *
   * @throws \Exception
   */
  private function applyTaxonomyHierarchy(array $hierarchy) {
    $termStorage = $this->entityTypeManager->getStorage('taxonomy_term');

    foreach ($hierarchy as $item) {
      if (empty($item['id'])) {
        continue;
      }

      try {
        $term = $termStorage->load($item['id']);
        if (!$term) {
          continue;
        }

        $parent_id = $item['parent_id'] ?? 0;
        $weight = $item['weight'] ?? 0;

        // Only update if parent or weight has changed.
        $currentParent = $term->getParentTarget();
        $currentParentId = $currentParent ? $currentParent->id() : 0;
        $currentWeight = (int) $term->getWeight();

        $parentChanged = $currentParentId !== $parent_id;
        $weightChanged = $currentWeight !== $weight;

        if ($parentChanged) {
          $term->setParent($parent_id);
        }

        if ($weightChanged) {
          $term->set('weight', $weight);
        }

        if ($parentChanged || $weightChanged) {
          $term->save();
        }
      }
      catch (\Exception $e) {
        // Log but don't fail the whole operation.
        $this->getLogger('media_album_av')->error(
          'Error updating taxonomy term parent: @error',
          ['@error' => $e->getMessage()]
        );
      }
    }
  }

}
