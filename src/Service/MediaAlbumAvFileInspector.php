<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\media_album_s3\Service\RemoteFileStatusService;
use Drupal\s3fs\S3fsServiceInterface;
use Psr\Log\LoggerInterface;

/**
 * Inspects media source files, including real S3 existence.
 *
 * file_exists() cannot be trusted for S3-backed schemes: s3fs answers from its
 * metadata cache (s3fs_file table), so files that were never uploaded (or that
 * disappeared from the bucket) are still reported as present. This service
 * verifies S3 objects against a real bucket listing. Listings are memoised per
 * directory so checking hundreds of files only costs a few API calls.
 *
 * It is shared by the "Check References" and "Integrity check" pages so both
 * use exactly the same logic.
 */
class MediaAlbumAvFileInspector {

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The stream wrapper manager.
   */
  protected StreamWrapperManagerInterface $streamWrapperManager;

  /**
   * The config factory.
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * The logger.
   */
  protected LoggerInterface $logger;

  /**
   * The optional S3fs service.
   */
  protected ?S3fsServiceInterface $s3fsService;

  /**
   * Per-request S3 directory listings, keyed by S3 prefix.
   *
   * @var array<string, array<string, int>>
   */
  protected array $s3Listings = [];

  /**
   * Lazily initialised S3 client.
   *
   * @var \Aws\S3\S3Client|null
   */
  protected $s3Client = NULL;

  /**
   * Whether S3 verification failed (fall back to the stream wrapper).
   */
  protected bool $s3Unavailable = FALSE;

  /**
   * The shared authoritative remote file status service.
   *
   * When available (media_album_s3 module enabled), all status checks are
   * delegated to it; the legacy listing code below only remains as a
   * fallback for environments without that module.
   *
   * @var \Drupal\media_album_s3\Service\RemoteFileStatusService|null
   */
  protected ?RemoteFileStatusService $remoteFileStatus;

  /**
   * Constructs the file inspector.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    StreamWrapperManagerInterface $stream_wrapper_manager,
    ConfigFactoryInterface $config_factory,
    LoggerChannelFactoryInterface $logger_factory,
    ?S3fsServiceInterface $s3fs_service = NULL,
    ?RemoteFileStatusService $remote_file_status = NULL,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->streamWrapperManager = $stream_wrapper_manager;
    $this->configFactory = $config_factory;
    $this->logger = $logger_factory->get('media_album_av');
    $this->s3fsService = $s3fs_service;
    $this->remoteFileStatus = $remote_file_status;
  }

  /**
   * Returns the canonical path of a media entity.
   */
  public function getMediaPath(MediaInterface $media): string {
    try {
      return $media->toUrl()->toString();
    }
    catch (\Throwable $e) {
      return 'media/' . $media->id();
    }
  }

  /**
   * Returns the source files of a media with their real status.
   *
   * @return array<int, array<string, mixed>>
   *   Each entry: fid, filename, uri, size (formatted), size_bytes, status
   *   (Permanent/Temporary/Missing), exists (bool).
   */
  public function getSourceFiles(MediaInterface $media): array {
    $files = [];

    try {
      $source_field = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
    }
    catch (\Throwable $e) {
      $source_field = NULL;
    }
    if (!$source_field || !$media->hasField($source_field)) {
      return $files;
    }

    $storage = $this->entityTypeManager->getStorage('file');
    foreach ($media->get($source_field) as $item) {
      /** @var \Drupal\Core\Field\EntityReferenceFieldItemInterface $item */
      $fid = $item->target_id;
      $file = $item->entity;
      if (!$file && $fid) {
        $file = $storage->load($fid);
      }

      if (!$file instanceof FileInterface) {
        $files[] = [
          'fid' => $fid,
          'filename' => 'Missing file',
          'mime' => '',
          'uri' => '',
          'size' => 'N/A',
          'size_bytes' => 0,
          'status' => 'Missing',
          'exists' => FALSE,
        ];
        continue;
      }

      $uri = $file->getFileUri();
      $file_status = $this->getFileStatus($uri);
      $files[] = [
        'fid' => $file->id(),
        'filename' => $file->getFilename(),
        'mime' => $file->getMimeType(),
        'uri' => $uri,
        'size' => $this->formatBytes($file_status['size']),
        'size_bytes' => $file_status['size'],
        'status' => $file->isPermanent() ? 'Permanent' : 'Temporary',
        'exists' => $file_status['exists'],
      ];
    }

    return $files;
  }

  /**
   * Checks a file URI, bypassing the s3fs metadata cache when relevant.
   *
   * @return array{exists: bool, size: int}
   *   Real existence and size in bytes.
   */
  public function getFileStatus(string $uri): array {
    if ($this->remoteFileStatus !== NULL) {
      $status = $this->remoteFileStatus->getStatus($uri);
      if ($status['known']) {
        return [
          'exists' => $status['exists'],
          'size' => $status['size'],
        ];
      }
      // Unknown status (S3 unreachable): fall back to the stream wrapper
      // below so the report/check page still renders.
    }

    $s3_info = $this->getS3ObjectInfo($uri);
    if ($s3_info !== NULL) {
      return $s3_info;
    }

    $exists = @file_exists($uri);
    return [
      'exists' => $exists,
      'size' => $exists ? (int) @filesize($uri) : 0,
    ];
  }

