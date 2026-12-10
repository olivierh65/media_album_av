<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\media_album_s3\Service\RemoteFileStatusService;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Migrates album media files from one storage scheme to another.
 *
 * Example: private:// -> albumav://. Files are copied through a local
 * temporary file (S3fsFileService::copy() cannot copy a local file straight
 * to S3), then the file entity URI is updated. Thumbnails and image style
 * derivatives are moved or regenerated so the album keeps working.
 */
class MediaAlbumAvStorageMigration {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The stream wrapper manager.
   *
   * @var \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface
   */
  protected $streamWrapperManager;

  /**
   * The logger.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface|\Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * The authoritative remote file status service.
   *
   * @var \Drupal\media_album_s3\Service\RemoteFileStatusService|null
   */
  protected ?RemoteFileStatusService $remoteFileStatus;

  /**
   * Constructs a MediaAlbumAvStorageMigration object.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, FileSystemInterface $file_system, StreamWrapperManagerInterface $stream_wrapper_manager, LoggerInterface $logger, ?RemoteFileStatusService $remote_file_status = NULL) {
    $this->entityTypeManager = $entity_type_manager;
    $this->fileSystem = $file_system;
    $this->streamWrapperManager = $stream_wrapper_manager;
    $this->logger = $logger;
    $this->remoteFileStatus = $remote_file_status;
  }

  /**
   * Collects every media ID of the given albums.
   *
   * Used to build batch operations: one operation per media.
   *
   * @param int[] $nids
   *   Album node IDs. Empty array means all media_album_av nodes.
   *
   * @return int[]
   *   Media IDs.
   */
  public function collectMediaIds(array $nids): array {
    if (empty($nids)) {
      $nids = $this->entityTypeManager->getStorage('node')->getQuery()
        ->condition('type', 'media_album_av')
        ->accessCheck(FALSE)
        ->execute();
    }

    if (empty($nids)) {
      return [];
    }

    $mids = [];
    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($nids);
    foreach ($nodes as $node) {
      if (!$node instanceof NodeInterface || !$node->hasField('field_media_album_av_media')) {
        continue;
      }
      foreach ($node->get('field_media_album_av_media')->referencedEntities() as $media) {
        if ($media instanceof MediaInterface) {
          $mids[(int) $media->id()] = (int) $media->id();
        }
      }
    }

    return array_values($mids);
  }

  /**
   * Migrates a single media entity by ID (batch-friendly).
   *
   * @param int $mid
   *   Media ID.
   * @param string $target_scheme
   *   Target scheme: "private", "public" or "albumav".
   * @param bool $regenerate_derivatives
   *   Whether to regenerate image style derivatives after the move.
   *
   * @return array
   *   Statistics: files_moved, thumbnails_moved, derivatives_generated, errors.
   */
  public function migrateSingleMedia(int $mid, string $target_scheme, bool $regenerate_derivatives = TRUE): array {
    $media = $this->entityTypeManager->getStorage('media')->load($mid);
    if (!$media instanceof MediaInterface) {
      return [
        'files_moved' => 0,
        'thumbnails_moved' => 0,
        'derivatives_generated' => 0,
        'errors' => 1,
      ];
    }

    return $this->migrateMedia($media, $target_scheme, $regenerate_derivatives);
  }

