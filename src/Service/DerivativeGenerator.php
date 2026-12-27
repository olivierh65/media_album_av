<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\image\ImageStyleInterface;
use Drupal\media_album_s3\Service\RemoteFileStatusService;

/**
 * Generates image style derivatives for album files.
 *
 * This service centralizes the generation logic shared by the secure image
 * proxy, the derivative regeneration batch and the repair form. It first
 * delegates to ImageStyle::createDerivative(), then falls back to a variant
 * that does not force chmod on the destination directory. The fallback is
 * required for the albumav:// stream wrapper and for directories writable
 * through ACLs only.
 *
 * The authoritative remote file status service (media_album_s3) is injected
 * only when the S3 module is installed: it makes existence checks reliable
 * for S3-backed schemes, where file_exists() answers from the stale s3fs
 * metadata cache.
 */
class DerivativeGenerator {

  /**
   * The image factory.
   *
   * @var \Drupal\Core\Image\ImageFactory
   */
  protected ImageFactory $imageFactory;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected FileSystemInterface $fileSystem;

  /**
   * The stream wrapper manager.
   *
   * @var \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface
   */
  protected StreamWrapperManagerInterface $streamWrapperManager;

  /**
   * The logger channel factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected LoggerChannelFactoryInterface $loggerFactory;

  /**
   * The authoritative remote file status service.
   *
   * @var \Drupal\media_album_s3\Service\RemoteFileStatusService|null
   */
  protected ?RemoteFileStatusService $remoteFileStatus;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface|null
   */
  protected ?ConfigFactoryInterface $configFactory;

  /**
   * Local copies of S3-backed sources, keyed by source URI.
   *
   * A remote source is downloaded at most once per request: the same image
   * is read for every requested style (and again by the no-chmod fallback),
   * so without this cache a single file could be fetched several times.
   *
   * @var array<string, string|null>
   */
  protected array $localSources = [];

  /**
   * Constructs a DerivativeGenerator object.
   */
  public function __construct(ImageFactory $image_factory, FileSystemInterface $file_system, StreamWrapperManagerInterface $stream_wrapper_manager, LoggerChannelFactoryInterface $logger_factory, ?RemoteFileStatusService $remote_file_status = NULL, ?ConfigFactoryInterface $config_factory = NULL) {
    $this->imageFactory = $image_factory;
    $this->fileSystem = $file_system;
    $this->streamWrapperManager = $stream_wrapper_manager;
    $this->loggerFactory = $logger_factory;
    $this->remoteFileStatus = $remote_file_status;
    $this->configFactory = $config_factory;
  }

  /**
   * Generates a derivative at a specific destination.
   *
   * @param \Drupal\image\ImageStyleInterface $style
   *   The image style.
   * @param string $source_uri
   *   The source image URI.
   * @param string $derivative_uri
   *   The destination URI.
   *
   * @return bool
   *   TRUE when the derivative exists after generation, FALSE otherwise.
   */
  public function generate(ImageStyleInterface $style, string $source_uri, string $derivative_uri): bool {
    if ($this->derivativeExists($derivative_uri)) {
      return TRUE;
    }

    // S3-backed sources are copied locally once and every style/attempt
    // works from that copy: no repeated remote reads for one file.
    $local_source = $this->getLocalSource($source_uri);
    if ($local_source !== NULL) {
      return $this->generateFromLocal($style, $local_source, $derivative_uri);
    }

    try {
      if ($style->createDerivative($source_uri, $derivative_uri)) {
        return TRUE;
      }
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('media_album_av')->debug(
        'ImageStyle::createDerivative() failed for @source (@derivative): @message. Falling back to generation without chmod.',
        [
          '@source' => $source_uri,
          '@derivative' => $derivative_uri,
          '@message' => $e->getMessage(),
        ]
      );
    }

    return $this->createWithoutChmod($style, $source_uri, $derivative_uri);
  }

