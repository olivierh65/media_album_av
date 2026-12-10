<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\FileInterface;
use Drupal\image\Entity\ImageStyle;
use Drupal\media\MediaInterface;
use Drupal\media_album_s3\Service\DerivativeGenerator;
use Drupal\node\NodeInterface;

/**
 * Maintenance service for media album image derivatives.
 */
class MediaAlbumAvDerivativesMaintenance {

  /**
   * Entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The shared derivative generator.
   *
   * @var \Drupal\media_album_s3\Service\DerivativeGenerator|null
   */
  protected ?DerivativeGenerator $derivativeGenerator;

  /**
   * Constructs the derivatives maintenance service.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   Entity type manager.
   * @param \Drupal\media_album_s3\Service\DerivativeGenerator|null $derivative_generator
   *   The shared derivative generator, when the media_album_s3
   *   module is available.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, ?DerivativeGenerator $derivative_generator = NULL) {
    $this->entityTypeManager = $entity_type_manager;
    $this->derivativeGenerator = $derivative_generator;
  }

  /**
   * Generate or regenerate derivatives for all album images.
   *
   * @param bool $force_regenerate
   *   TRUE to flush existing derivatives before regeneration.
   *
   * @return array
   *   Execution statistics.
   */
  public function regenerateAll(bool $force_regenerate = FALSE): array {
    $stats = [
      'albums_scanned' => 0,
      'medias_scanned' => 0,
      'images_processed' => 0,
      'styles_count' => 0,
      'derivatives_generated' => 0,
      'errors' => 0,
    ];

    $styles = $this->entityTypeManager->getStorage('image_style')->loadMultiple();
    if (empty($styles)) {
      return $stats;
    }
    $stats['styles_count'] = count($styles);

    $nids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->condition('type', 'media_album_av')
      ->accessCheck(FALSE)
      ->execute();

    if (empty($nids)) {
      return $stats;
    }

    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($nids);
    $stats['albums_scanned'] = count($nodes);

    $media_ids = [];
    $media_album_ids = [];
    foreach ($nodes as $node) {
      if (!$node instanceof NodeInterface) {
        continue;
      }
      if (!$node->hasField('field_media_album_av_media')) {
        continue;
      }
      foreach ($node->get('field_media_album_av_media')->getValue() as $item) {
        $mid = (int) ($item['target_id'] ?? 0);
        if ($mid > 0) {
          $media_ids[$mid] = $mid;
          $media_album_ids[$mid][] = (int) $node->id();
        }
      }
    }

    if (empty($media_ids)) {
      return $stats;
    }

    $medias = $this->entityTypeManager->getStorage('media')->loadMultiple($media_ids);
    $stats['medias_scanned'] = count($medias);

    foreach ($medias as $media) {
      if (!$media instanceof MediaInterface) {
        continue;
      }

      if ($media->getSource()->getPluginId() !== 'image') {
        continue;
      }

      $source_config = $media->getSource()->getConfiguration();
      $source_field = $source_config['source_field'] ?? NULL;
      if (!$source_field || !$media->hasField($source_field) || $media->get($source_field)->isEmpty()) {
        continue;
      }

      /** @var \Drupal\Core\Field\EntityReferenceFieldItemInterface $item */
      $item = $media->get($source_field)->first();
      $file = $item ? $item->entity : NULL;
      if (!$file instanceof FileInterface) {
        continue;
      }

      $stats['images_processed']++;
      $uri = $file->getFileUri();

      foreach ($styles as $style) {
        if (!$style instanceof ImageStyle) {
          continue;
        }
        try {
          if ($force_regenerate) {
            $style->flush($uri);
          }

          $derivative_uri = \Drupal::hasService('media_album_av_common.derivative_placement')
            ? \Drupal::service('media_album_av_common.derivative_placement')->getDerivativeUri(
              $style,
              $uri,
              $this->resolveThumbnailAlbumId((int) $media->id(), $media_album_ids)
            )
            : $style->buildUri($uri);

          $created = $this->derivativeGenerator
            ? $this->derivativeGenerator->generate($style, $uri, $derivative_uri)
            : $style->createDerivative($uri, $derivative_uri);

          if ($created) {
            $stats['derivatives_generated']++;
          }
        }
        catch (\Throwable $e) {
          $stats['errors']++;
          \Drupal::logger('media_album_av')->warning(
            'Derivative generation failed for media @mid on style @style: @message',
            [
              '@mid' => $media->id(),
              '@style' => $style->id(),
              '@message' => $e->getMessage(),
            ]
          );
        }
      }
    }

    return $stats;
  }

  /**
   * Returns an album id whose thumbnail policy can be applied to a media.
   *
   * A media can be referenced by several albums. When all of them agree on
   * the thumbnail storage, that value is used. Otherwise NULL is returned so
   * the global/source-based behavior applies, avoiding a non-deterministic
   * derivative location for shared media.
   *
   * @param int $mid
   *   The media id.
   * @param array $media_album_ids
   *   Map of media id => list of album node ids.
   *
   * @return int|null
   *   An album id, or NULL.
   */
  protected function resolveThumbnailAlbumId(int $mid, array $media_album_ids): ?int {
    $nids = $media_album_ids[$mid] ?? [];
    if (empty($nids) || !\Drupal::hasService('media_album_av_common.album_storage_resolver')) {
      return NULL;
    }

    $resolver = \Drupal::service('media_album_av_common.album_storage_resolver');
    $modes = [];
    foreach ($nids as $nid) {
      $modes[$resolver->resolve($nid)['thumbnail_storage']] = TRUE;
    }

    return count($modes) === 1 ? (int) reset($nids) : NULL;
  }

}