  /**
   * Migrates every media of the given albums to the target scheme.
   *
   * @param int[] $nids
   *   Album node IDs. Empty array means all media_album_av nodes.
   * @param string $target_scheme
   *   Target scheme: "private", "public" or "albumav".
   * @param bool $regenerate_derivatives
   *   Whether to regenerate image style derivatives after the move.
   *
   * @return array
   *   Statistics: albums, medias, files_moved, thumbnails_moved,
   *   derivatives_generated, errors.
   */
  public function migrateAlbums(array $nids, string $target_scheme, bool $regenerate_derivatives = TRUE): array {
    $stats = [
      'albums' => 0,
      'medias' => 0,
      'files_moved' => 0,
      'thumbnails_moved' => 0,
      'derivatives_generated' => 0,
      'errors' => 0,
    ];

    if (!AlbumConfigService::isAllowedStorageScheme($target_scheme)) {
      $stats['errors']++;
      return $stats;
    }

    if (empty($nids)) {
      $nids = $this->entityTypeManager->getStorage('node')->getQuery()
        ->condition('type', 'media_album_av')
        ->accessCheck(FALSE)
        ->execute();
    }

    if (empty($nids)) {
      return $stats;
    }

    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($nids);
    foreach ($nodes as $node) {
      if (!$node instanceof NodeInterface || !$node->hasField('field_media_album_av_media')) {
        continue;
      }
      $stats['albums']++;

      foreach ($node->get('field_media_album_av_media')->referencedEntities() as $media) {
        if (!$media instanceof MediaInterface) {
          continue;
        }
        $stats['medias']++;
        $result = $this->migrateMedia($media, $target_scheme, $regenerate_derivatives);
        $stats['files_moved'] += $result['files_moved'];
        $stats['thumbnails_moved'] += $result['thumbnails_moved'];
        $stats['derivatives_generated'] += $result['derivatives_generated'];
        $stats['errors'] += $result['errors'];
      }
    }

    return $stats;
  }

  /**
   * Migrates a single media entity to the target scheme.
   */
  protected function migrateMedia(MediaInterface $media, string $target_scheme, bool $regenerate_derivatives): array {
    $result = [
      'files_moved' => 0,
      'thumbnails_moved' => 0,
      'derivatives_generated' => 0,
      'errors' => 0,
    ];

    try {
      $source_config = $media->getSource()->getConfiguration();
      $source_field = $source_config['source_field'] ?? NULL;
      if (!$source_field || !$media->hasField($source_field) || $media->get($source_field)->isEmpty()) {
        return $result;
      }

      /** @var \Drupal\Core\Field\EntityReferenceFieldItemInterface $item */
      $item = $media->get($source_field)->first();
      $file = $item ? $item->entity : NULL;
      if (!$file instanceof FileInterface) {
        return $result;
      }

      $old_uri = $file->getFileUri();
      $old_scheme = $this->streamWrapperManager->getScheme($old_uri);
      if ($old_scheme === $target_scheme) {
        return $result;
      }

      $new_uri = $this->buildTargetUri($old_uri, $target_scheme);
      if ($new_uri === NULL) {
        $result['errors']++;
        return $result;
      }

      if (!$this->copyThroughTempFile($old_uri, $new_uri)) {
        $result['errors']++;
        $this->logger->error('Migration failed for file @fid (@old -> @new).', [
          '@fid' => $file->id(),
          '@old' => $old_uri,
          '@new' => $new_uri,
        ]);
        return $result;
      }

      $file->setFileUri($new_uri);
      // Record the authoritative size from the bucket listing: core
      // preSave() re-derives it via filesize($uri), unreliable on
      // S3-backed schemes, and a previously NULL size would survive.
      $known_size = $this->remoteFileStatus?->getStatus($new_uri)['size'] ?? NULL;
      if ($known_size !== NULL && $known_size > 0) {
        $file->setSize((int) $known_size);
      }
      $file->save();
      $result['files_moved']++;

      // Move the thumbnail file to the configured thumbnail storage.
      $kind = (str_contains($media->bundle(), 'video') || str_starts_with((string) $file->getMimeType(), 'video/'))
        ? 'video'
        : 'image';
      $thumbnail_moved = $this->migrateThumbnail($media, $new_uri, $old_scheme, $target_scheme, $kind);
      $result['thumbnails_moved'] += $thumbnail_moved ? 1 : 0;

      // Old derivatives are stale: flush them, then regenerate on the new URI.
      if ($regenerate_derivatives && $media->getSource()->getPluginId() === 'image') {
        $result['derivatives_generated'] += $this->regenerateDerivatives($file);
      }

      // Remove the old source file once the new one is saved.
      if (!$this->fileKnownMissing($old_uri)) {
        try {
          $this->fileSystem->delete($old_uri);
        }
        catch (\Exception $e) {
          $this->logger->warning('Could not delete old file @uri after migration: @message', [
            '@uri' => $old_uri,
            '@message' => $e->getMessage(),
          ]);
        }
      }
    }
    catch (\Exception $e) {
      $result['errors']++;
      $this->logger->error('Migration failed for media @mid: @message', [
        '@mid' => $media->id(),
        '@message' => $e->getMessage(),
      ]);
    }

    return $result;
  }

