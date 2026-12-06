<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;

/**
 * Service to check media album integrity and details.
 */
class MediaAlbumAvChecker {

  protected EntityTypeManagerInterface $entityTypeManager;
  protected FileSystemInterface $fileSystem;
  protected MediaAlbumAvFileInspector $fileInspector;

  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    FileSystemInterface $fileSystem,
    MediaAlbumAvFileInspector $file_inspector
  ) {
    $this->entityTypeManager = $entityTypeManager;
    $this->fileSystem = $fileSystem;
    $this->fileInspector = $file_inspector;
  }

  /**
   * Get all albums with their media references details.
   *
   * @return array
   *   Array of albums with detailed media information.
   */
  public function getAlbumsDetails() {
    $albums = [];

    // Load all album nodes.
    $query = $this->entityTypeManager->getStorage('node')
      ->getQuery()
      ->condition('type', 'media_album_av')
      ->accessCheck(FALSE);

    $nids = $query->execute();

    foreach ($nids as $nid) {
      $node = Node::load($nid);
      if (!$node || !$node->hasField('field_media_album_av_media')) {
        continue;
      }

      $field_items = $node->get('field_media_album_av_media');
      if ($field_items->isEmpty()) {
        continue;
      }

      $media_details = [];
      $delta = 0;

      foreach ($field_items as $field_item) {
        $media_id = $field_item->target_id;
        $media = Media::load($media_id);

        $media_info = [
          'delta' => $delta,
          'media_id' => $media_id,
          'media_name' => $media ? $media->label() : $this->t('Unknown (ID: @id)', ['@id' => $media_id]),
          'media_status' => $media ? ($media->isPublished() ? 'Published' : 'Unpublished') : 'Missing',
          'media_exists' => $media ? TRUE : FALSE,
          'media_path' => $media ? $this->fileInspector->getMediaPath($media) : '',
          'files' => [],
        ];

        // Get file information if media exists.
        if ($media) {
          $media_info['files'] = $this->fileInspector->getSourceFiles($media);
        }

        $media_details[] = $media_info;
        $delta++;
      }

      $albums[$nid] = [
        'title' => $node->label(),
        'nid' => $nid,
        'media_count' => count($media_details),
        'media' => $media_details,
      ];
    }

    return $albums;
  }

  /**
   * Get details for a single album, optionally skipping expensive parts.
   *
   * @param int $nid
   *   Album node ID.
   * @param string[] $selected
   *   Selected checks: references, files, storage_config.
   *
   * @return array|null
   *   Album data or NULL when the album should be skipped.
   */
  public function getAlbumDetails(int $nid, array $selected = ['references', 'files', 'storage_config']): ?array {
    $node = Node::load($nid);
    if (!$node || !$node->hasField('field_media_album_av_media')) {
      return NULL;
    }

    $field_items = $node->get('field_media_album_av_media');
    if ($field_items->isEmpty() && !in_array('storage_config', $selected, TRUE)) {
      return NULL;
    }

    $media_details = [];
    if (in_array('references', $selected, TRUE) || in_array('files', $selected, TRUE)) {
      $delta = 0;
      foreach ($field_items as $field_item) {
        $media_id = $field_item->target_id;
        $media = Media::load($media_id);

        $media_info = [
          'delta' => $delta,
          'media_id' => $media_id,
          'media_name' => $media ? $media->label() : $this->t('Unknown (ID: @id)', ['@id' => $media_id]),
          'media_status' => $media ? ($media->isPublished() ? 'Published' : 'Unpublished') : 'Missing',
          'media_exists' => $media ? TRUE : FALSE,
          'media_path' => $media ? $this->fileInspector->getMediaPath($media) : '',
          'files' => [],
        ];

        if ($media && in_array('files', $selected, TRUE)) {
          $media_info['files'] = $this->fileInspector->getSourceFiles($media);
        }

        $media_details[] = $media_info;
        $delta++;
      }
    }

    return [
      'title' => $node->label(),
      'nid' => $nid,
      'media_count' => count($media_details),
      'media' => $media_details,
    ];
  }

  /**
   * Translate a string.
   *
   * @param string $string
   *   String to translate.
   * @param array $args
   *   Arguments.
   *
   * @return string
   *   Translated string.
   */
  protected function t(string $string, array $args = []): string {
    return \Drupal::translation()->translate($string, $args);
  }

}