  /**
   * Generates a derivative from a local source file.
   *
   * Same policy as generate(), but the source is a readable local path
   * (e.g. the uploaded temporary file) instead of a stream-wrapper URI:
   * the original never has to be read back from remote storage.
   *
   * @param \Drupal\image\ImageStyleInterface $style
   *   The image style.
   * @param string $local_path
   *   Local readable source file.
   * @param string $derivative_uri
   *   The destination URI.
   *
   * @return bool
   *   TRUE when the derivative exists after generation, FALSE otherwise.
   */
  public function generateFromLocal(ImageStyleInterface $style, string $local_path, string $derivative_uri): bool {
    if (!is_file($local_path) || !is_readable($local_path)) {
      $this->loggerFactory->get('media_album_av')->warning(
        'Local source file not found or unreadable: @path. Skipping derivative @derivative.',
        [
          '@path' => $local_path,
          '@derivative' => $derivative_uri,
        ]
      );
      return FALSE;
    }
    if ($this->derivativeExists($derivative_uri)) {
      return TRUE;
    }

    try {
      if ($style->createDerivative($local_path, $derivative_uri)) {
        return TRUE;
      }
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('media_album_av')->debug(
        'ImageStyle::createDerivative() failed for local @source (@derivative): @message. Falling back to generation without chmod.',
        [
          '@source' => $local_path,
          '@derivative' => $derivative_uri,
          '@message' => $e->getMessage(),
        ]
      );
    }

    return $this->createWithoutChmod($style, $local_path, $derivative_uri);
  }