  /**
   * Migrates the media thumbnail file to the configured thumbnail storage.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The media being migrated.
   * @param string $new_source_uri
   *   New URI of the source file.
   * @param string|null $old_scheme
   *   Scheme of the source file before migration.
   * @param string $target_scheme
   *   Target source scheme (used as a fallback when Media Album S3 is absent).
   * @param string $kind
   *   Thumbnail kind ("image" or "video").
   *
   * @return bool
   *   TRUE when a thumbnail file was moved.
   */
  protected function migrateThumbnail(MediaInterface $media, string $new_source_uri, ?string $old_scheme, string $target_scheme, string $kind): bool {
    if (!$media->hasField('thumbnail') || $media->get('thumbnail')->isEmpty()) {
      return FALSE;
    }

    /** @var \Drupal\Core\Field\EntityReferenceFieldItemInterface $item */
    $item = $media->get('thumbnail')->first();
    $thumbnail = $item ? $item->entity : NULL;
    if (!$thumbnail instanceof FileInterface) {
      return FALSE;
    }

    // The thumbnail may be the source file itself (usual for images): it has
    // already been moved with the source, do not duplicate it.
    $source_config = $media->getSource()->getConfiguration();
    $source_field = $source_config['source_field'] ?? NULL;
    if ($source_field && $media->hasField($source_field) && !$media->get($source_field)->isEmpty()) {
      /** @var \Drupal\Core\Field\EntityReferenceFieldItemInterface $source_item */
      $source_item = $media->get($source_field)->first();
      $source_file = $source_item ? $source_item->entity : NULL;
      if ($source_file instanceof FileInterface && $source_file->id() === $thumbnail->id()) {
        return FALSE;
      }
    }

    $old_uri = $thumbnail->getFileUri();

    if (\Drupal::hasService('media_album_av_common.derivative_placement')) {
      $new_uri = \Drupal::service('media_album_av_common.derivative_placement')
        ->getThumbnailFileUri($new_source_uri, basename($old_uri), $kind);
    }
    else {
      if ($this->streamWrapperManager->getScheme($old_uri) !== $old_scheme) {
        return FALSE;
      }
      $new_uri = $this->buildTargetUri($old_uri, $target_scheme);
    }

    if ($new_uri === NULL || $new_uri === $old_uri) {
      return FALSE;
    }

    if (!$this->copyThroughTempFile($old_uri, $new_uri)) {
      return FALSE;
    }

    $thumbnail->setFileUri($new_uri);
    $known_size = $this->remoteFileStatus?->getStatus($new_uri)['size'] ?? NULL;
    if ($known_size !== NULL && $known_size > 0) {
      $thumbnail->setSize((int) $known_size);
    }
    $thumbnail->save();

    if (!$this->fileKnownMissing($old_uri)) {
      try {
        $this->fileSystem->delete($old_uri);
      }
      catch (\Exception $e) {
        // Non-blocking: the new thumbnail already works.
      }
    }

    return TRUE;
  }

  /**
   * Flushes old derivatives and regenerates them on the new file URI.
   *
   * @return int
   *   Number of generated derivatives.
   */
  protected function regenerateDerivatives(FileInterface $file): int {
    $generated = 0;
    $styles = $this->entityTypeManager->getStorage('image_style')->loadMultiple();
    foreach ($styles as $style) {
      try {
        $style->flush($file->getFileUri());

        if (\Drupal::hasService('media_album_av_common.derivative_placement')) {
          $derivative_uri = \Drupal::service('media_album_av_common.derivative_placement')->getDerivativeUri($style, $file->getFileUri());
        }
        else {
          $derivative_uri = $style->buildUri($file->getFileUri());
        }

        if ($style->createDerivative($file->getFileUri(), $derivative_uri)) {
          $generated++;
        }
      }
      catch (\Exception $e) {
        $this->logger->warning('Derivative regeneration failed for file @fid on style @style: @message', [
          '@fid' => $file->id(),
          '@style' => $style->id(),
          '@message' => $e->getMessage(),
        ]);
      }
    }

    return $generated;
  }

