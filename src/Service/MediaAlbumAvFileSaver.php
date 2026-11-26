<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Psr\Log\LoggerInterface;

/**
 * Unified save logic for album media, local-first.
 *
 * Order (always):
 * 1. Copy the physical file to the target scheme (albumav:// or private://)
 *    and create the File entity -> memorize its fid.
 * 2. Build the thumbnail from the LOCAL file (never from an HTTP URL):
 *    - image: EXIF orientation is read on the local copy, rotation applied
 *      on the stored object before the File entity is saved;
 *    - video: ffmpeg frame extracted from the local copy.
 * 3. Create the Media entity referencing the fid (+ thumbnail fid).
 *
 * The service is idempotent: if a File entity already exists for the target
 * URI, it is reused instead of duplicated, so re-running an import does not
 * create duplicates.
 *
 * Heavy work (EXIF read, ffmpeg) happens OUTSIDE any entity save
 * transaction: presave hooks that do the same work are expected to be
 * disabled for these schemes (see media_album_s3_module_implements_alter()).
 */
class MediaAlbumAvFileSaver {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected FileSystemInterface $fileSystem;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * Constructs a MediaAlbumAvFileSaver.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, FileSystemInterface $file_system, LoggerInterface $logger) {
    $this->entityTypeManager = $entity_type_manager;
    $this->fileSystem = $file_system;
    $this->logger = $logger;
  }

  /**
   * Saves a local file to a target scheme and creates its File entity.
   *
   * Idempotent: an existing File entity for the same URI is reused.
   *
   * @param string $local_path
   *   Local readable file path (staging dir, temporary://, ...).
   * @param string $target_uri
   *   Destination URI (ex: albumav://AlbumsAV/.../photo.jpg).
   * @param bool $replace
   *   If TRUE and a File entity already exists for the URI, the physical
   *   object is overwritten and the entity reused. If FALSE, the existing
   *   entity is returned untouched.
   *
   * @return \Drupal\file\FileInterface|null
   *   The File entity, or NULL on failure.
   */
  public function saveFile(string $local_path, string $target_uri, bool $replace = FALSE): ?FileInterface {
    if (!is_file($local_path) || !is_readable($local_path)) {
      return NULL;
    }
    $existing = $this->loadFileByUri($target_uri);
    if ($existing && !$replace) {
      return $existing;
    }
    $directory = $this->fileSystem->dirname($target_uri);
    $dir_copy = $directory;
    if (!$this->fileSystem->prepareDirectory($dir_copy, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      $this->logger->error('Could not prepare directory @dir.', ['@dir' => $directory]);
      return NULL;
    }
    if ($existing) {
      // Overwrite the object, keep the entity (stable fid).
      try {
        $this->fileSystem->copy($local_path, $target_uri, FileExists::Replace);
      }
      catch (\Exception $e) {
        $this->logger->error('Could not overwrite @uri: @msg.', ['@uri' => $target_uri, '@msg' => $e->getMessage()]);
        return NULL;
      }
      return $existing;
    }
    try {
      $uri = $this->fileSystem->copy($local_path, $target_uri, FileExists::Rename);
    }
    catch (\Exception $e) {
      $this->logger->error('Could not copy @src to @uri: @msg.', ['@src' => $local_path, '@uri' => $target_uri, '@msg' => $e->getMessage()]);
      return NULL;
    }
    if (!$uri) {
      return NULL;
    }
    // A rename may have occurred on collision: reuse if it already exists.
    $file = $this->loadFileByUri($uri);
    if ($file) {
      return $file;
    }
    $file = $this->entityTypeManager->getStorage('file')->create([
      'uri' => $uri,
      'status' => 1,
    ]);
    // Flag: EXIF orientation was already applied on local data above, the
    // media_album_s3_file_presave() safety net must not redo it.
    $file->_media_album_av_exif_done = TRUE;
    try {
      $file->save();
    }
    catch (\Exception $e) {
      $this->logger->error('Could not save file entity @uri: @msg.', ['@uri' => $uri, '@msg' => $e->getMessage()]);
      return NULL;
    }
    return $file;
  }

  /**
   * Applies EXIF orientation to a LOCAL image file.
   *
   * Reads EXIF from the local path only (never an HTTP URL), rotates the
   * image in place when needed. To be called BEFORE the File entity save so
   * the recorded size matches the rotated object.
   *
   * @param string $local_path
   *   Local image path (will be modified in place if rotated).
   *
   * @return int
   *   Rotation applied in degrees (0 when none).
   */
  public function applyExifOrientation(string $local_path): int {
    if (!function_exists('exif_read_data')) {
      return 0;
    }
    $mime = @mime_content_type($local_path);
    if (!in_array($mime, ['image/jpeg', 'image/png'], TRUE)) {
      return 0;
    }
    $exif = @exif_read_data($local_path);
    if (!is_array($exif) || !isset($exif['Orientation'])) {
      return 0;
    }
    switch ($exif['Orientation']) {
      case 3:
        $degrees = 180;
        break;

      case 6:
        $degrees = 90;
        break;

      case 8:
        $degrees = 270;
        break;

      default:
        return 0;
    }
    try {
      $image = \Drupal::service('image.factory')->get($local_path);
      if ($image->isValid() && $image->rotate($degrees) && $image->save($local_path)) {
        return $degrees;
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('EXIF rotation failed for @path: @msg.', ['@path' => $local_path, '@msg' => $e->getMessage()]);
    }
    return 0;
  }

  /**
   * Builds a video thumbnail PNG from a LOCAL video file.
   *
   * @param string $local_video_path
   *   Local video path.
   * @param int $width
   *   Optional resize width (0 = keep native size).
   *
   * @return string|null
   *   Local path of the generated PNG, or NULL on failure. The caller owns
   *   the file (must move/unlink it).
   */
  public function buildVideoThumbnail(string $local_video_path, int $width = 0): ?string {
    if (!is_file($local_video_path)) {
      return NULL;
    }
    if (!class_exists('Drupal\media_album_s3\Plugin\MediaThumbnail\AlbumVideoThumbnail') && !class_exists('\FFMpeg\FFMpeg')) {
      return NULL;
    }
    try {
      $config = \Drupal::config('media_thumbnails_video.settings');
      $configuration = [
        'timeout' => $config->get('timeout') ?: 300,
        'ffmpeg.threads' => $config->get('threads') ?: 4,
        'temporary_directory' => $this->fileSystem->getTempDirectory(),
      ];
      if ($ffmpeg_binary = $config->get('ffmpeg')) {
        $configuration['ffmpeg.binaries'] = $ffmpeg_binary;
      }
      if ($ffprobe_binary = $config->get('ffprobe')) {
        $configuration['ffprobe.binaries'] = $ffprobe_binary;
      }
      $ffmpeg = \FFMpeg\FFMpeg::create($configuration);
      $thumbnail_path = $local_video_path . '.thumb.png';
      $video = $ffmpeg->open($local_video_path);
      $video->frame(\FFMpeg\Coordinate\TimeCode::fromSeconds(1))->save($thumbnail_path);
      if ($width > 0 && ($image = @imagecreatefrompng($thumbnail_path))) {
        $scaled = imagescale($image, $width);
        if ($scaled) {
          imagepng($scaled, $thumbnail_path);
          imagedestroy($scaled);
        }
        imagedestroy($image);
      }
      return is_file($thumbnail_path) ? $thumbnail_path : NULL;
    }
    catch (\Throwable $e) {
      $this->logger->warning('Video thumbnail failed for @path: @msg.', ['@path' => $local_video_path, '@msg' => $e->getMessage()]);
      return NULL;
    }
  }

/**
   * Creates a Media entity from pre-created File entities.
   *
   * @param string $bundle
   *   Media bundle (e.g., 'media_album_av_photo').
   * @param string $name
   *   Media name.
   * @param int $status
   *   Published status (0/1).
   * @param string $source_field
   *   Source field name (ex: field_media_album_av_photo).
   * @param int $fid
   *   Source file id.
   * @param int|null $thumbnail_fid
   *   Optional thumbnail file id.
   * @param array<string, mixed> $fields
   *   Optional extra field values (already remapped).
   *
   * @return \Drupal\media\MediaInterface|null
   *   The saved media, or NULL on failure.
   */
  public function createMedia(string $bundle, string $name, int $status, string $source_field, int $fid, ?int $thumbnail_fid = NULL, array $fields = []): ?MediaInterface {
    $values = [
      'bundle' => $bundle,
      'name' => $name,
      'status' => $status,
      $source_field => ['target_id' => $fid],
    ];
    $media = $this->entityTypeManager->getStorage('media')->create($values);
    // Flag: the thumbnail was already built from local data above, the
    // media_thumbnails presave (disabled for our pipeline via
    // hook_module_implements_alter) must not regenerate it with ffmpeg.
    $media->_media_album_av_thumbnail_done = TRUE;
    foreach ($fields as $field_name => $field_values) {
      if ($field_name === 'thumbnail' || !$media->hasField($field_name)) {
        continue;
      }
      try {
        $media->set($field_name, $field_values);
      }
      catch (\Throwable $e) {
        $this->logger->warning('Could not set field @field on media @name: @msg.', ['@field' => $field_name, '@name' => $name, '@msg' => $e->getMessage()]);
      }
    }
    if ($thumbnail_fid !== NULL && $media->hasField('thumbnail')) {
      $media->set('thumbnail', ['target_id' => $thumbnail_fid]);
    }
    try {
      $media->save();
    }
    catch (\Exception $e) {
      $this->logger->error('Could not save media @name: @msg.', ['@name' => $name, '@msg' => $e->getMessage()]);
      return NULL;
    }
    return $media;
  }

  /**
   * Full pipeline: local file -> File entity -> thumbnail -> Media entity.
   *
   * @param string $local_path
   *   Local source file path.
   * @param string $target_uri
   *   Destination URI for the source file.
   * @param string|null $local_thumbnail_path
   *   Optional local thumbnail path (used as-is when provided, e.g. from an
   *   export package). When NULL and the source is a video, a thumbnail is
   *   generated with ffmpeg.
   * @param string|null $thumbnail_uri
   *   Destination URI for the thumbnail (required when a thumbnail is
   *   provided or generated).
   * @param string $bundle
   *   Media bundle.
   * @param string $name
   *   Media label.
   * @param int $status
   *   Published status.
   * @param string $source_field
   *   Source field name.
   * @param array<string, mixed> $fields
   *   Extra field values (already remapped).
   * @param bool $replace
   *   Reuse existing File entities for the same URIs (idempotent reimport).
   *
   * @return array{
   *   file: \Drupal\file\FileInterface|null,
   *   thumbnail_file: \Drupal\file\FileInterface|null,
   *   media: \Drupal\media\MediaInterface|null
   * }
   *   ['file' => FileInterface|null, 'thumbnail_file' => FileInterface|null,
   *   'media' => MediaInterface|null].
   */
  public function saveMediaFromLocal(string $local_path, string $target_uri, ?string $local_thumbnail_path, ?string $thumbnail_uri, string $bundle, string $name, int $status, string $source_field, array $fields = [], bool $replace = FALSE): array {
    $result = ['file' => NULL, 'thumbnail_file' => NULL, 'media' => NULL];

    // 0. EXIF orientation on the LOCAL file, before anything is stored.
    $this->applyExifOrientation($local_path);

    // 1. File entity (fid memorized).
    $file = $this->saveFile($local_path, $target_uri, $replace);
    if (!$file) {
      return $result;
    }
    $result['file'] = $file;

    // 2. Thumbnail from LOCAL data.
    $thumb_local = NULL;
    $thumb_generated = FALSE;
    if ($local_thumbnail_path !== NULL && is_file($local_thumbnail_path)) {
      $thumb_local = $local_thumbnail_path;
    }
    elseif ($thumbnail_uri !== NULL && $this->isVideoMime($local_path)) {
      $thumb_local = $this->buildVideoThumbnail($local_path);
      $thumb_generated = ($thumb_local !== NULL);
    }
    if ($thumb_local !== NULL && $thumbnail_uri !== NULL) {
      $thumb_file = $this->saveFile($thumb_local, $thumbnail_uri, $replace);
      if ($thumb_file) {
        $result['thumbnail_file'] = $thumb_file;
      }
      if ($thumb_generated) {
        @unlink($thumb_local);
      }
    }

    // 3. Media referencing the fids.
    $media = $this->createMedia(
      $bundle,
      $name,
      $status,
      $source_field,
      (int) $file->id(),
      $result['thumbnail_file'] ? (int) $result['thumbnail_file']->id() : NULL,
      $fields
    );
    $result['media'] = $media;
    return $result;
  }

  /**
   * Loads a File entity by URI.
   *
   * @param string $uri
   *   File URI.
   *
   * @return \Drupal\file\FileInterface|null
   *   The file entity, if any.
   */
  public function loadFileByUri(string $uri): ?FileInterface {
    try {
      $files = $this->entityTypeManager->getStorage('file')->loadByProperties(['uri' => $uri]);
    }
    catch (\Exception $e) {
      return NULL;
    }
    return $files ? reset($files) : NULL;
  }

  /**
   * Guesses whether a local file is a video.
   *
   * @param string $local_path
   *   Local file path.
   *
   * @return bool
   *   TRUE for video mimetypes.
   */
  protected function isVideoMime(string $local_path): bool {
    $mime = @mime_content_type($local_path);
    if (is_string($mime) && str_starts_with($mime, 'video/')) {
      return TRUE;
    }
    $ext = strtolower(pathinfo($local_path, PATHINFO_EXTENSION));
    return in_array($ext, ['mp4', 'mov', 'avi', 'webm', 'mkv', 'm4v'], TRUE);
  }

}
