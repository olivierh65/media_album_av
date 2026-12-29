<?php

declare(strict_types=1);

namespace Drupal\media_album_av\Plugin\Field\FieldFormatter;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\Plugin\Field\FieldFormatter\EntityReferenceFormatterBase;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Render\Markup;
use Drupal\file\FileInterface;
use Drupal\image\ImageStyleInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Displays album media like the media browser preview, read-only.
 *
 * Mirrors the selected-items preview grid of the Media Directories Browser
 * widget (thumbnail + media name) without the browser, edit or remove
 * controls, or sorting.
 *
 * @FieldFormatter(
 *   id = "media_album_media_browser_readonly",
 *   label = @Translation("Media Album Media Browser (read-only)"),
 *   description = @Translation("Displays selected media like the album media browser preview, without edit controls."),
 *   field_types = {
 *     "media_album_media_reference"
 *   }
 * )
 */
class MediaAlbumMediaBrowserReadonlyFormatter extends EntityReferenceFormatterBase implements ContainerFactoryPluginInterface {

  public function __construct(
    $plugin_id,
    $plugin_definition,
    FieldDefinitionInterface $field_definition,
    array $settings,
    $label,
    $view_mode,
    array $third_party_settings,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected ImageFactory $imageFactory,
  ) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $label, $view_mode, $third_party_settings);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $plugin_id,
      $plugin_definition,
      $configuration['field_definition'],
      $configuration['settings'],
      $configuration['label'],
      $configuration['view_mode'],
      $configuration['third_party_settings'],
      $container->get('entity_type.manager'),
      $container->get('file_url_generator'),
      $container->get('image.factory'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode) {
    $image_style = $this->entityTypeManager->getStorage('image_style')->load('media_library');
    $supported_extensions = $this->imageFactory->getSupportedExtensions();
    $placeholder_url = base_path('core/misc/icons/55565b/media.svg');
    $preview_items = [];
    $cache_tags = [];
    if ($image_style instanceof ImageStyleInterface) {
      $cache_tags = $image_style->getCacheTags();
    }

    foreach ($this->getEntitiesToView($items, $langcode) as $delta => $entity) {
      $name = (string) $entity->label();
      $thumbnail_url = NULL;
      $placeholder = TRUE;

      if ($entity instanceof ContentEntityInterface && $entity->hasField('thumbnail')) {
        $thumbnail = $entity->get('thumbnail')->entity;
        if ($thumbnail instanceof FileInterface) {
          $uri = $thumbnail->getFileUri();
          $extension = strtolower(pathinfo($uri, PATHINFO_EXTENSION));
          $thumbnail_url = $image_style instanceof ImageStyleInterface && in_array($extension, $supported_extensions, TRUE)
            ? $image_style->buildUrl($uri)
            : $this->fileUrlGenerator->generateString($uri);
          $placeholder = FALSE;
          $cache_tags = array_merge($cache_tags, $thumbnail->getCacheTags());
        }
      }

      $image_classes = ['media-directories-browser-widget__preview-img'];
      if ($placeholder) {
        $image_classes[] = 'media-directories-browser-widget__preview-img--placeholder';
      }

      $preview_items[$delta] = [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => [
          'class' => ['media-directories-browser-widget__preview-item'],
          'data-mid' => (string) $entity->id(),
        ],
        'image' => [
          '#type' => 'html_tag',
          '#tag' => 'img',
          '#attributes' => [
            'src' => $thumbnail_url ?? $placeholder_url,
            'alt' => $name,
            'class' => $image_classes,
          ],
        ],
        'name' => [
          '#type' => 'html_tag',
          '#tag' => 'span',
          '#attributes' => [
            'class' => ['media-directories-browser-widget__preview-name'],
          ],
          '#value' => Markup::create(Html::escape($name)),
        ],
      ];
      $cache_tags = array_merge($cache_tags, $entity->getCacheTags());
    }

    if ($preview_items === []) {
      return [];
    }

    return [
      [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => [
          'class' => [
            'media-directories-browser-widget__preview',
            'media-album-av-readonly',
          ],
        ],
        'items' => $preview_items,
        '#attached' => [
          'library' => ['media_album_av/readonly-media-browser'],
        ],
        '#cache' => [
          'tags' => array_values(array_unique($cache_tags)),
        ],
      ],
    ];
  }

}
