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
   *   Selected checks: references, files, storage_config, videos.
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
    if (in_array('references', $selected, TRUE) || in_array('files', $selected, TRUE) || in_array('videos', $selected, TRUE)) {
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
          'video' => NULL,
        ];

        if ($media && (in_array('files', $selected, TRUE) || in_array('videos', $selected, TRUE))) {
          $media_info['files'] = $this->fileInspector->getSourceFiles($media);
        }

        if ($media && in_array('videos', $selected, TRUE)) {
          $media_info['video'] = $this->getVideoInfo($media, $media_info['files']);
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
   * Video readability info for a media (lightweight, flag-based).
   *
   * Mirrors MediaAlbumAvVideoForm::scanVideos() state: a video is
   * "checked" when its media check flag is set or its fid is recorded
   * verified by a rescan. Unchecked videos may be unreadable in the
   * browser (codec, missing faststart) — the heavy ffprobe diagnostic
   * and the correction (remux/transcode) live in the Videos tool.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The media entity.
   * @param array $files
   *   Source files as returned by MediaAlbumAvFileInspector.
   *
   * @return array|null
   *   ['is_video' => bool, 'checked' => bool, 'fid' => int|null,
   *   'filename' => string, 'probed' => bool, 'codec' => string,
   *   'faststart' => bool|null, 'readable' => bool|null]
   *   (codec/faststart/readable from the last persisted ffprobe
   *   diagnostic — see MediaAlbumAvVideoForm::getVideoProbe() — NULL
   *   when the file was never probed) or NULL when not a video media.
   */
  protected function getVideoInfo($media, array $files): ?array {
    $video_mimes = [
      'video/mp4', 'video/quicktime', 'video/x-m4v', 'video/webm',
      'video/x-msvideo', 'video/ogg',
    ];
    $fid = NULL;
    $filename = '';
    $is_video = $media->bundle() === 'media_album_av_video';
    foreach ($files as $file) {
      if (in_array($file['mime'] ?? '', $video_mimes, TRUE)) {
        $is_video = TRUE;
        $fid = isset($file['fid']) ? (int) $file['fid'] : NULL;
        $filename = (string) ($file['filename'] ?? '');
        break;
      }
    }
    if (!$is_video) {
      return NULL;
    }
    $checked = FALSE;
    if ($media->hasField('field_media_album_av_video_check')) {
      try {
        $checked = (bool) $media->get('field_media_album_av_video_check')->value;
      }
      catch (\Throwable $e) {
        \Drupal::logger('media_album_av')->warning('Could not read video check flag for media @mid: @error', [
          '@mid' => $media->id(),
          '@error' => $e->getMessage(),
        ]);
      }
    }
    if (!$checked && $fid !== NULL) {
      $checked = (bool) \Drupal::state()->get('media_album_av.video_verified.' . $fid, FALSE);
    }
    // Last persisted ffprobe diagnostic (codec/faststart/readable),
    // written by the Videos tool rescan/corrections.
    $probe = NULL;
    if ($fid !== NULL) {
      $stored = \Drupal::state()->get('media_album_av.video_probe.' . $fid);
      $probe = is_array($stored) ? $stored : NULL;
    }
    return [
      'is_video' => TRUE,
      'checked' => $checked,
      'fid' => $fid,
      'filename' => $filename,
      'probed' => $probe !== NULL,
      'codec' => (string) ($probe['video_codec'] ?? ''),
      'faststart' => $probe !== NULL ? !empty($probe['faststart']) : NULL,
      'readable' => $probe !== NULL ? !empty($probe['browser_readable']) : NULL,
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