  /**
   * Returns TRUE when the URI is handled by the S3 stream wrapper.
   */
  public function isS3Uri(string $uri): bool {
    if ($this->remoteFileStatus !== NULL) {
      return $this->remoteFileStatus->isS3Uri($uri);
    }
    try {
      $wrapper = $this->streamWrapperManager->getViaUri($uri);
    }
    catch (\Throwable $e) {
      return FALSE;
    }
    return $wrapper instanceof \Drupal\s3fs\StreamWrapper\S3fsStream;
  }

  /**
   * Computes the S3 object key for a URI (mirrors S3fsStream logic).
   */
  public function getS3Key(string $uri): ?string {
    if ($this->remoteFileStatus !== NULL) {
      return $this->remoteFileStatus->getS3Key($uri);
    }
    $scheme = StreamWrapperManager::getScheme($uri);
    $target = ltrim((string) StreamWrapperManager::getTarget($uri), '/');
    $config = $this->configFactory->get('s3fs.settings');

    if ($scheme === 'public') {
      $target = trim((string) $config->get('public_folder'), '/') . '/' . $target;
    }
    elseif ($scheme === 'private') {
      $target = trim((string) $config->get('private_folder'), '/') . '/' . $target;
    }
    elseif ($scheme === 'albumav') {
      $prefix = trim((string) Settings::get('media_album_s3.key_prefix', ''), '/');
      if ($prefix !== '') {
        $target = $prefix . '/' . $target;
      }
    }

    $root = trim((string) $config->get('root_folder'), '/');
    if ($root !== '') {
      $target = $root . '/' . $target;
    }

    return $target;
  }

  /**
   * Checks an S3-backed URI against a real bucket listing.
   *
   * @return array{exists: bool, size: int}|null
   *   Object info, or NULL when the URI is not S3-backed (or S3 failed).
   */
  protected function getS3ObjectInfo(string $uri): ?array {
    if ($this->s3Unavailable || !$this->isS3Uri($uri)) {
      return NULL;
    }

    $key = $this->getS3Key($uri);
    if ($key === NULL || $key === '') {
      return NULL;
    }

    $dir = dirname($key);
    $prefix = ($dir === '.' || $dir === '/') ? '' : $dir . '/';

    if (!array_key_exists($prefix, $this->s3Listings)) {
      try {
        $client = $this->getS3Client();
        if ($client === NULL) {
          $this->s3Unavailable = TRUE;
          return NULL;
        }
        $bucket = $this->configFactory->get('s3fs.settings')->get('bucket');
        $objects = [];
        $token = NULL;
        do {
          $args = [
            'Bucket' => $bucket,
            'Prefix' => $prefix,
            'MaxKeys' => 1000,
          ];
          if ($token) {
            $args['ContinuationToken'] = $token;
          }
          $result = $client->listObjectsV2($args);
          foreach ($result['Contents'] ?? [] as $object) {
            $objects[$object['Key']] = (int) ($object['Size'] ?? 0);
          }
          $token = !empty($result['IsTruncated']) ? ($result['NextContinuationToken'] ?? NULL) : NULL;
        } while ($token);
        $this->s3Listings[$prefix] = $objects;
      }
      catch (\Throwable $e) {
        // Bucket unreachable: mark unavailable and fall back to the stream
        // wrapper so the report still renders.
        $this->s3Unavailable = TRUE;
        $this->logger->warning('S3 listing failed for @prefix: @message', [
          '@prefix' => $prefix,
          '@message' => $e->getMessage(),
        ]);
        return NULL;
      }
    }

    if (array_key_exists($key, $this->s3Listings[$prefix])) {
      return ['exists' => TRUE, 'size' => $this->s3Listings[$prefix][$key]];
    }
    return ['exists' => FALSE, 'size' => 0];
  }

  /**
   * Builds the S3 client from the current s3fs configuration.
   *
   * @return \Aws\S3\S3Client|null
   *   The S3 client, or NULL when the optional s3fs service is unavailable.
   */
  protected function getS3Client(): ?\Aws\S3\S3Client {
    if ($this->s3fsService === NULL) {
      return NULL;
    }
    if ($this->s3Client === NULL) {
      $config = $this->configFactory->get('s3fs.settings');
      $this->s3Client = $this->s3fsService->getAmazonS3Client([
        'bucket' => $config->get('bucket'),
        'region' => $config->get('region'),
        'hostname' => $config->get('hostname'),
        'use_customhost' => $config->get('use_customhost'),
        'use_https' => $config->get('use_https'),
        'use_path_style_endpoint' => $config->get('use_path_style_endpoint'),
        'disable_cert_verify' => $config->get('disable_cert_verify'),
      ]);
    }
    return $this->s3Client;
  }

  /**
   * Format bytes to human-readable format.
   */
  public function formatBytes(int $bytes): string {
    $units = ['B', 'KB', 'MB', 'GB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= (1 << (10 * $pow));

    return round($bytes, 2) . ' ' . $units[$pow];
  }

}