  /**
   * Creates a derivative without forcing chmod on the destination directory.
   *
   * Same logic as ImageStyle::createDerivative(), except the destination
   * directory is created via mkdir() without MODIFY_PERMISSIONS: when the
   * directory belongs to another user (for example a directory created via
   * CLI and writable through ACLs), the core chmod() fails and
   * createDerivative() returns FALSE even though the directory is writable.
   */
  protected function createWithoutChmod(ImageStyleInterface $style, string $source_uri, string $derivative_uri): bool {
    $image = $this->imageFactory->get($source_uri);
    if (!$image->isValid()) {
      $resolved_path = $this->describeSourcePath($source_uri);
      $this->loggerFactory->get('media_album_av')->warning(
        'Source file not found or unreadable: @source (resolved path: @path). Skipping derivative @derivative.',
        [
          '@source' => $source_uri,
          '@path' => $resolved_path,
          '@derivative' => $derivative_uri,
        ]
      );
      return FALSE;
    }

    $directory = $this->fileSystem->dirname($derivative_uri);
    // is_dir() answers from the s3fs cache for remote schemes; only create
    // the directory when it is known to be missing.
    $directory_missing = $this->remoteFileStatus !== NULL
      ? $this->remoteFileStatus->isKnownMissing($directory)
      : !is_dir($directory);
    if ($directory_missing && !@$this->fileSystem->mkdir($directory, NULL, TRUE)) {
      $this->loggerFactory->get('media_album_av')->error(
        'Unable to prepare the derivative directory @directory for @source (@derivative).',
        [
          '@directory' => $directory,
          '@source' => $source_uri,
          '@derivative' => $derivative_uri,
        ]
      );
      return FALSE;
    }

    foreach ($style->getEffects() as $effect) {
      $effect->applyEffect($image);
    }

    if (!$image->save($derivative_uri)) {
      $this->loggerFactory->get('media_album_av')->error(
        'Failed to save the derivative @derivative for @source.',
        [
          '@derivative' => $derivative_uri,
          '@source' => $source_uri,
        ]
      );
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Waits for a generated derivative to become available.
   *
   * @param string $uri
   *   The derivative URI.
   */
  public function waitForFile(string $uri): void {
    $wrapper = $this->streamWrapperManager->getViaUri($uri);
    if ($wrapper && method_exists($wrapper, 'waitUntilFileExists')) {
      $wrapper->waitUntilFileExists($uri);
    }
    else {
      clearstatcache(TRUE, $uri);
    }
  }

  /**
   * Returns TRUE when the source file is known to be absent or unreadable.
   *
   * Lets callers answer 404 (not a server error) before attempting a
   * generation whose source no longer exists in storage — same policy as
   * core ImageStyleDownloadController. An UNKNOWN remote status (S3
   * unreachable) never answers TRUE: an unproven absence must not become
   * a wrong 404, the generation runs instead and its own failure then
   * surfaces to the caller.
   *
   * @param string $source_uri
   *   The source file URI.
   *
   * @return bool
   *   TRUE only when the source is known to be missing or unreadable.
   */
  public function sourceIsKnownAbsent(string $source_uri): bool {
    if ($this->remoteFileStatus !== NULL) {
      $status = $this->remoteFileStatus->getStatus($source_uri);
      if (!$status['known']) {
        return FALSE;
      }
      return $status['exists'] === FALSE || !empty($status['is_directory']);
    }

    clearstatcache(TRUE, $source_uri);
    return !is_file($source_uri) || !is_readable($source_uri);
  }

  /**
   * Returns the resolved path of a source URI for diagnostics.
   *
   * S3-backed sources include the bucket and computed object key so a
   * misconfigured bucket, root_folder or key_prefix can be diagnosed from
   * the log message. Public so callers logging a missing source (ex: the
   * secure image style proxy's 404) can resolve the same diagnostic path
   * as the internal warnings.
   */
  public function describeSourcePath(string $source_uri): string {
    if ($this->remoteFileStatus !== NULL && $this->remoteFileStatus->isS3Uri($source_uri)) {
      $key = $this->remoteFileStatus->getS3Key($source_uri);
      if ($key !== NULL && $key !== '') {
        $bucket = $this->configFactory?->get('s3fs.settings')->get('bucket');
        return is_string($bucket) && $bucket !== '' ? 's3://' . $bucket . '/' . $key : $key;
      }
    }
    $real_path = $this->fileSystem->realpath($source_uri);
    return $real_path ?: $source_uri;
  }

  /**
   * Returns TRUE when the derivative is known to exist.
   *
   * An unknown status (S3 unreachable) counts as "not there": regenerating
   * a derivative is harmless, unlike skipping a needed generation because
   * a stale cache claimed the file was missing.
   */
  protected function derivativeExists(string $uri): bool {
    if ($this->remoteFileStatus !== NULL) {
      return $this->remoteFileStatus->exists($uri);
    }
    return file_exists($uri);
  }

  /**
   * Returns a local readable copy of an S3-backed source, or NULL.
   *
   * Non-S3 sources are returned as NULL: they can be read directly. The
   * copy is memoised for the request so all styles (and the no-chmod
   * fallback) share a single download.
   */
  protected function getLocalSource(string $source_uri): ?string {
    if (array_key_exists($source_uri, $this->localSources)) {
      return $this->localSources[$source_uri];
    }

    // Without the S3 status service nothing proves the scheme is remote:
    // keep the direct read path (local wrappers are cheap).
    if ($this->remoteFileStatus === NULL || !$this->remoteFileStatus->isS3Uri($source_uri)) {
      return $this->localSources[$source_uri] = NULL;
    }

    $target = (string) StreamWrapperManager::getTarget($source_uri);
    $extension = preg_replace('/[^A-Za-z0-9]/', '', pathinfo($target, PATHINFO_EXTENSION)) ?: 'bin';
    $temp_uri = 'temporary://derivative_source_' . hash('sha256', $source_uri) . '.' . $extension;

    if (!$this->copyWithRetries($source_uri, $temp_uri)) {
      $this->loggerFactory->get('media_album_av')->debug(
        'Unable to copy remote source @source (resolved path: @path) to @temp; trying direct generation.',
        [
          '@source' => $source_uri,
          '@path' => $this->describeSourcePath($source_uri),
          '@temp' => $temp_uri,
        ]
      );
      return $this->localSources[$source_uri] = NULL;
    }

    $real_path = $this->fileSystem->realpath($temp_uri);
    return $this->localSources[$source_uri] = $real_path ?: NULL;
  }

  /**
   * Copies a remote source to a local URI with a few retries.
   *
   * A connection reset mid-transfer is retried from the start: the failed
   * attempt's partial file is discarded, never used.
   */
  protected function copyWithRetries(string $source_uri, string $destination_uri): bool {
    for ($attempt = 1; $attempt <= 3; $attempt++) {
      $source = @fopen($source_uri, 'rb');
      if ($source === FALSE) {
        sleep($attempt);
        continue;
      }
      $destination = @fopen($destination_uri, 'wb');
      if ($destination === FALSE) {
        fclose($source);
        return FALSE;
      }

      $success = TRUE;
      while (!feof($source)) {
        $chunk = fread($source, 65536);
        if ($chunk === FALSE) {
          $success = FALSE;
          break;
        }
        if ($chunk === '') {
          break;
        }
        if (fwrite($destination, $chunk) === FALSE) {
          $success = FALSE;
          break;
        }
      }

      fclose($source);
      fclose($destination);

      if ($success) {
        return TRUE;
      }
      @unlink($destination_uri);
      sleep($attempt);
    }

    return FALSE;
  }

}