  /**
   * Builds the target URI, preserving the directory tree.
   */
  protected function buildTargetUri(string $old_uri, string $target_scheme): ?string {
    $target = $this->streamWrapperManager->getTarget($old_uri);
    if ($target === FALSE || $target === '') {
      return NULL;
    }

    return $target_scheme . '://' . ltrim($target, '/');
  }

  /**
   * Copies a file through a local temporary file.
   *
   * Direct S3fsFileService::copy() from a local file to S3 fails, so the
   * content is staged in temporary:// first, then moved to the destination.
   */
  protected function copyThroughTempFile(string $source_uri, string $destination_uri): bool {
    // file_exists() misses S3 objects uploaded directly to the bucket
    // (stale s3fs cache): only abort when the source is known to be
    // missing. An unknown status proceeds — fopen() below fails cleanly
    // if the object really is absent.
    if ($this->fileKnownMissing($source_uri)) {
      $this->logger->warning('Source file @uri is known to be missing; skipping copy.', [
        '@uri' => $source_uri,
      ]);
      return FALSE;
    }

    $directory = $this->fileSystem->dirname($destination_uri);
    try {
      $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    }
    catch (\Exception $e) {
      return FALSE;
    }

    $temp_uri = $this->fileSystem->tempnam('temporary://', 'albumav_migrate_');
    if (!$temp_uri) {
      return FALSE;
    }

    try {
      $source_handle = @fopen($source_uri, 'rb');
      $temp_handle = @fopen($temp_uri, 'wb');
      if (!$source_handle || !$temp_handle) {
        if ($source_handle) {
          fclose($source_handle);
        }
        if ($temp_handle) {
          fclose($temp_handle);
        }
        return FALSE;
      }

      $copied = stream_copy_to_stream($source_handle, $temp_handle);
      fclose($source_handle);
      fclose($temp_handle);
      if ($copied === FALSE) {
        return FALSE;
      }

      $destination_uri = $this->fileSystem->getDestinationFilename($destination_uri, FileExists::Replace);
      // BUG-10 : ne jamais retourner TRUE si le déplacement a échoué, sinon
      // l'entité fichier pointerait vers un objet inexistant.
      $moved = $this->fileSystem->move($temp_uri, $destination_uri, FileExists::Replace);
      if (!$moved) {
        $this->logger->error('Could not move @temp to @dest while migrating a file.', [
          '@temp' => $temp_uri,
          '@dest' => $destination_uri,
        ]);
        return FALSE;
      }
      // The destination was just written: drop any memoised listing so
      // later existence checks in this request see the new object.
      $this->remoteFileStatus?->invalidate($destination_uri);
      return TRUE;
    }
    catch (\Exception $e) {
      return FALSE;
    }
    finally {
      if (file_exists($temp_uri)) {
        @$this->fileSystem->delete($temp_uri);
      }
    }
  }

  /**
   * Returns TRUE only when the URI is known to be absent.
   *
   * The file_exists() function is unreliable for S3-backed schemes
   * (stale s3fs metadata cache): objects uploaded directly to the bucket
   * look missing. An unknown status returns FALSE here so callers
   * proceed (and let the actual operation such as fopen()/delete()
   * decide) instead of skipping a valid file or leaking the old copy.
   */
  protected function fileKnownMissing(string $uri): bool {
    if ($this->remoteFileStatus !== NULL) {
      return $this->remoteFileStatus->isKnownMissing($uri);
    }
    return !file_exists($uri);
  }

}
