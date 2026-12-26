<?php

namespace Drupal\media_album_av_phash\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\media_album_av\Service\DerivativeGenerator;
use Drupal\media_album_s3\Service\RemoteFileStatusService;
use Drupal\node\NodeInterface;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\ImageHash\ImageHasher;
use Intervention\ImageHash\Strategies\DifferenceStrategy;
use Psr\Log\LoggerInterface;

/**
 * Computes and compares perceptual hashes (pHash) of image medias.
 *
 * Hashes are computed from the local "medium" derivative whenever possible
 * (~10 ms per image) instead of the original file (several hundred ms to
 * decode a full-size photo through GD), keeping the load negligible. The
 * resulting 64-bit fingerprints are stored as 16-char hex strings on each
 * media, in the field created by this submodule.
 */
class PerceptualHashService {

  /**
   * Name of the field storing the hex fingerprint on image medias.
   */
  const FIELD_NAME = 'field_media_album_av_phash';

  /**
   * Image style used as the hashing source.
   */
  const HASH_STYLE = 'medium';

  /**
   * Default maximum Hamming distance (out of 64 bits) for two images to be
   * considered visually similar (near-duplicates / burst shots).
   */
  const DEFAULT_SIMILARITY_THRESHOLD = 10;

  /**
   * Bit counts for nibble XOR values (0-15).
   */
  const POPCOUNT = [0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4];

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
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * The S3-aware derivative generator, when media_album_s3 is present.
   *
   * @var \Drupal\media_album_av\Service\DerivativeGenerator|null
   */
  protected $derivativeGenerator;

  /**
   * The authoritative remote file status service, when available.
   *
   * @var \Drupal\media_album_s3\Service\RemoteFileStatusService|null
   */
  protected $remoteFileStatus;

  /**
   * Cached list of image media bundle ids.
   *
   * @var string[]|null
   */
  protected $imageBundles;

  /**
   * Constructs a PerceptualHashService.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, FileSystemInterface $file_system, LoggerInterface $logger, ?DerivativeGenerator $derivative_generator = NULL, ?RemoteFileStatusService $remote_file_status = NULL) {
    $this->entityTypeManager = $entity_type_manager;
    $this->fileSystem = $file_system;
    $this->logger = $logger;
    $this->derivativeGenerator = $derivative_generator;
    $this->remoteFileStatus = $remote_file_status;
  }

  /**
   * Whether the intervention/imagehash library is available.
   */
  public function isAvailable(): bool {
    return class_exists(ImageHasher::class) && class_exists(GdDriver::class);
  }

  /**
   * Returns a configured hasher, or NULL when the library is absent.
   */
  protected function hasher(): ?ImageHasher {
    if (!$this->isAvailable()) {
      return NULL;
    }
    return new ImageHasher(new GdDriver(), new DifferenceStrategy());
  }

  /**
   * Media bundle ids backed by the "image" source plugin.
   *
   * @return string[]
   *   Bundle machine names (e.g. image, media_album_av_photo, photography).
   */
  public function imageBundles(): array {
    if ($this->imageBundles !== NULL) {
      return $this->imageBundles;
    }
    $this->imageBundles = [];
    try {
      foreach ($this->entityTypeManager->getStorage('media_type')->loadMultiple() as $bundle => $media_type) {
        if ($media_type->getSource()->getPluginId() === 'image') {
          $this->imageBundles[] = (string) $bundle;
        }
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Could not list image media bundles: @msg', ['@msg' => $e->getMessage()]);
    }
    return $this->imageBundles;
  }

  /**
   * Computes the perceptual hash of a local image file.
   *
   * @param string $path
   *   Local readable image path.
   *
   * @return string|null
   *   16-char lowercase hex fingerprint, or NULL on failure.
   */
  public function hashLocalFile(string $path): ?string {
    $hasher = $this->hasher();
    if ($hasher === NULL || !is_file($path)) {
      return NULL;
    }
    try {
      return strtolower($hasher->hash($path)->toHex());
    }
    catch (\Throwable $e) {
      $this->logger->warning('Perceptual hashing failed for @path: @msg', [
        '@path' => $path,
        '@msg' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Hamming distance between two hex fingerprints.
   *
   * @param string $a
   *   First fingerprint (hex).
   * @param string $b
   *   Second fingerprint (hex).
   *
   * @return int
   *   Number of differing bits (0 = identical). Invalid or empty input
   *   yields PHP_INT_MAX so such items sort last and never match.
   */
  public static function hammingDistanceHex(string $a, string $b): int {
    $a = strtolower(trim($a));
    $b = strtolower(trim($b));
    if ($a === '' || $b === '' || !ctype_xdigit($a) || !ctype_xdigit($b)) {
      return PHP_INT_MAX;
    }
    if (strlen($a) !== strlen($b)) {
      $max = max(strlen($a), strlen($b));
      $a = str_pad($a, $max, '0', STR_PAD_LEFT);
      $b = str_pad($b, $max, '0', STR_PAD_LEFT);
    }
    $distance = 0;
    $length = strlen($a);
    for ($i = 0; $i < $length; $i++) {
      $distance += self::POPCOUNT[hexdec($a[$i]) ^ hexdec($b[$i])];
    }
    return $distance;
  }

  /**
   * Returns the stored fingerprint of a media, if any.
   */
  public function getMediaHash(MediaInterface $media): ?string {
    if (!$media->hasField(self::FIELD_NAME)) {
      return NULL;
    }
    $value = $media->get(self::FIELD_NAME)->value;
    return (is_string($value) && $value !== '') ? strtolower($value) : NULL;
  }

  /**
   * Computes the fingerprint of a media from its medium derivative.
   *
   * The derivative is preferred (fast local decode). When
   * $generate_derivative is TRUE a missing derivative is generated first
   * (S3-aware through DerivativeGenerator when available) — a one-time
   * cost per image, meant for the batch form. The original file is only
   * decoded when $allow_source_fallback is TRUE.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The image media.
   * @param bool $generate_derivative
   *   Generate the medium derivative if missing.
   * @param bool $allow_source_fallback
   *   Decode the original file if no derivative is available.
   *
   * @return string|null
   *   The hex fingerprint, or NULL when it could not be computed.
   */
  public function computeForMedia(MediaInterface $media, bool $generate_derivative = FALSE, bool $allow_source_fallback = FALSE): ?string {
    $file = $this->sourceFile($media);
    if ($file === NULL) {
      return NULL;
    }
    $source_uri = $file->getFileUri();
    $style = $this->entityTypeManager->getStorage('image_style')->load(self::HASH_STYLE);
    if (!$style) {
      $this->logger->warning('Image style @style not found, cannot hash media @mid.', [
        '@style' => self::HASH_STYLE,
        '@mid' => $media->id(),
      ]);
      return NULL;
    }
    $derivative_uri = $style->buildUri($source_uri);
    $local = $this->localPath($derivative_uri);
    $temp = NULL;
    if ($local === NULL && $generate_derivative) {
      $generated = FALSE;
      if ($this->derivativeGenerator !== NULL) {
        $generated = $this->derivativeGenerator->generate($style, $source_uri, $derivative_uri);
      }
      else {
        try {
          $generated = $style->createDerivative($source_uri, $derivative_uri);
        }
        catch (\Throwable $e) {
          $this->logger->warning('Derivative generation failed for media @mid: @msg', [
            '@mid' => $media->id(),
            '@msg' => $e->getMessage(),
          ]);
        }
      }
      if ($generated) {
        $this->remoteFileStatus?->invalidate($derivative_uri);
        $local = $this->localPath($derivative_uri);
        if ($local === NULL) {
          $temp = $this->copyToTemp($derivative_uri);
          $local = $temp;
        }
      }
    }
    if ($local === NULL && $allow_source_fallback) {
      $source_local = $this->localPath($source_uri);
      if ($source_local !== NULL) {
        $local = $source_local;
      }
      else {
        $temp = $this->copyToTemp($source_uri);
        $local = $temp;
      }
    }
    if ($local === NULL) {
      return NULL;
    }
    $hash = $this->hashLocalFile($local);
    if ($temp !== NULL && is_file($temp)) {
      @unlink($temp);
    }
    return $hash;
  }

  /**
   * Computes the fingerprint of a media and stores it on the media.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The image media.
   * @param bool $generate_derivative
   *   Generate the medium derivative if missing.
   * @param bool $allow_source_fallback
   *   Decode the original file if no derivative is available.
   *
   * @return string|null
   *   The stored (or newly computed) fingerprint.
   */
  public function computeAndStore(MediaInterface $media, bool $generate_derivative = FALSE, bool $allow_source_fallback = FALSE): ?string {
    if (!$media->hasField(self::FIELD_NAME)) {
      return NULL;
    }
    $current = $this->getMediaHash($media);
    $hash = $this->computeForMedia($media, $generate_derivative, $allow_source_fallback);
    if ($hash === NULL) {
      return $current;
    }
    if ($hash !== $current) {
      try {
        $media->set(self::FIELD_NAME, $hash);
        $media->save();
      }
      catch (\Throwable $e) {
        $this->logger->warning('Could not store perceptual hash on media @mid: @msg', [
          '@mid' => $media->id(),
          '@msg' => $e->getMessage(),
        ]);
      }
    }
    return $hash;
  }

  /**
   * Orders ids by visual similarity (greedy nearest-neighbour chain).
   *
   * @deprecated Replaced by clusterIdsBySimilarity() for the light table
   *   highlighting (similar images are marked, not reordered). Kept for
   *   backward compatibility only.
   */
  public function orderIdsBySimilarity(array $hashes, array $initial_order): array {
    @trigger_error(__METHOD__ . '() is deprecated in media_album_av_phash:2.0.0 and is removed from media_album_av_phash:3.0.0. Use ' . __CLASS__ . '::chainIdsBySimilarity() instead.', E_USER_DEPRECATED);
    return $this->chainIdsBySimilarity($hashes, $initial_order);
  }

  /**
   * Orders ids by visual similarity (greedy nearest-neighbour chain).
   *
   * Starts from the first id of the initial order that has a fingerprint,
   * then repeatedly appends the still-unused fingerprint closest to the
   * last one (Hamming distance; ties keep the initial order). Ids without
   * a fingerprint are appended last, in their initial order.
   *
   * This is the ordering primitive used by reorderNodeBySimilarity(); for
   * the light table highlighting prefer clusterIdsBySimilarity(), which
   * marks similar images instead of reordering them.
   *
   * @param array $hashes
   *   Map of id => hex fingerprint (or NULL/empty when unknown).
   * @param array $initial_order
   *   Ids in their current order (also defines tie-breaking).
   *
   * @return array
   *   The ids in similarity order.
   */
  public function chainIdsBySimilarity(array $hashes, array $initial_order): array {
    $order = array_values(array_unique(array_merge($initial_order, array_keys($hashes))));
    $position = array_flip($order);
    $with_hash = [];
    $without_hash = [];
    foreach ($order as $id) {
      $hash = $hashes[$id] ?? NULL;
      if (is_string($hash) && $hash !== '') {
        $with_hash[$id] = strtolower($hash);
      }
      else {
        $without_hash[] = $id;
      }
    }
    if ($with_hash === []) {
      return $order;
    }
    $ordered = [];
    $current = array_key_first($with_hash);
    $ordered[] = $current;
    unset($with_hash[$current]);
    while ($with_hash !== []) {
      $best_id = NULL;
      $best_distance = PHP_INT_MAX;
      $best_position = PHP_INT_MAX;
      foreach ($with_hash as $candidate => $candidate_hash) {
        $distance = self::hammingDistanceHex($hashes[$current], $candidate_hash);
        if ($distance < $best_distance || ($distance === $best_distance && $position[$candidate] < $best_position)) {
          $best_id = $candidate;
          $best_distance = $distance;
          $best_position = $position[$candidate];
        }
      }
      $ordered[] = $best_id;
      $current = $best_id;
      unset($with_hash[$best_id]);
    }
    return array_merge($ordered, $without_hash);
  }

  /**
   * Groups ids into clusters of visually similar images.
   *
   * Two ids are linked when the Hamming distance between their fingerprints
   * does not exceed $threshold; clusters are the connected components of
   * that graph (union-find), so a chain A~B~C forms one cluster even when
   * A and C are slightly further apart — the expected behaviour for burst
   * shots. Only clusters of at least two ids are returned, numbered from 1
   * in order of first appearance in $initial_order; ids inside a cluster
   * keep that order. Ids without a fingerprint are never clustered.
   *
   * This is the highlighting primitive used by the light table: unlike
   * orderIdsBySimilarity() it never changes the album order, it only tells
   * the caller which medias should receive the same visual mark (same
   * frame colour / same cluster number).
   *
   * @param array $hashes
   *   Map of id => hex fingerprint (or NULL/empty when unknown).
   * @param array $initial_order
   *   Ids in their current (display) order.
   * @param int $threshold
   *   Maximum Hamming distance for a similarity link (clamped to 0..64).
   *
   * @return array
   *   List of ['number' => int, 'ids' => int[]] clusters.
   */
  public function clusterIdsBySimilarity(array $hashes, array $initial_order, int $threshold = self::DEFAULT_SIMILARITY_THRESHOLD): array {
    $threshold = max(0, min(64, $threshold));
    $order = array_values(array_unique(array_merge($initial_order, array_keys($hashes))));
    $hashed = [];
    foreach ($order as $id) {
      $hash = $hashes[$id] ?? NULL;
      if (is_string($hash) && $hash !== '') {
        $hashed[$id] = strtolower($hash);
      }
    }
    if (count($hashed) < 2) {
      return [];
    }
    // Union-find over the hashed ids.
    $parent = [];
    foreach (array_keys($hashed) as $id) {
      $parent[$id] = $id;
    }
    $find = static function ($id) use (&$parent, &$find) {
      while ($parent[$id] !== $id) {
        $parent[$id] = $parent[$parent[$id]];
        $id = $parent[$id];
      }
      return $id;
    };
    $ids = array_keys($hashed);
    $count = count($ids);
    for ($i = 0; $i < $count; $i++) {
      for ($j = $i + 1; $j < $count; $j++) {
        if (self::hammingDistanceHex($hashed[$ids[$i]], $hashed[$ids[$j]]) <= $threshold) {
          $root_i = $find($ids[$i]);
          $root_j = $find($ids[$j]);
          if ($root_i !== $root_j) {
            $parent[$root_j] = $root_i;
          }
        }
      }
    }
    $groups = [];
    foreach ($order as $id) {
      if (isset($hashed[$id])) {
        $groups[$find($id)][] = $id;
      }
    }
    $clusters = [];
    foreach ($groups as $group_ids) {
      if (count($group_ids) >= 2) {
        $clusters[] = [
          'number' => count($clusters) + 1,
          'ids' => array_values($group_ids),
        ];
      }
    }
    return $clusters;
  }

  /**
   * Finds the ids most similar to one target id.
   *
   * @param array $hashes
   *   Map of id => hex fingerprint (or NULL/empty when unknown). Its key
   *   order is used to break distance ties.
   * @param int $target_id
   *   Id to search similar images for (excluded from the result).
   * @param int $threshold
   *   Maximum Hamming distance (clamped to 0..64).
   *
   * @return array
   *   Map of id => Hamming distance to the target, sorted by distance
   *   ascending then by $hashes key order. Empty when the target has no
   *   fingerprint or no other id is within the threshold.
   */
  public function findSimilarIds(array $hashes, int $target_id, int $threshold = self::DEFAULT_SIMILARITY_THRESHOLD): array {
    $threshold = max(0, min(64, $threshold));
    $target_hash = $hashes[$target_id] ?? NULL;
    if (!is_string($target_hash) || $target_hash === '') {
      return [];
    }
    $position = [];
    $result = [];
    foreach (array_keys($hashes) as $index => $id) {
      $position[$id] = $index;
      if ((int) $id === $target_id) {
        continue;
      }
      $hash = $hashes[$id] ?? NULL;
      if (!is_string($hash) || $hash === '') {
        continue;
      }
      $distance = self::hammingDistanceHex(strtolower($target_hash), strtolower($hash));
      if ($distance <= $threshold) {
        $result[$id] = $distance;
      }
    }
    uksort($result, static function ($a, $b) use ($result, $position) {
      return ($result[$a] <=> $result[$b]) ?: (($position[$a] ?? 0) <=> ($position[$b] ?? 0));
    });
    return $result;
  }

  /**
   * Loads the media ids of an album node together with their fingerprints.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The album node.
   * @param bool $compute_missing
   *   Compute (and store) fingerprints for medias that have none yet.
   *
   * @return array
   *   'field' (string|null), 'ids' (int[], display order), 'hashes'
   *   (id => ?string), 'computed' (int) and 'missing' (int, still without
   *   fingerprint after this run).
   */
  protected function loadNodeMediaHashes(NodeInterface $node, bool $compute_missing): array {
    $data = [
      'field' => $this->findMediaReferenceField($node),
      'ids' => [],
      'hashes' => [],
      'computed' => 0,
      'missing' => 0,
    ];
    if ($data['field'] === NULL) {
      return $data;
    }
    foreach ($node->get($data['field'])->getValue() as $item) {
      if (!empty($item['target_id'])) {
        $data['ids'][] = (int) $item['target_id'];
      }
    }
    if ($data['ids'] === []) {
      return $data;
    }
    $medias = $this->entityTypeManager->getStorage('media')->loadMultiple($data['ids']);
    foreach ($data['ids'] as $mid) {
      $hash = isset($medias[$mid]) ? $this->getMediaHash($medias[$mid]) : NULL;
      if ($hash === NULL && $compute_missing && isset($medias[$mid])) {
        $hash = $this->computeAndStore($medias[$mid], TRUE, FALSE);
        if ($hash !== NULL) {
          $data['computed']++;
        }
      }
      $data['hashes'][$mid] = $hash;
      if ($hash === NULL) {
        $data['missing']++;
      }
    }
    return $data;
  }

  /**
   * Clusters the medias of an album node by visual similarity.
   *
   * The album order is never modified: the returned clusters only tell the
   * caller which medias should be highlighted with the same mark.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The album node.
   * @param int $threshold
   *   Maximum Hamming distance for a similarity link.
   * @param bool $compute_missing
   *   Compute (and store) fingerprints for medias that have none yet.
   *
   * @return array
   *   Summary: success, total, computed, missing, threshold, clusters
   *   (see clusterIdsBySimilarity()), grouped (number of medias in a
   *   cluster), message.
   */
  public function highlightNodeSimilarities(NodeInterface $node, int $threshold = self::DEFAULT_SIMILARITY_THRESHOLD, bool $compute_missing = TRUE): array {
    $threshold = max(0, min(64, $threshold));
    $summary = [
      'success' => FALSE,
      'total' => 0,
      'computed' => 0,
      'missing' => 0,
      'threshold' => $threshold,
      'clusters' => [],
      'grouped' => 0,
      'message' => '',
    ];
    $data = $this->loadNodeMediaHashes($node, $compute_missing);
    if ($data['field'] === NULL) {
      $summary['message'] = 'No media reference field found on this node.';
      return $summary;
    }
    $summary['total'] = count($data['ids']);
    $summary['computed'] = $data['computed'];
    $summary['missing'] = $data['missing'];
    if ($data['ids'] === []) {
      $summary['success'] = TRUE;
      $summary['message'] = 'This album contains no media.';
      return $summary;
    }
    $summary['clusters'] = $this->clusterIdsBySimilarity($data['hashes'], $data['ids'], $threshold);
    foreach ($summary['clusters'] as $cluster) {
      $summary['grouped'] += count($cluster['ids']);
    }
    $summary['success'] = TRUE;
    $summary['message'] = $summary['clusters'] === []
      ? 'No similar images found in this album.'
      : sprintf('%d similar group(s), %d medias concerned.', count($summary['clusters']), $summary['grouped']);
    return $summary;
  }

  /**
   * Finds, inside an album, the medias similar to a given one.
   *
   * Returns the cluster containing the target media (with the same
   * numbering as a whole-album highlighting, so the visual mark is
   * identical), plus the direct Hamming distance to the target for each
   * similar media. The album order is never modified.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The album node.
   * @param int $target_id
   *   Media id to search similar images for.
   * @param int $threshold
   *   Maximum Hamming distance for a similarity link.
   * @param bool $compute_missing
   *   Compute (and store) fingerprints for medias that have none yet.
   *
   * @return array
   *   Summary: success, found (target attached to the album), total,
   *   computed, missing, threshold, target_id, clusters (at most one,
   *   the target's), similar (id => distance), message.
   */
  public function findSimilarInNode(NodeInterface $node, int $target_id, int $threshold = self::DEFAULT_SIMILARITY_THRESHOLD, bool $compute_missing = TRUE): array {
    $threshold = max(0, min(64, $threshold));
    $summary = [
      'success' => FALSE,
      'found' => FALSE,
      'total' => 0,
      'computed' => 0,
      'missing' => 0,
      'threshold' => $threshold,
      'target_id' => $target_id,
      'clusters' => [],
      'similar' => [],
      'message' => '',
    ];
    $data = $this->loadNodeMediaHashes($node, $compute_missing);
    if ($data['field'] === NULL) {
      $summary['message'] = 'No media reference field found on this node.';
      return $summary;
    }
    $summary['total'] = count($data['ids']);
    $summary['computed'] = $data['computed'];
    $summary['missing'] = $data['missing'];
    if (!in_array($target_id, $data['ids'], TRUE)) {
      $summary['message'] = 'Media is not attached to this album.';
      return $summary;
    }
    $summary['found'] = TRUE;
    $summary['success'] = TRUE;
    if (($data['hashes'][$target_id] ?? NULL) === NULL) {
      $summary['message'] = 'This media has no perceptual fingerprint yet (run the batch computation first).';
      return $summary;
    }
    $summary['similar'] = $this->findSimilarIds($data['hashes'], $target_id, $threshold);
    if ($summary['similar'] === []) {
      $summary['message'] = 'No image similar to this media in this album.';
      return $summary;
    }
    foreach ($this->clusterIdsBySimilarity($data['hashes'], $data['ids'], $threshold) as $cluster) {
      if (in_array($target_id, $cluster['ids'], TRUE)) {
        $summary['clusters'] = [$cluster];
        break;
      }
    }
    $summary['message'] = sprintf('%d image(s) similar to media %d.', count($summary['similar']), $target_id);
    return $summary;
  }

  /**
   * Loads stored fingerprints of all image medias in the library.
   *
   * Only medias whose bundle carries the hash field are considered.
   * Optionally computes missing fingerprints first (expensive on large
   * libraries: one derivative generation per missing media), and/or
   * restricts the scan to medias carrying a given directory term
   * (media_drop context without album: the deposit directory).
   *
   * @param bool $compute_missing
   *   Compute (and store) fingerprints for medias that have none yet.
   * @param int|null $directory_term_id
   *   When set, only medias tagged with this directory term are scanned.
   *
   * @return array
   *   'hashes' (mid => hex), 'total' (image medias scanned),
   *   'missing' (still without fingerprint), 'computed' (newly computed).
   */
  protected function getLibraryHashes(bool $compute_missing = FALSE, ?int $directory_term_id = NULL): array {
    $result = [
      'hashes' => [],
      'total' => 0,
      'missing' => 0,
      'computed' => 0,
    ];
    $storage = $this->entityTypeManager->getStorage('media');
    foreach ($this->imageBundles() as $bundle) {
      $query = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('bundle', $bundle);
      if ($directory_term_id !== NULL && $directory_term_id > 0) {
        $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('media', $bundle);
        if (!isset($definitions['directory'])) {
          continue;
        }
        $query->condition('directory.target_id', $directory_term_id);
      }
      $mids = $query->execute();
      if (!$mids) {
        continue;
      }
      foreach ($storage->loadMultiple($mids) as $mid => $media) {
        if (!$media->hasField(self::FIELD_NAME)) {
          continue;
        }
        $result['total']++;
        $hash = $this->getMediaHash($media);
        if ($hash === NULL && $compute_missing) {
          $hash = $this->computeAndStore($media, TRUE, FALSE);
          if ($hash !== NULL) {
            $result['computed']++;
          }
        }
        if ($hash === NULL) {
          $result['missing']++;
        }
        else {
          $result['hashes'][(int) $mid] = $hash;
        }
      }
    }
    return $result;
  }

  /**
   * Finds medias similar to a target across the whole media library.
   *
   * Library-wide counterpart of findSimilarInNode() for contexts with
   * no album (media_drop deposits not yet sent to an album). Only
   * stored fingerprints are compared, except for the target itself,
   * whose fingerprint is computed on demand when missing and
   * $compute_missing_target is TRUE (one derivative generation max).
   * The returned cluster keeps the usual representation: number 1,
   * target first, then similar medias by ascending distance.
   *
   * @param int $target_id
   *   Media id to search similar images for.
   * @param int $threshold
   *   Maximum Hamming distance.
   * @param bool $compute_missing_target
   *   Compute the target fingerprint if it has none yet.
   * @param int|null $directory_term_id
   *   Restrict the search to medias carrying this directory term.
   *
   * @return array
   *   Summary: success, found, target_id, threshold, total (image
   *   medias scanned), with_hash, missing, computed, clusters (at most
   *   one), similar (id => distance), message.
   */
  public function findSimilarInLibrary(int $target_id, int $threshold = self::DEFAULT_SIMILARITY_THRESHOLD, bool $compute_missing_target = TRUE, ?int $directory_term_id = NULL): array {
    $threshold = max(0, min(64, $threshold));
    $summary = [
      'success' => FALSE,
      'found' => FALSE,
      'target_id' => $target_id,
      'threshold' => $threshold,
      'total' => 0,
      'with_hash' => 0,
      'missing' => 0,
      'computed' => 0,
      'clusters' => [],
      'similar' => [],
      'message' => '',
    ];
    $media = $this->entityTypeManager->getStorage('media')->load($target_id);
    if (!$media || !$media->hasField(self::FIELD_NAME)) {
      $summary['message'] = 'Media not found or not an image media.';
      return $summary;
    }
    $summary['found'] = TRUE;
    $summary['success'] = TRUE;

    $library = $this->getLibraryHashes(FALSE, $directory_term_id);
    $hashes = $library['hashes'];
    $summary['total'] = $library['total'];
    $summary['missing'] = $library['missing'];

    if (!isset($hashes[$target_id])) {
      if (!$compute_missing_target) {
        $summary['message'] = 'This media has no perceptual fingerprint yet (run the batch computation first).';
        return $summary;
      }
      $hash = $this->computeAndStore($media, TRUE, FALSE);
      if ($hash === NULL) {
        $summary['message'] = 'Could not compute the fingerprint of this media.';
        return $summary;
      }
      $hashes[$target_id] = $hash;
      $summary['computed'] = 1;
      $summary['missing'] = max(0, $summary['missing'] - 1);
    }
    $summary['with_hash'] = count($hashes);

    $summary['similar'] = $this->findSimilarIds($hashes, $target_id, $threshold);
    if ($summary['similar'] === []) {
      $summary['message'] = 'No image similar to this media in the library.';
      return $summary;
    }
    $summary['clusters'] = [[
      'number' => 1,
      'ids' => array_merge([$target_id], array_keys($summary['similar'])),
    ]];
    $summary['message'] = sprintf('%d image(s) similar to media %d in the library.', count($summary['similar']), $target_id);
    $this->logger->debug('phash findSimilarInLibrary: target=@target threshold=@threshold total=@total with_hash=@with missing=@missing computed=@computed similar=@similar', [
      '@target' => $target_id,
      '@threshold' => $threshold,
      '@total' => $summary['total'],
      '@with' => $summary['with_hash'],
      '@missing' => $summary['missing'],
      '@computed' => $summary['computed'],
      '@similar' => count($summary['similar']),
    ]);
    return $summary;
  }

  /**
   * Clusters the whole media library by visual similarity.
   *
   * Library-wide counterpart of highlightNodeSimilarities() for
   * contexts with no album. By default only stored fingerprints are
   * clustered — computing every missing fingerprint synchronously in
   * an AJAX request would not scale; the batch form / queue fill them.
   *
   * @param int $threshold
   *   Maximum Hamming distance.
   * @param int|null $directory_term_id
   *   Restrict clustering to medias carrying this directory term.
   *
   * @return array
   *   Summary: success, total, with_hash, missing, threshold, clusters,
   *   grouped, message.
   */
  public function clusterLibrarySimilarities(int $threshold = self::DEFAULT_SIMILARITY_THRESHOLD, ?int $directory_term_id = NULL): array {
    $threshold = max(0, min(64, $threshold));
    $library = $this->getLibraryHashes(FALSE, $directory_term_id);
    $clusters = $this->clusterIdsBySimilarity($library['hashes'], array_keys($library['hashes']), $threshold);
    $grouped = 0;
    foreach ($clusters as $cluster) {
      $grouped += count($cluster['ids']);
    }
    $this->logger->debug('phash clusterLibrarySimilarities: threshold=@threshold total=@total with_hash=@with missing=@missing clusters=@clusters grouped=@grouped', [
      '@threshold' => $threshold,
      '@total' => $library['total'],
      '@with' => count($library['hashes']),
      '@missing' => $library['missing'],
      '@clusters' => count($clusters),
      '@grouped' => $grouped,
    ]);
    return [
      'success' => TRUE,
      'total' => $library['total'],
      'with_hash' => count($library['hashes']),
      'missing' => $library['missing'],
      'threshold' => $threshold,
      'clusters' => $clusters,
      'grouped' => $grouped,
      'message' => $clusters === []
        ? 'No similar images found in the library.'
        : sprintf('%d similar group(s), %d medias concerned.', count($clusters), $grouped),
    ];
  }

  /**
   * Reorders the medias of an album node by visual similarity.
   *
   * @deprecated Replaced by the light table similarity highlighting
   *   (highlightNodeSimilarities() / findSimilarInNode()), which marks
   *   similar images without modifying the album order. Kept for
   *   backward compatibility only.
   *
   * The order is the delta order of the node's media reference field —
   * exactly what the light table drag & drop persists.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The album node.
   * @param bool $compute_missing
   *   Compute (and store) fingerprints for medias that have none yet.
   *
   * @return array
   *   Summary: success, changed, total, computed, missing (remaining
   *   without fingerprint after this run), message.
   */
  public function reorderNodeBySimilarity(NodeInterface $node, bool $compute_missing): array {
    $summary = [
      'success' => FALSE,
      'changed' => FALSE,
      'total' => 0,
      'computed' => 0,
      'missing' => 0,
      'message' => '',
    ];
    $data = $this->loadNodeMediaHashes($node, $compute_missing);
    if ($data['field'] === NULL) {
      $summary['message'] = 'No media reference field found on this node.';
      return $summary;
    }
    $ids = $data['ids'];
    $summary['total'] = count($ids);
    $summary['computed'] = $data['computed'];
    $summary['missing'] = $data['missing'];
    if ($ids === []) {
      $summary['success'] = TRUE;
      $summary['message'] = 'This album contains no media.';
      return $summary;
    }
    $ordered = $this->chainIdsBySimilarity($data['hashes'], $ids);
    if ($ordered === $ids) {
      $summary['success'] = TRUE;
      $summary['message'] = 'Order unchanged (already sorted by similarity).';
      return $summary;
    }
    $values = array_map(static fn($target_id) => ['target_id' => $target_id], $ordered);
    $node->set($data['field'], $values);
    $node->save();
    $summary['success'] = TRUE;
    $summary['changed'] = TRUE;
    $summary['message'] = sprintf('Reordered %d medias by visual similarity.', count($ordered));
    return $summary;
  }

  /**
   * Finds the media reference field of a node, if any.
   *
   * Mirrors MediaOrderService/MediaTrait semantics (including the custom
   * media_album_media_reference field type).
   */
  public function findMediaReferenceField(NodeInterface $node): ?string {
    foreach ($node->getFieldDefinitions() as $field_name => $definition) {
      $type = $definition->getType();
      if (($type === 'entity_reference' || $type === 'media_album_media_reference') && $definition->getSetting('target_type') === 'media') {
        return $field_name;
      }
    }
    return NULL;
  }

  /**
   * Returns the source file entity of an image media, if readable.
   */
  protected function sourceFile(MediaInterface $media): ?FileInterface {
    $source_field = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
    if ($source_field === NULL || !$media->hasField($source_field)) {
      return NULL;
    }
    $file = $media->get($source_field)->entity;
    if (!$file instanceof FileInterface) {
      return NULL;
    }
    $mime = (string) $file->getMimeType();
    return str_starts_with($mime, 'image/') ? $file : NULL;
  }

  /**
   * Returns the local path of a URI when it is a real local file.
   */
  protected function localPath(string $uri): ?string {
    try {
      $real = $this->fileSystem->realpath($uri);
    }
    catch (\Throwable $e) {
      return NULL;
    }
    return ($real !== NULL && $real !== FALSE && is_file($real)) ? $real : NULL;
  }

  /**
   * Copies a (small) derivative URI to a local temporary file.
   *
   * @return string|null
   *   The temporary path (caller must unlink), or NULL on failure.
   */
  protected function copyToTemp(string $uri): ?string {
    $temp = @tempnam(sys_get_temp_dir(), 'phash_');
    if ($temp === FALSE) {
      return NULL;
    }
    try {
      $source = @fopen($uri, 'rb');
      if ($source === FALSE) {
        @unlink($temp);
        return NULL;
      }
      $dest = @fopen($temp, 'wb');
      if ($dest === FALSE) {
        fclose($source);
        @unlink($temp);
        return NULL;
      }
      stream_copy_to_stream($source, $dest);
      fclose($source);
      fclose($dest);
      return is_file($temp) && filesize($temp) > 0 ? $temp : NULL;
    }
    catch (\Throwable $e) {
      @unlink($temp);
      return NULL;
    }
  }

}
