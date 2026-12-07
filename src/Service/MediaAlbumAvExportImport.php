<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\State\StateInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\media_album_av_common\Service\MediaSaver;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Psr\Log\LoggerInterface;

/**
 * Exports and imports album AV packages.
 *
 * An export package is a directory containing:
 * - manifest.json: album fields, taxonomy terms (by path), medias with their
 *   attributes (directory, event, author, category, description, title...).
 * - files/: the source files and thumbnails, referenced by relative path.
 *
 * On import, missing taxonomy terms are recreated from their path, files are
 * copied to the target scheme, and medias + album node are recreated.
 */
class MediaAlbumAvExportImport {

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
   * Ensures a directory URI exists and is writable.
   *
   * Uses the Drupal file_system prepareDirectory() API with CREATE_DIRECTORY,
   * which recursively creates all needed parent directories. Falls back gracefully.
   *
   * @param string $directory_uri
   *   Directory URI (ex: private://album-export/foo).
   *
   * @return bool
   *   TRUE if the directory exists and is writable.
   */
  protected function ensureDirectory(string $directory_uri): bool {
    $copy = $directory_uri;
    return $this->fileSystem->prepareDirectory($copy, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
  }

  /**
   * Writes manifest.json atomically (BUG-11).
   *
   * A crash / disk-full / invalid UTF-8 must never leave a truncated manifest
   * that the import would later reject: write to a sibling temp file, fsync
   * via LOCK_EX, then rename over the target.
   *
   * @param string $destination
   *   Package directory URI.
   * @param array $manifest
   *   Manifest data.
   *
   * @return bool
   *   TRUE on success.
   */
  protected function writeManifest(string $destination, array $manifest): bool {
    $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === FALSE) {
      $this->logger->error('Could not encode manifest for @dir: @error', [
        '@dir' => $destination,
        '@error' => json_last_error_msg(),
      ]);
      return FALSE;
    }
    $path = $destination . '/manifest.json';
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
    // Pas de LOCK_EX ici : les stream wrappers Drupal (private://, s3fs) ne
    // supportent pas flock(), ce qui faisait échouer l'écriture et donc la
    // création de l'archive (plus aucune section de téléchargement).
    // L'atomicité est garantie par le rename ci-dessous.
    if (@file_put_contents($tmp, $json) === FALSE) {
      // Repli : écriture directe (ancien comportement) si le fichier
      // temporaire ne peut pas être créé.
      if (@file_put_contents($path, $json) === FALSE) {
        $this->logger->error('Could not write manifest @path.', ['@path' => $path]);
        return FALSE;
      }
      return TRUE;
    }
    if (!@rename($tmp, $path)) {
      // Certains stream wrappers (s3fs) ne supportent pas rename atomique.
      if (!@copy($tmp, $path)) {
        $this->logger->error('Could not move manifest @tmp to @path.', ['@tmp' => $tmp, '@path' => $path]);
        @unlink($tmp);
        return FALSE;
      }
      @unlink($tmp);
    }
    return TRUE;
  }

  /**
   * The state service (export history).
   *
   * @var \Drupal\Core\State\StateInterface
   */
  protected $state;

  /**
   * State key holding the export history.
   */
  const EXPORT_HISTORY_KEY = 'media_album_av.export_history';

  /**
   * Lock name protecting the export history read-modify-write.
   */
  const HISTORY_LOCK = 'media_album_av.export_history';

  /**
   * Base directory for all exports (downloadable via controller).
   */
  const EXPORT_BASE_URI = 'private://album-export';

  /**
   * Schemes allowed for import staging (upload + reassembly + extraction).
   *
   * temporary:// = /tmp (souvent un tmpfs de quelques Go, partagé avec
   * PHP-FPM PrivateTmp) ; private:// = disque, quasi illimité.
   */
  const STAGING_SCHEMES = ['temporary', 'private'];

  /**
   * Default staging scheme for imports.
   */
  const DEFAULT_STAGING_SCHEME = 'private';

  /**
   * Resolves the staging scheme for import work dirs.
   *
   * @param string|null $scheme
   *   Requested scheme ('private', 'temporary') or NULL for default.
   *
   * @return string
   *   'private' or 'temporary'.
   */
  public static function resolveStagingScheme(?string $scheme): string {
    return in_array($scheme, self::STAGING_SCHEMES, TRUE) ? $scheme : self::DEFAULT_STAGING_SCHEME;
  }

  /**
   * Returns the staging base URI for import work dirs.
   *
   * @param string|null $scheme
   *   Requested scheme or NULL for default.
   *
   * @return string
   *   Ex: 'private://album-import' or 'temporary://album-import'.
   */
  public static function stagingBaseUri(?string $scheme = NULL): string {
    return self::resolveStagingScheme($scheme) . '://album-import';
  }

  /**
   * Constructs a MediaAlbumAvExportImport object.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, FileSystemInterface $file_system, LoggerInterface $logger, ?StateInterface $state = NULL) {
    $this->entityTypeManager = $entity_type_manager;
    $this->fileSystem = $file_system;
    $this->logger = $logger;
    $this->state = $state ?? \Drupal::state();
  }

/**
   * Prepares the export manifest skeleton for an album node.
   *
   * @param int $nid
   *   Album node ID.
   * @param string $destination
   *   Destination directory URI.
   *
   * @return array{
   *   version: int,
   *   nid: int,
   *   album: array<string, mixed>,
   *   terms: array<string>,
   *   term_paths: array<int, string>,
   *   mids: array<int>,
   *   medias: array,
   *   destination: string,
   *   files: array,
   *   parts: int
   * }|null
   *   Manifest skeleton with album, terms and media IDs, or NULL on failure.
   */
  public function prepareExport(int $nid, string $destination): ?array {
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface || $node->bundle() !== 'media_album_av') {
      return NULL;
    }

    $files_dir = $destination . '/files';
    if (!$this->ensureDirectory($destination) || !$this->ensureDirectory($files_dir)) {
      $this->logger->error('Could not create export directory @dir.', ['@dir' => $destination]);
      return NULL;
    }

    $term_paths = [];
    foreach ($this->collectTermIds($node) as $tid) {
      $path = $this->getTermPath($tid);
      if ($path !== NULL) {
        $term_paths[$tid] = $path;
      }
    }

    $mids = [];
    foreach ($node->get('field_media_album_av_media')->referencedEntities() as $media) {
      if (!$media instanceof MediaInterface) {
        continue;
      }
      $mids[] = (int) $media->id();
      foreach ($this->collectTermIds($media) as $tid) {
        if (!isset($term_paths[$tid])) {
          $path = $this->getTermPath($tid);
          if ($path !== NULL) {
            $term_paths[$tid] = $path;
          }
        }
      }
    }

    return [
      'version' => 1,
      'nid' => $nid,
      'album' => $this->exportNodeFields($node),
      'terms' => array_values($term_paths),
      'term_paths' => $term_paths,
      'mids' => $mids,
      'medias' => [],
      'destination' => $destination,
    ];
  }

  /**
   * Exports a single media into a prepared manifest (batch-friendly).
   *
   * @param array $manifest
   *   Manifest skeleton from prepareExport(), passed by reference.
   * @param int $mid
   *   Media ID.
   *
   * @return array
   *   Statistics: medias, files, errors.
   */
  public function exportSingleMedia(array &$manifest, int $mid): array {
    $result = ['medias' => 0, 'files' => 0, 'errors' => 0];
    $media = $this->entityTypeManager->getStorage('media')->load($mid);
    if (!$media instanceof MediaInterface) {
      $result['errors']++;
      return $result;
    }

    // If no_files is set in the manifest, skip copying actual source/thumbnail
    // files but still export the media metadata (fields, taxonomy, etc.).
    $no_files = $manifest['no_files'] ?? FALSE;
    $entry = $this->exportMedia($media, $manifest['destination'] . '/files', $manifest['term_paths'] ?? [], $no_files);
    if ($entry === NULL) {
      $result['errors']++;
      return $result;
    }

    $manifest['medias'][] = $entry;
    $result['medias']++;
    // Don't count file copies when no_files is set.
    if (!$no_files) {
      $result['files'] += count($entry['files']);
    }
    return $result;
  }

  /**
   * Finalizes an export: writes the manifest and creates the archive.
   *
   * @param array{
   *   version: int,
   *   nid: int,
   *   album: array<string, mixed>,
   *   terms: array<string>,
   *   term_paths: array<int, string>,
   *   mids: array<int>,
   *   medias: array,
   *   destination: string,
   *   files: array,
   *   parts: int
   * } $manifest
   *   Manifest built by prepareExport() + exportSingleMedia().
   * @param int $part_size
   *   Optional split size in bytes. 0 = single .zip archive. When > 0 and the
   *   archive is bigger than this size, it is split into
   *   <name>.zip.part1, .part2, ... (binary split, reassemblable with
   *   combineArchiveParts() or `cat *.part* > archive.zip`). Each part is
   *   downloaded separately through the export-download controller, which
   *   solves both the "several GB download" issue (resume per part, no PHP
   *   memory/timeout blowup) and the temporary:// issue (parts live under
   *   private://album-export, streamed by Drupal).
   *
   * @return array{
   *   terms: int,
   *   archive: string|null,
   *   archives: array<string>,
   *   multipart: bool,
   *   part_size: int
   * }
   *   Statistics: terms, archive (first URI for BC), archives (all URIs),
   *   multipart (bool), part_size.
   */
  public function finalizeExport(array $manifest, int $part_size = 0): array {
    $destination = $manifest['destination'];
    $nid = $manifest['nid'] ?? 0;
    unset($manifest['term_paths'], $manifest['mids'], $manifest['destination']);
    $this->writeManifest($destination, $manifest);
    $archive = $this->createArchive($destination);
    $archives = $archive !== NULL ? [$archive] : [];
    $multipart = FALSE;
    if ($archive !== NULL && $part_size > 0) {
      $parts = $this->splitArchive($archive, $part_size);
      if (count($parts) > 1) {
        $archives = $parts;
        $multipart = TRUE;
      }
    }
    // Enregistrer dans l'historique (pour purge cron + remplacement par album).
    if (!empty($archives)) {
      $this->recordExport((int) $nid, $destination, $archives);
    }
    return [
      'terms' => count($manifest['terms'] ?? []),
      'archive' => $archives[0] ?? NULL,
      'archives' => $archives,
      'multipart' => $multipart,
      'part_size' => $part_size,
    ];
  }

  /**
   * Records an export in the history (state).
   *
   * @param int $nid
   *   Exported album node ID.
   * @param string $destination
   *   Package directory URI.
   * @param string[] $archives
   *   Archive URIs produced for this export.
   */
  public function recordExport(int $nid, string $destination, array $archives): void {
    // BUG-7 : read-modify-write du State => verrou pour éviter la perte
    // d'entrées quand deux exports se terminent en parallèle.
    $lock = \Drupal::lock();
    if (!$lock->acquire(self::HISTORY_LOCK, 30)) {
      $this->logger->warning('Could not acquire export history lock to record album @nid.', ['@nid' => $nid]);
      return;
    }
    try {
      $history = $this->state->get(self::EXPORT_HISTORY_KEY, []);
      $history[] = [
        'nid' => $nid,
        'destination' => $destination,
        'archives' => array_values($archives),
        'created' => \Drupal::time()->getRequestTime(),
      ];
      $this->state->set(self::EXPORT_HISTORY_KEY, $history);
    }
    finally {
      $lock->release(self::HISTORY_LOCK);
    }
  }

  /**
   * Returns the export history.
   *
   * @return array[]
   *   List of ['nid', 'destination', 'archives', 'created'].
   */
  public function getExportHistory(): array {
    return $this->state->get(self::EXPORT_HISTORY_KEY, []);
  }

  /**
   * Deletes a previous export of the same album (same nid).
   *
   * Called when a new export of an album succeeds: the old package becomes
   * useless. Only files tracked in the history are deleted — never anything
   * else.
   *
   * @param int $nid
   *   Album node ID.
   * @param string $except_destination
   *   Destination URI to keep (the fresh export).
   *
   * @return int
   *   Number of history entries removed.
   */
  public function purgePreviousAlbumExports(int $nid, string $except_destination): int {
    // BUG-7 : verrouiller le cycle lecture / suppression / écriture.
    $lock = \Drupal::lock();
    if (!$lock->acquire(self::HISTORY_LOCK, 30)) {
      $this->logger->warning('Could not acquire export history lock to purge album @nid.', ['@nid' => $nid]);
      return 0;
    }
    try {
      $removed = 0;
      $history = $this->state->get(self::EXPORT_HISTORY_KEY, []);
      $kept = [];
      foreach ($history as $entry) {
        if (($entry['nid'] ?? 0) === $nid && ($entry['destination'] ?? '') !== $except_destination) {
          $this->deleteExportPackage($entry);
          $removed++;
        }
        else {
          $kept[] = $entry;
        }
      }
      if ($removed > 0) {
        $this->state->set(self::EXPORT_HISTORY_KEY, $kept);
        $this->logger->info('Purged @count previous export(s) of album @nid.', [
          '@count' => $removed,
          '@nid' => $nid,
        ]);
      }
      return $removed;
    }
    finally {
      $lock->release(self::HISTORY_LOCK);
    }
  }

  /**
   * Deletes all files of one export package tracked in the history.
   *
   * Deletes ONLY:
   * - the package directory (destination + files/ + manifest.json),
   * - the archive URIs listed in the entry (single .zip or .zip.partN).
   * Nothing else on disk is ever touched.
   *
   * @param array $entry
   *   History entry ['destination', 'archives', ...].
   */
  public function deleteExportPackage(array $entry): void {
    $destination = $entry['destination'] ?? '';
    $archives = $entry['archives'] ?? [];

    // 1. Archives listées (garde-fou : sous EXPORT_BASE_URI + extension .zip*).
    foreach ($archives as $archive_uri) {
      if (!$this->isManagedExportUri($archive_uri)) {
        $this->logger->warning('Skipping deletion of untracked URI @uri (not under export base).', ['@uri' => $archive_uri]);
        continue;
      }
      $real = $this->fileSystem->realpath($archive_uri);
      if ($real && is_file($real)) {
        @unlink($real);
      }
    }

    // 2. Dossier du paquet (garde-fou : sous EXPORT_BASE_URI, pas la base).
    if ($this->isManagedExportUri($destination, TRUE)) {
      $real_dir = $this->fileSystem->realpath($destination);
      if ($real_dir && is_dir($real_dir)) {
        $this->fileSystem->deleteRecursive($real_dir);
      }
    }
  }

  /**
   * Checks that a URI is managed by the export system (safe to delete).
   *
   * @param string $uri
   *   URI to check.
   * @param bool $is_dir
   *   TRUE when checking a package directory instead of an archive file.
   *
   * @return bool
   *   TRUE only if the URI is strictly under private://album-export (and, for
   *   files, ends with .zip or .zip.partN).
   */
  protected function isManagedExportUri(string $uri, bool $is_dir = FALSE): bool {
    $base = rtrim(self::EXPORT_BASE_URI, '/') . '/';
    if (strpos($uri, $base) !== 0) {
      return FALSE;
    }
    $relative = substr($uri, strlen($base));
    // Refuser vide, racine, traversée, sous-schemes.
    if ($relative === '' || strpos($relative, '..') !== FALSE || strpos($relative, ':') !== FALSE) {
      return FALSE;
    }
    if (!$is_dir && !preg_match('/\.zip(\.part\d+)?$/', $relative)) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Purges expired exports (cron).
   *
   * Deletes history entries older than $max_age seconds, including all their
   * tracked files. Also cleans orphan package directories (with a manifest.json
   * created by this module) that have no history entry and are older than
   * $max_age.
   *
   * @param int $max_age
   *   Maximum age in seconds (0 = purge everything tracked).
   *
   * @return array
   *   ['entries' => int, 'orphans' => int] removed counts.
   */
  public function purgeExpiredExports(int $max_age): array {
    // BUG-6 : TOCTOU sur l'historique => un seul purge à la fois.
    $lock = \Drupal::lock();
    if (!$lock->acquire(self::HISTORY_LOCK, 30)) {
      $this->logger->warning('Could not acquire export history lock to purge expired exports.');
      return ['entries' => 0, 'orphans' => 0];
    }
    try {
    $now = \Drupal::time()->getRequestTime();
    $removed_entries = 0;
    $removed_orphans = 0;

    $history = $this->state->get(self::EXPORT_HISTORY_KEY, []);
    $kept = [];
    $known_destinations = [];
    foreach ($history as $entry) {
      $created = $entry['created'] ?? $now;
      $known_destinations[$entry['destination'] ?? ''] = TRUE;
      if ($max_age >= 0 && ($now - $created) >= $max_age) {
        $this->deleteExportPackage($entry);
        $removed_entries++;
      }
      else {
        $kept[] = $entry;
      }
    }
    if ($removed_entries > 0) {
      $this->state->set(self::EXPORT_HISTORY_KEY, $kept);
    }

    // Orphelins : dossiers sous la base avec manifest.json du module, sans
    // entrée d'historique, plus vieux que $max_age. Vérification stricte :
    // le manifest doit contenir version + nid + album (signature du module).
    $base_real = $this->fileSystem->realpath(self::EXPORT_BASE_URI);
    if ($base_real && is_dir($base_real)) {
      foreach (scandir($base_real) as $name) {
        if ($name === '.' || $name === '..') {
          continue;
        }
        $candidate = self::EXPORT_BASE_URI . '/' . $name;
        if (isset($known_destinations[$candidate])) {
          continue;
        }
        $real_candidate = $base_real . '/' . $name;
        if (!is_dir($real_candidate)) {
          continue;
        }
        $manifest_path = $real_candidate . '/manifest.json';
        if (!is_file($manifest_path)) {
          continue;
        }
        $manifest = json_decode(@file_get_contents($manifest_path), TRUE);
        if (!is_array($manifest) || !isset($manifest['version'], $manifest['nid'], $manifest['album'])) {
          continue;
        }
        if ($max_age >= 0 && ($now - (int) @filemtime($manifest_path)) < $max_age) {
          continue;
        }
        // Supprimer le dossier orphelin + archives soeurs éventuelles.
        $this->fileSystem->deleteRecursive($real_candidate);
        foreach (glob($real_candidate . '.zip*') ?: [] as $sibling) {
          if (is_file($sibling)) {
            @unlink($sibling);
          }
        }
        $removed_orphans++;
        $this->logger->info('Purged orphan export directory @dir.', ['@dir' => $candidate]);
      }
    }

    if ($removed_entries > 0) {
      $this->logger->info('Purged @count expired export(s).', ['@count' => $removed_entries]);
    }
    return ['entries' => $removed_entries, 'orphans' => $removed_orphans];
    }
    finally {
      $lock->release(self::HISTORY_LOCK);
    }
  }

  /**
   * Prepares an import: extracts the archive and maps taxonomy terms.
   *
   * @param string|array $source
   *   Package directory URI or .zip archive URI, or array of part URIs.
   * @param string|null $staging_scheme
   *   Staging scheme URI.
   *
   * @return array{
   *   source_dir: string,
   *   manifest: array,
   *   tid_map: array<int, int>,
   *   mid_map: array<int, int>,
   *   files: array<string, mixed>,
   * }|null
   *   Import state (source dir, manifest, tid_map), or NULL on failure.
   */
  public function prepareImport(string|array $source, ?string $staging_scheme = NULL): ?array {
    $scheme = self::resolveStagingScheme($staging_scheme);
    // Liste de parts uploadées (multi-part) : les rassembler dans un dossier
    // de travail puis réassembler en .zip avant extraction.
    if (is_array($source)) {
      $source = $this->assembleUploadedParts($source, $scheme);
      if ($source === NULL) {
        return NULL;
      }
    }
    if (is_string($source) && (substr($source, -4) === '.zip' || preg_match('/\.zip\.part\d+$/', $source))) {
      // Archive multi-part : réassembler d'abord (cat part1 part2 ... > .zip).
      if (preg_match('/\.zip\.part\d+$/', $source)) {
        $original = preg_replace('/\.part\d+$/', '', $source);
        $combined = $this->combineArchiveParts($original);
        if ($combined === NULL) {
          return NULL;
        }
        $source = $combined;
      }
      $extract_dir = $scheme . '://album-import-' . time();
      if (!$this->extractArchive($source, $extract_dir)) {
        return NULL;
      }
      $source = $extract_dir;
    }

    $manifest_path = rtrim($source, '/') . '/manifest.json';
    if (!file_exists($manifest_path)) {
      return NULL;
    }

    $manifest = json_decode(file_get_contents($manifest_path), TRUE);
    if (!is_array($manifest) || empty($manifest['album'])) {
      return NULL;
    }

    $tid_map = [];
    $errors = 0;
    foreach ($manifest['terms'] ?? [] as $term_info) {
      $tid = $this->ensureTermByPath($term_info);
      if ($tid !== NULL) {
        $tid_map[$term_info['tid']] = $tid;
      }
      else {
        $errors++;
      }
    }

    return [
      'source' => rtrim($source, '/'),
      'manifest' => $manifest,
      'tid_map' => $tid_map,
      'mid_map' => [],
      'errors' => $errors,
    ];
  }

  /**
   * Imports a single media entry (batch-friendly).
   *
   * @param array $state
   *   Import state from prepareImport(), passed by reference.
   * @param int $index
   *   Index of the media entry in the manifest.
   * @param string $target_scheme
   *   Target scheme for imported files.
   *
   * @return array
   *   Statistics: medias, files, errors.
   */
  public function importSingleMedia(array &$state, int $index, string $target_scheme): array {
    $result = ['medias' => 0, 'files' => 0, 'errors' => 0];
    $entry = $state['manifest']['medias'][$index] ?? NULL;
    if ($entry === NULL) {
      $result['errors']++;
      return $result;
    }

    $media = $this->importMedia($entry, $state['source'] . '/files', $target_scheme, $state['tid_map']);
    if ($media instanceof MediaInterface) {
      $state['mid_map'][$entry['mid']] = $media->id();
      $result['medias']++;
      $result['files'] += count($entry['files'] ?? []);
    }
    else {
      $result['errors']++;
    }

    return $result;
  }

  /**
   * Finalizes an import by recreating the album node.
   *
   * @param array{
   *   source_dir: string,
   *   manifest: array,
   *   tid_map: array<int, int>,
   *   mid_map: array<int, int>,
   *   files: array<string, mixed>,
   * } $state
   *   Import state from prepareImport() + importSingleMedia().
   *
   * @return array{nid: int, errors: int}
   *   Statistics: nid, errors.
   */
  public function finalizeImport(array $state): array {
    $node = $this->importNode($state['manifest']['album'], $state['mid_map'], $state['tid_map'], (int) ($state['manifest']['nid'] ?? 0));
    if ($node instanceof NodeInterface) {
      return ['nid' => $node->id(), 'errors' => 0];
    }
    return ['nid' => 0, 'errors' => 1];
  }

  /**
   * Imports a single media entry without carrying the manifest in the batch.
   *
   * Version "légère" de importSingleMedia() : le manifest est relu depuis
   * le dossier extrait (cache OS, coût négligeable) au lieu d'être sérialisé
   * dans chaque opération du batch (cause de "MySQL server has gone away"
   * via dépassement de max_allowed_packet).
   *
   * @param string $extract_dir
   *   Extracted package directory URI.
   * @param int $index
   *   Index of the media entry in the manifest.
   * @param string $target_scheme
   *   Target scheme for imported files.
   * @param array $mid_map
   *   Map old mid => new mid, updated by reference.
   *
   * @return array
   *   Statistics: medias, files, errors (+ terms on first call).
   */
  public function importSingleMediaFromDir(string $extract_dir, int $index, string $target_scheme, array &$mid_map): array {
    $result = ['medias' => 0, 'files' => 0, 'errors' => 0];
    $manifest_path = rtrim($extract_dir, '/') . '/manifest.json';
    if (!file_exists($manifest_path)) {
      $result['errors']++;
      return $result;
    }
    $manifest = json_decode(@file_get_contents($manifest_path), TRUE);
    $entry = (is_array($manifest)) ? ($manifest['medias'][$index] ?? NULL) : NULL;
    if (!is_array($entry)) {
      $result['errors']++;
      return $result;
    }
    // Recréer les termes manquants à la volée (idempotent : ensureTermByPath
    // retrouve le terme existant par son chemin).
    $tid_map = [];
    foreach ($manifest['terms'] ?? [] as $term_info) {
      $tid = $this->ensureTermByPath($term_info);
      if ($tid !== NULL) {
        $tid_map[$term_info['tid']] = $tid;
      }
    }
    $result['terms'] = count($manifest['terms'] ?? []);
    $media = $this->importMedia($entry, rtrim($extract_dir, '/') . '/files', $target_scheme, $tid_map, (bool)($manifest['no_files'] ?? FALSE));
    if ($media instanceof MediaInterface) {
      $mid_map[$entry['mid']] = $media->id();
      $result['medias']++;
      $result['files'] += count($entry['files'] ?? []);
    }
    else {
      $result['errors']++;
    }
    return $result;
  }

  /**
   * Recreates the album node from an extracted directory + mid map.
    *
    * @param string $extract_dir
    *   Extracted package directory URI.
    * @param array<int, int> $mid_map
    *   Map old mid => new mid built by importSingleMediaFromDir().
    * @param array|null $storage_values
    *   Optional storage values from import form (keys: storage_location, thumbnail_storage).
    *
    * @return array{nid: int, errors: int}
    *   Statistics: nid, errors.
    */
  public function finalizeImportFromDir(string $extract_dir, array $mid_map, ?array $storage_values = NULL): array {
    $manifest_path = rtrim($extract_dir, '/') . '/manifest.json';
    if (!file_exists($manifest_path)) {
      return ['nid' => 0, 'errors' => 1];
    }
    $manifest = json_decode(@file_get_contents($manifest_path), TRUE);
    if (!is_array($manifest) || empty($manifest['album'])) {
      return ['nid' => 0, 'errors' => 1];
    }
    $tid_map = [];
    foreach ($manifest['terms'] ?? [] as $term_info) {
      $tid = $this->ensureTermByPath($term_info);
      if ($tid !== NULL) {
        $tid_map[$term_info['tid']] = $tid;
      }
    }
    $node = $this->importNode($manifest['album'], $mid_map, $tid_map, (int) ($manifest['nid'] ?? 0), $storage_values);
    if ($node instanceof NodeInterface) {
      return ['nid' => $node->id(), 'errors' => 0];
    }
    return ['nid' => 0, 'errors' => 1];
  }

  /**
   * Exports an album to a package directory.
   *
   * Kept for programmatic use; the form now uses the batch API above.
   *
   * @param int $nid
   *   Album node ID.
   * @param string $destination
   *   Destination directory URI (ex: temporary://album-export-157).
   *
   * @return array
   *   Statistics: medias, files, terms, errors.
   */
  public function exportAlbum(int $nid, string $destination): array {
    $stats = ['medias' => 0, 'files' => 0, 'terms' => 0, 'errors' => 0];
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface || $node->bundle() !== 'media_album_av') {
      $stats['errors']++;
      return $stats;
    }

    $files_dir = $destination . '/files';
    if (!$this->ensureDirectory($destination) || !$this->ensureDirectory($files_dir)) {
      $this->logger->error('Could not create export directory @dir.', ['@dir' => $destination]);
      $stats['errors']++;
      return $stats;
    }

    $manifest = [
      'version' => 1,
      'album' => $this->exportNodeFields($node),
      'terms' => [],
      'medias' => [],
    ];

    // Collect taxonomy terms used by the album and its medias.
    $term_paths = [];
    foreach ($this->collectTermIds($node) as $tid) {
      $path = $this->getTermPath($tid);
      if ($path !== NULL) {
        $term_paths[$tid] = $path;
      }
    }

    foreach ($node->get('field_media_album_av_media')->referencedEntities() as $media) {
      if (!$media instanceof MediaInterface) {
        continue;
      }
      foreach ($this->collectTermIds($media) as $tid) {
        if (!isset($term_paths[$tid])) {
          $path = $this->getTermPath($tid);
          if ($path !== NULL) {
            $term_paths[$tid] = $path;
          }
        }
      }
    }

    $manifest['terms'] = array_values($term_paths);
    $stats['terms'] = count($manifest['terms']);

    foreach ($node->get('field_media_album_av_media')->referencedEntities() as $media) {
      if (!$media instanceof MediaInterface) {
        continue;
      }
      $entry = $this->exportMedia($media, $destination . '/files', $term_paths);
      if ($entry === NULL) {
        $stats['errors']++;
        continue;
      }
      $manifest['medias'][] = $entry;
      $stats['medias']++;
      $stats['files'] += count($entry['files']);
    }

    $this->writeManifest($destination, $manifest);
    $stats['archive'] = $this->createArchive($destination);
    return $stats;
  }

  /**
   * Creates a ZIP archive of an export package.
   *
   * @param string $directory
   *   Package directory URI.
   *
   * @return string|null
   *   The archive URI, or NULL on failure.
   */
  public function createArchive(string $directory): ?string {
    if (!class_exists('\ZipArchive')) {
      $this->logger->warning('ZipArchive is not available, skipping archive creation.');
      return NULL;
    }

    $real_directory = $this->fileSystem->realpath($directory);
    if (!$real_directory || !is_dir($real_directory)) {
      return NULL;
    }

    $archive_uri = rtrim($directory, '/') . '.zip';
    $real_archive = $this->fileSystem->realpath($this->fileSystem->dirname($archive_uri));
    if (!$real_archive) {
      return NULL;
    }
    $real_archive .= '/' . basename($archive_uri);

    $zip = new \ZipArchive();
    if ($zip->open($real_archive, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== TRUE) {
      return NULL;
    }

    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($real_directory, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $file) {
      $relative = substr($file->getPathname(), strlen($real_directory) + 1);
      // Garde-fou : rester strictement dans le dossier du paquet.
      if ($relative === '' || strpos($relative, '..') !== FALSE) {
        continue;
      }
      $zip->addFile($file->getPathname(), $relative);
    }
    $zip->close();

    return file_exists($real_archive) ? $archive_uri : NULL;
  }

  /**
   * Splits a large archive into binary parts of at most $part_size bytes.
   *
   * Uses chunked reads/writes (8 MB) so multi-GB archives never exhaust PHP
   * memory. The original .zip is removed after a successful split to save
   * disk space; parts are named <archive>.zip.part1, .part2, ...
   *
   * @param string $archive_uri
   *   Archive URI (ex: private://album-export/foo.zip).
   * @param int $part_size
   *   Max part size in bytes.
   *
   * @return string[]
   *   List of part URIs, or [$archive_uri] when no split was needed/possible.
   */
  public function splitArchive(string $archive_uri, int $part_size): array {
    if ($part_size <= 0) {
      return [$archive_uri];
    }
    $real_archive = $this->fileSystem->realpath($archive_uri);
    if (!$real_archive || !is_file($real_archive)) {
      return [$archive_uri];
    }
    $total = filesize($real_archive);
    if ($total === FALSE || $total <= $part_size) {
      return [$archive_uri];
    }

    $in = fopen($real_archive, 'rb');
    if (!$in) {
      return [$archive_uri];
    }
    $parts = [];
    $index = 1;
    $chunk = 8 * 1024 * 1024;
    $written_in_part = 0;
    $out = NULL;
    try {
      while (!feof($in)) {
        if ($out === NULL) {
          $part_uri = $archive_uri . '.part' . $index;
          $real_part = $this->fileSystem->realpath($this->fileSystem->dirname($part_uri));
          if (!$real_part) {
            break;
          }
          $real_part .= '/' . basename($part_uri);
          $out = fopen($real_part, 'wb');
          if (!$out) {
            break;
          }
          $parts[] = $part_uri;
          $written_in_part = 0;
        }
        $to_read = min($chunk, $part_size - $written_in_part);
        $data = fread($in, $to_read);
        if ($data === FALSE || $data === '') {
          break;
        }
        fwrite($out, $data);
        $written_in_part += strlen($data);
        if ($written_in_part >= $part_size) {
          fclose($out);
          $out = NULL;
          $index++;
        }
      }
    }
    finally {
      if ($out !== NULL) {
        fclose($out);
      }
      fclose($in);
    }

    // Split incomplet ou à une seule part : on garde l'archive d'origine.
    if (count($parts) <= 1) {
      foreach ($parts as $part_uri) {
        $real_part = $this->fileSystem->realpath($part_uri);
        if ($real_part && file_exists($real_part)) {
          @unlink($real_part);
        }
      }
      return [$archive_uri];
    }

    // Succès : l'original est remplacé par les parts (économie disque).
    @unlink($real_archive);
    return $parts;
  }

  /**
   * Reassembles split parts back into a single .zip archive.
   *
   * Accepts either the original archive URI (parts derived as
   * <archive>.zip.partN) or the explicit list of part URIs. Used by
   * prepareImport() so a multi-part export can be reimported transparently.
   *
   * @param string $archive_uri
   *   Original archive URI (ex: private://album-export/foo.zip).
   * @param string[] $parts
   *   Optional explicit part URIs. When empty, derived from $archive_uri.
   *
   * @return string|null
   *   The reassembled archive URI, or NULL on failure.
   */
  public function combineArchiveParts(string $archive_uri, array $parts = []): ?string {
    if (empty($parts)) {
      $parts = [];
      $index = 1;
      while (TRUE) {
        $candidate = $archive_uri . '.part' . $index;
        $real = $this->fileSystem->realpath($candidate);
        if (!$real || !is_file($real)) {
          break;
        }
        $parts[] = $candidate;
        $index++;
      }
    }
    if (empty($parts)) {
      return file_exists($archive_uri) ? $archive_uri : NULL;
    }

    $real_target = $this->fileSystem->realpath($this->fileSystem->dirname($archive_uri));
    if (!$real_target) {
      return NULL;
    }
    $real_target .= '/' . basename($archive_uri);
    $out = fopen($real_target, 'wb');
    if (!$out) {
      return NULL;
    }
    $chunk = 8 * 1024 * 1024;
    try {
      foreach ($parts as $part_uri) {
        $real_part = $this->fileSystem->realpath($part_uri);
        if (!$real_part || !is_file($real_part)) {
          fclose($out);
          @unlink($real_target);
          return NULL;
        }
        $in = fopen($real_part, 'rb');
        if (!$in) {
          fclose($out);
          @unlink($real_target);
          return NULL;
        }
        while (!feof($in)) {
          $data = fread($in, $chunk);
          if ($data === FALSE || $data === '') {
            break;
          }
          fwrite($out, $data);
        }
        fclose($in);
      }
    }
    finally {
      if (is_resource($out)) {
        fclose($out);
      }
    }
    return file_exists($real_target) ? $archive_uri : NULL;
  }

  /**
   * Reassembles parts with batch progress reporting (heartbeat).
   *
   * Same as combineArchiveParts() but writes a JSON heartbeat file after each
   * 8 MB chunk: {"written": bytes, "total": bytes, "part": i, "parts": n}.
   * The import-progress endpoint reads it so the browser shows live progress
   * during a multi-GB reassembly. The heartbeat is deleted on completion.
   *
   * @param string $archive_uri
   *   Target .zip URI.
   * @param string[] $parts
   *   Part URIs in order.
   * @param array $context
   *   Batch context (for $context['message'] / ['finished']).
   *
   * @return string|null
   *   The archive URI, or NULL on failure.
   */
  /**
   * Time budget (seconds) per batch pass for reassembly.
   *
   * Each batch HTTP request processes parts until this budget is exhausted,
   * then returns so the browser gets a response (progress bar moves). The
   * sandbox persists the file offsets across passes.
   */
  const COMBINE_TIME_BUDGET = 20;

  public function combineWithProgress(string $archive_uri, array $parts, array &$context): ?string {
    if (empty($parts)) {
      return file_exists($archive_uri) ? $archive_uri : NULL;
    }
    // Initialisation (premier passage) : tailles, cible, heartbeat.
    if (!isset($context['sandbox']['combine'])) {
      $total = 0;
      foreach ($parts as $part_uri) {
        $real = $this->fileSystem->realpath($part_uri);
        $size = ($real && is_file($real)) ? filesize($real) : FALSE;
        if ($size === FALSE) {
          $this->logger->error('Missing archive part @part during reassembly.', ['@part' => $part_uri]);
          return NULL;
        }
        $total += $size;
      }
      $real_target = $this->fileSystem->realpath($this->fileSystem->dirname($archive_uri));
      if (!$real_target) {
        return NULL;
      }
      $real_target .= '/' . basename($archive_uri);
      // Reprendre là où on s'était arrêté (fichier partiel d'un passage
      // précédent) plutôt que tout recommencer.
      $written = (is_file($real_target)) ? (int) filesize($real_target) : 0;
      // Calculer la part et l'offset de reprise depuis $written.
      $offset_in_parts = $written;
      $start_index = 0;
      foreach ($parts as $i => $part_uri) {
        $real = $this->fileSystem->realpath($part_uri);
        $size = (int) filesize($real);
        if ($offset_in_parts >= $size) {
          $offset_in_parts -= $size;
          $start_index = $i + 1;
        }
        else {
          break;
        }
      }
      $context['sandbox']['combine'] = [
        'target' => $archive_uri,
        'real_target' => $real_target,
        'heartbeat' => $real_target . '.progress.json',
        'total' => $total,
        'parts' => count($parts),
        'index' => $start_index,
        'offset' => $offset_in_parts,
        'written' => $written,
      ];
      @file_put_contents($real_target . '.progress.json', json_encode([
        'written' => $written,
        'total' => $total,
        'part' => min($start_index + 1, count($parts)),
        'parts' => count($parts),
      ]));
    }

    $sandbox = &$context['sandbox']['combine'];
    $n = $sandbox['parts'];
    $t0 = microtime(TRUE);
    $chunk = 8 * 1024 * 1024;

    while ($sandbox['index'] < $n) {
      $i = $sandbox['index'];
      $real_part = $this->fileSystem->realpath($parts[$i]);
      if (!$real_part || !is_file($real_part)) {
        @unlink($sandbox['real_target']);
        @unlink($sandbox['heartbeat']);
        unset($context['sandbox']['combine']);
        return NULL;
      }
      $mode = ($sandbox['written'] > 0 || $sandbox['offset'] > 0) ? 'ab' : 'wb';
      // Ouvrir en append sauf tout premier octet (wb tronque proprement).
      if ($i === 0 && $sandbox['offset'] === 0 && $sandbox['written'] === 0) {
        $mode = 'wb';
      }
      $out = fopen($sandbox['real_target'], $mode);
      if (!$out) {
        unset($context['sandbox']['combine']);
        return NULL;
      }
      // Si reprise au milieu d'une part, se positionner (fseek sur la part,
      // le fichier cible est déjà à la bonne taille via append).
      $in = fopen($real_part, 'rb');
      if (!$in) {
        fclose($out);
        unset($context['sandbox']['combine']);
        return NULL;
      }
      if ($sandbox['offset'] > 0) {
        fseek($in, $sandbox['offset']);
      }
      while (!feof($in)) {
        $data = fread($in, $chunk);
        if ($data === FALSE || $data === '') {
          break;
        }
        fwrite($out, $data);
        $sandbox['written'] += strlen($data);
        $sandbox['offset'] += strlen($data);
        @file_put_contents($sandbox['heartbeat'], json_encode([
          'written' => $sandbox['written'],
          'total' => $sandbox['total'],
          'part' => $i + 1,
          'parts' => $n,
        ]));
        // Budget temps épuisé : rendre la main, on reprendra au prochain passage.
        if ((microtime(TRUE) - $t0) >= self::COMBINE_TIME_BUDGET) {
          fclose($in);
          fclose($out);
          $context['finished'] = $sandbox['total'] > 0 ? $sandbox['written'] / $sandbox['total'] : 0;
          $context['message'] = t('Reassembling archive: part @i/@n (@written / @total, @pct%).', [
            '@i' => $i + 1,
            '@n' => $n,
            '@written' => format_size($sandbox['written']),
            '@total' => format_size($sandbox['total']),
            '@pct' => $sandbox['total'] > 0 ? round($sandbox['written'] / $sandbox['total'] * 100, 1) : 0,
          ]);
          return 'IN_PROGRESS';
        }
      }
      fclose($in);
      fclose($out);
      $sandbox['index']++;
      $sandbox['offset'] = 0;
      $context['message'] = t('Reassembling archive: part @i/@n done (@written / @total).', [
        '@i' => $i + 1,
        '@n' => $n,
        '@written' => format_size($sandbox['written']),
        '@total' => format_size($sandbox['total']),
      ]);
    }

    // Terminé.
    @unlink($sandbox['heartbeat']);
    $done_uri = $sandbox['target'];
    unset($context['sandbox']['combine']);
    $context['finished'] = 1;
    return file_exists($sandbox['real_target'] ?? '') ? $done_uri : NULL;
  }

  /**
   * Assembles a source (single .zip, parts list, or directory) with progress.
   *
   * Used by the assembleImportPackage batch operation. Handles:
   * - string .zip → returned as-is (no work);
   * - string .zip.partN → parts derived alongside, reassembled with progress;
   * - array of URIs → assembleUploadedParts() then reassemble with progress;
   * - directory → returned as-is.
   *
   * @param string|array $source
   *   Import source.
   * @param array $context
   *   Batch context.
   *
   * @return string|null
   *   Assembled .zip URI, directory URI, or NULL on failure.
   */
  public function assembleWithProgress(string|array $source, array &$context, ?string $staging_scheme = NULL): ?string {
    $scheme = self::resolveStagingScheme($staging_scheme);
    if (is_string($source)) {
      if (substr($source, -4) === '.zip') {
        return $source;
      }
      if (preg_match('/\.zip\.part\d+$/', $source)) {
        $original = preg_replace('/\.part\d+$/', '', $source);
        // Dériver la liste des parts pour le heartbeat.
        $parts = [];
        $index = 1;
        while (TRUE) {
          $candidate = $original . '.part' . $index;
          $real = $this->fileSystem->realpath($candidate);
          if (!$real || !is_file($real)) {
            break;
          }
          $parts[] = $candidate;
          $index++;
        }
        if (empty($parts)) {
          return NULL;
        }
        return $this->combineWithProgress($original, $parts, $context);
      }
      // Dossier : soit déjà extrait (manifest.json présent), soit contenant
      // des parts brutes (.zip.partN) saisies manuellement via le champ
      // "package directory URI" — auquel cas les assembler d'abord.
      if (file_exists(rtrim($source, '/') . '/manifest.json')) {
        return $source;
      }
      $dir_real = $this->fileSystem->realpath($source);
      if ($dir_real && is_dir($dir_real)) {
        $found = glob($dir_real . '/*.zip.part*') ?: [];
        if (!empty($found)) {
          // Regrouper par archive d'origine, prendre le premier groupe.
          $groups = [];
          foreach ($found as $abs) {
            $archive = preg_replace('/\.part\d+$/', '', basename($abs));
            $groups[$archive][] = $source . '/' . basename($abs);
          }
          $first = reset($groups);
          usort($first, function ($a, $b) {
            $na = (int) (preg_match('/\.part(\d+)$/', $a, $m) ? $m[1] : 0);
            $nb = (int) (preg_match('/\.part(\d+)$/', $b, $m) ? $m[1] : 0);
            return $na <=> $nb;
          });
          $target = $source . '/' . preg_replace('/\.part\d+$/', '', basename($first[0]));
          // Si le .zip assemblé existe déjà à côté, le réutiliser.
          if (substr($target, -4) === '.zip' && file_exists($target)) {
            return $target;
          }
          return $this->combineWithProgress($target, $first, $context);
        }
      }
      return $source;
    }
    // Tableau d'URIs uploadées : copier sous les noms d'origine puis
    // réassembler avec progression.
    $prepared = $this->preparePartsForCombine($source, $scheme);
    if ($prepared === NULL) {
      return NULL;
    }
    [$target, $part_files] = $prepared;
    if (count($part_files) <= 1 && substr($target, -4) === '.zip' && file_exists($target)) {
      return $target;
    }
    return $this->combineWithProgress($target, $part_files, $context);
  }

  /**
   * Extracts a .zip with batch progress reporting.
   *
   * ZipArchive::extractTo() is monolithic (no callback), so progress is
   * reported per extracted file: the file list is read first, then files are
   * extracted in small groups across batch iterations via sandbox.
   *
   * @param string $archive_uri
   *   Archive URI.
   * @param string $destination
   *   Destination directory URI.
   * @param array $context
   *   Batch context.
   *
   * @return bool
   *   TRUE when extraction is complete.
   */
  public function extractWithProgress(string $archive_uri, string $destination, array &$context): bool {
    if (!class_exists('\ZipArchive')) {
      return FALSE;
    }
    if (!$this->ensureDirectory($destination)) {
      return FALSE;
    }
    $real_archive = $this->fileSystem->realpath($archive_uri);
    $real_destination = $this->fileSystem->realpath($destination);
    if (!$real_archive || !file_exists($real_archive) || !$real_destination) {
      return FALSE;
    }

    if (!isset($context['sandbox']['extract'])) {
      $zip = new \ZipArchive();
      if ($zip->open($real_archive) !== TRUE) {
        return FALSE;
      }
      $names = [];
      for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === FALSE || $name === '' || $name[0] === '/' || strpos($name, '..') !== FALSE) {
          $zip->close();
          $this->logger->error('Unsafe entry in archive @archive.', ['@archive' => $archive_uri]);
          return FALSE;
        }
        $names[] = $name;
      }
      $zip->close();
      $context['sandbox']['extract'] = [
        'names' => $names,
        'done' => 0,
        'total' => count($names),
      ];
    }

    $sandbox = &$context['sandbox']['extract'];
    $zip = new \ZipArchive();
    if ($zip->open($real_archive) !== TRUE) {
      return FALSE;
    }
    // Extraire par groupes de 20 fichiers par passage batch.
    $batch_size = 20;
    $slice = array_slice($sandbox['names'], $sandbox['done'], $batch_size);
    $ok = $zip->extractTo($real_destination, $slice);
    $zip->close();
    if (!$ok) {
      return FALSE;
    }
    $sandbox['done'] += count($slice);
    $context['finished'] = $sandbox['total'] > 0 ? $sandbox['done'] / $sandbox['total'] : 1;
    $context['message'] = t('Extracting archive: @done / @total files.', [
      '@done' => $sandbox['done'],
      '@total' => $sandbox['total'],
    ]);
    return $sandbox['done'] >= $sandbox['total'];
  }

  /**
   * Reads manifest + terms from an already extracted directory.
   *
   * Split out of prepareImport() so the batch can assemble + extract with
   * progress first, then build the import state.
   *
   * @param string $directory
   *   Extracted package directory URI.
   *
   * @return array|null
   *   Import state, or NULL on failure.
   */
  public function prepareImportFromDirectory(string $directory): ?array {
    $manifest_path = rtrim($directory, '/') . '/manifest.json';
    if (!file_exists($manifest_path)) {
      return NULL;
    }
    $manifest = json_decode(file_get_contents($manifest_path), TRUE);
    if (!is_array($manifest) || empty($manifest['album'])) {
      return NULL;
    }
    $tid_map = [];
    $errors = 0;
    foreach ($manifest['terms'] ?? [] as $term_info) {
      $tid = $this->ensureTermByPath($term_info);
      if ($tid !== NULL) {
        $tid_map[$term_info['tid']] = $tid;
      }
      else {
        $errors++;
      }
    }
    return [
      'source' => rtrim($directory, '/'),
      'manifest' => $manifest,
      'tid_map' => $tid_map,
      'mid_map' => [],
      'errors' => $errors,
    ];
  }

  /**
   * Assembles uploaded part files into a single .zip for import.
   *
   * Handles the multi-file upload case: the user uploads every
   * <name>.zip.partN through the import form. Parts may land in
   * temporary:// with hashed names (managed_file renames uploads), so they
   * are copied into a working dir under their ORIGINAL client names
   * (restoring the .partN suffix), then reassembled via combineArchiveParts().
   *
   * Also accepts a single complete .zip (returned as-is).
   *
   * @param string[] $part_uris
   *   Uploaded file URIs (parts and/or single .zip).
   *
   * @return string|null
   *   The reassembled .zip URI, a single .zip URI, or NULL on failure.
   */
  public function assembleUploadedParts(array $part_uris, ?string $staging_scheme = NULL): ?string {
    $prepared = $this->preparePartsForCombine($part_uris, $staging_scheme);
    if ($prepared === NULL) {
      return NULL;
    }
    [$target, $part_files] = $prepared;
    if (count($part_files) <= 1 && substr($target, -4) === '.zip' && file_exists($target)) {
      return $target;
    }
    return $this->combineArchiveParts($target, $part_files);
  }

  /**
   * Prepares uploaded parts for reassembly (group, copy, order, validate).
   *
   * @param string[] $part_uris
   *   Uploaded file URIs.
   *
   * @return array|null
   *   [$target_uri, $ordered_part_uris] or NULL on failure.
   */
  public function preparePartsForCombine(array $part_uris, ?string $staging_scheme = NULL): ?array {
    $part_uris = array_values(array_filter($part_uris));
    if (empty($part_uris)) {
      return NULL;
    }
    // Cas simple : un seul .zip complet.
    if (count($part_uris) === 1 && substr($part_uris[0], -4) === '.zip') {
      return [$part_uris[0], [$part_uris[0]]];
    }

    // Dossier stable : dérivé du hash des URIs (pas time(), qui changerait à
    // chaque passage du batch et ferait perdre la progression d'assemblage).
    $work_dir = self::resolveStagingScheme($staging_scheme) . '://album-import-parts-' . substr(md5(implode('|', $part_uris)), 0, 12);
    if (!$this->ensureDirectory($work_dir)) {
      $this->logger->error('Could not create import working directory.');
      return NULL;
    }

    // Regrouper par nom d'archive d'origine (basename sans .partN).
    $groups = [];
    foreach ($part_uris as $uri) {
      $real = $this->fileSystem->realpath($uri);
      if (!$real || !is_file($real)) {
        continue;
      }
      $client_name = basename($uri);
      // managed_file renomme en <hash>_filename : retrouver le nom client.
      if (preg_match('/^\d+_.*\.zip(\.part\d+)?$/', $client_name)) {
        $client_name = preg_replace('/^\d+_/', '', $client_name);
      }
      if (!preg_match('/\.zip(\.part\d+)?$/', $client_name)) {
        continue;
      }
      $archive_name = preg_replace('/\.part\d+$/', '', $client_name);
      $groups[$archive_name][] = ['real' => $real, 'name' => $client_name];
    }
    if (empty($groups)) {
      return NULL;
    }
    if (count($groups) > 1) {
      $this->logger->warning('Multiple archives uploaded (@count), using the first one: @name.', [
        '@count' => count($groups),
        '@name' => array_key_first($groups),
      ]);
    }
    $group = reset($groups);
    $archive_name = array_key_first($groups);

    // Copier les parts sous leur nom d'origine, triées par numéro.
    $ordered = [];
    foreach ($group as $part) {
      $n = 0;
      if (preg_match('/\.part(\d+)$/', $part['name'], $m)) {
        $n = (int) $m[1];
      }
      $ordered[$n][] = $part;
      @copy($part['real'], $work_dir . '/' . $part['name']);
    }
    ksort($ordered);

    // Vérifier la continuité 1..N (trou = parts manquantes).
    $numbers = array_keys($ordered);
    if ($numbers !== range(1, count($numbers)) && !($numbers === [0])) {
      $this->logger->error('Missing archive parts (found: @parts). Upload ALL .zip.partN files.', [
        '@parts' => implode(',', $numbers),
      ]);
      return NULL;
    }

    $target = $work_dir . '/' . $archive_name;
    $part_files = [];
    foreach ($ordered as $list) {
      foreach ($list as $part) {
        $part_files[] = $work_dir . '/' . $part['name'];
      }
    }
    return [$target, $part_files];
  }

  /**
   * Extracts a ZIP package archive to a directory.
   *
   * @param string $archive_uri
   *   Archive URI (ex: temporary://album-export-157.zip).
   * @param string $destination
   *   Destination directory URI.
   *
   * @return bool
   *   TRUE on success.
   */
  public function extractArchive(string $archive_uri, string $destination): bool {
    if (!class_exists('\ZipArchive')) {
      return FALSE;
    }

    $real_archive = $this->fileSystem->realpath($archive_uri);
    if (!$real_archive || !file_exists($real_archive)) {
      return FALSE;
    }

    if (!$this->ensureDirectory($destination)) {
      return FALSE;
    }
    $real_destination = $this->fileSystem->realpath($destination);
    if (!$real_destination || !is_dir($real_destination)) {
      return FALSE;
    }

    $zip = new \ZipArchive();
    if ($zip->open($real_archive) !== TRUE) {
      return FALSE;
    }

    // Garde-fou : refuser les chemins absolus ou avec "..".
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $name = $zip->getNameIndex($i);
      if ($name === FALSE || $name === '' || $name[0] === '/' || strpos($name, '..') !== FALSE) {
        $zip->close();
        return FALSE;
      }
    }

    $result = $zip->extractTo($real_destination);
    $zip->close();
    return $result;
  }

  /**
   * Imports an album package.
   *
   * @param string $source
   *   Package directory URI containing manifest.json and files/.
   * @param string $target_scheme
   *   Target scheme for imported files: "private", "public" or "albumav".
   *
   * @return array
   *   Statistics: terms_created, medias, files, errors, nid.
   */
  public function importAlbum(string $source, string $target_scheme = 'private', bool $no_files = FALSE): array {
    $stats = ['terms_created' => 0, 'medias' => 0, 'files' => 0, 'errors' => 0, 'nid' => 0];
    $manifest_path = rtrim($source, '/') . '/manifest.json';
    if (!file_exists($manifest_path)) {
      $stats['errors']++;
      return $stats;
    }

    $manifest = json_decode(file_get_contents($manifest_path), TRUE);
    if (!is_array($manifest) || empty($manifest['album'])) {
      $stats['errors']++;
      return $stats;
    }

    // Recreate missing vocabularies and terms from their paths.
    $tid_map = [];
    foreach ($manifest['terms'] ?? [] as $term_info) {
      $tid = $this->ensureTermByPath($term_info);
      if ($tid !== NULL) {
        $tid_map[$term_info['tid']] = $tid;
        $stats['terms_created']++;
      }
      else {
        $stats['errors']++;
      }
    }

    // Recreate medias.
    $mid_map = [];
    foreach ($manifest['medias'] ?? [] as $media_entry) {
      $media = $this->importMedia($media_entry, rtrim($source, '/') . '/files', $target_scheme, $tid_map, $no_files);
      if ($media instanceof MediaInterface) {
        $mid_map[$media_entry['mid']] = $media->id();
        $stats['medias']++;
        $stats['files'] += count($media_entry['files'] ?? []);
      }
      else {
        $stats['errors']++;
      }
    }

    // Recreate the album node.
    $node = $this->importNode($manifest['album'], $mid_map, $tid_map, (int) ($manifest['nid'] ?? 0));
    if ($node instanceof NodeInterface) {
      $stats['nid'] = $node->id();
    }
    else {
      $stats['errors']++;
    }

    return $stats;
  }

  /**
   * Exports album node fields (excluding the media references themselves).
   */
  protected function exportNodeFields(NodeInterface $node): array {
    $data = [
      'bundle' => $node->bundle(),
      'title' => $node->label(),
      'status' => $node->isPublished(),
      'fields' => [],
      'media_order' => [],
    ];

    foreach ($node->getFields() as $field_name => $field) {
      // Export all "field_media_album_av_*" fields, plus the
      // field_mav_thumbnail_storage derivative storage field, plus the
      // image style and thumbnail style fields, which do not share the prefix.
      if (!in_array($field_name, [
            'field_mav_thumbnail_storage',
            'field_mav_image_style',
            'field_mav_thumbnail_style',
          ], TRUE)
        && strpos($field_name, 'field_media_album_av_') !== 0) {
        continue;
      }
      if ($field_name === 'field_media_album_av_media') {
        foreach ($node->get($field_name)->getValue() as $item) {
          $data['media_order'][] = (int) $item['target_id'];
        }
        continue;
      }
      $data['fields'][$field_name] = $this->exportFieldValues($node, $field_name);
    }

    return $data;
  }

  /**
   * Exports a media entity with its attributes and files.
   *
   * @param \Drupal\media\MediaInterface $media
   *   Media entity to export.
   * @param string $files_dir
   *   Directory URI (under the export destination) where source files will be
   *   copied. Useful to pass a subdirectory (e.g. "files").
   * @param array $term_paths
   *   Term paths for taxonomy remapping.
   * @param bool $skip_files
   *   If TRUE, skip copying source files and thumbnails; only metadata is
   *   exported. Useful for small "references only" exports.
   *
   * @return array|null
   *   An entry array with keys: mid, bundle, name, status, source_field,
   *   fields, and optionally 'files' with relative paths. Returns NULL when
   *   the source file cannot be found and $skip_files is FALSE.
   */
  protected function exportMedia(MediaInterface $media, string $files_dir, array $term_paths, bool $skip_files = FALSE): ?array {
    $source_config = $media->getSource()->getConfiguration();
    $source_field = $source_config['source_field'] ?? NULL;
    if (!$source_field || !$media->hasField($source_field) || $media->get($source_field)->isEmpty()) {
      return NULL;
    }

    $entry = [
      'mid' => $media->id(),
      'bundle' => $media->bundle(),
      'name' => $media->label(),
      'status' => $media->isPublished(),
      'source_field' => $source_field,
      'fields' => [],
      'files' => [],
    ];

    // Export non-source fields (taxonomy, etc.).
    foreach ($media->getFields() as $field_name => $field) {
      if ($field_name === $source_field || $field_name === 'thumbnail') {
        continue;
      }
      if (strpos($field_name, 'field_media_album_av_') !== 0 && $field_name !== 'directory' && $field_name !== 'name') {
        continue;
      }
      $entry['fields'][$field_name] = $this->exportFieldValues($media, $field_name);
    }

    // Source file: copy it, or simply record the planned relative path when
    // skip_files is set (so the import side can reconstruct the target URI
    // even though the file is not in the package).
    /** @var \Drupal\Core\Field\EntityReferenceFieldItemInterface $item */
    $item = $media->get($source_field)->first();
    $file = $item ? $item->entity : NULL;
    if ($file instanceof FileInterface) {
      $relative = 'source-' . $media->id() . '-' . basename($file->getFileUri());
      if ($skip_files) {
        $entry['files']['source'] = $relative;
      }
      elseif (file_exists($file->getFileUri()) && @copy($file->getFileUri(), $files_dir . '/' . $relative)) {
        $entry['files']['source'] = $relative;
      }
    }

    // Thumbnail file: copy it, or record planned path when skip_files is set.
    if ($media->hasField('thumbnail') && !$media->get('thumbnail')->isEmpty()) {
      /** @var \Drupal\Core\Field\EntityReferenceFieldItemInterface $thumb_item */
      $thumb_item = $media->get('thumbnail')->first();
      $thumbnail = $thumb_item ? $thumb_item->entity : NULL;
      if ($thumbnail instanceof FileInterface) {
        $relative = 'thumbnail-' . $media->id() . '-' . basename($thumbnail->getFileUri());
        if ($skip_files) {
          $entry['files']['thumbnail'] = $relative;
        }
        elseif (file_exists($thumbnail->getFileUri()) && @copy($thumbnail->getFileUri(), $files_dir . '/' . $relative)) {
          $entry['files']['thumbnail'] = $relative;
        }
      }
    }

    // If source file is missing and not skipping, return NULL to indicate
    // this media cannot be exported without its source file.
    if (!$skip_files && empty($entry['files']['source'])) {
      return NULL;
    }

    return $entry;
  }

  /**
   * Exports field values, remapping taxonomy terms to their paths.
   */
  protected function exportFieldValues($entity, string $field_name): array {
    $values = [];
    if (!$entity->hasField($field_name)) {
      return $values;
    }

    $field_definition = $entity->getFieldDefinition($field_name);
    $is_taxonomy = $field_definition->getType() === 'entity_reference'
      && $field_definition->getSetting('target_type') === 'taxonomy_term';

    foreach ($entity->get($field_name)->getValue() as $item) {
      if ($is_taxonomy && !empty($item['target_id'])) {
        $path = $this->getTermPath((int) $item['target_id']);
        $values[] = $path !== NULL ? ['term_path' => $path] : $item;
      }
      else {
        $values[] = $item;
      }
    }

    return $values;
  }

  /**
   * Collects taxonomy term IDs referenced by an entity.
   *
   * @return int[]
   */
  protected function collectTermIds($entity): array {
    $tids = [];
    foreach ($entity->getFields() as $field_name => $field) {
      $definition = $entity->getFieldDefinition($field_name);
      if ($definition->getType() !== 'entity_reference' || $definition->getSetting('target_type') !== 'taxonomy_term') {
        continue;
      }
      foreach ($entity->get($field_name)->getValue() as $item) {
        if (!empty($item['target_id'])) {
          $tids[(int) $item['target_id']] = (int) $item['target_id'];
        }
      }
    }

    return array_values($tids);
  }

  /**
   * Returns term info with vocabulary and full path.
   *
   * @return array{
   *   tid: int,
   *   vocabulary: string,
   *   path: string
   * }|null
   */
  protected function getTermPath(int $tid): ?array {
    $term = $this->entityTypeManager->getStorage('taxonomy_term')->load($tid);
    if (!$term) {
      return NULL;
    }

    $names = [];
    $current = $term;
    while ($current) {
      array_unshift($names, $current->getName());
      $parents = $current->get('parent')->getValue();
      $parent_id = isset($parents[0]['target_id']) ? (int) $parents[0]['target_id'] : 0;
      $current = $parent_id > 0 ? $this->entityTypeManager->getStorage('taxonomy_term')->load($parent_id) : NULL;
    }

    return [
      'tid' => $tid,
      'vocabulary' => $term->bundle(),
      'path' => implode('/', $names),
    ];
  }

  /**
   * Ensures a vocabulary and term path exist, creating missing terms.
   *
   * @return int|null
   *   The term ID on the target instance.
   */
  protected function ensureTermByPath(array $term_info): ?int {
    $vocabulary_id = $term_info['vocabulary'] ?? '';
    $path = $term_info['path'] ?? '';
    if ($vocabulary_id === '' || $path === '') {
      return NULL;
    }

    $vocabulary = Vocabulary::load($vocabulary_id);
    if (!$vocabulary) {
      $vocabulary = Vocabulary::create(['vid' => $vocabulary_id, 'name' => $vocabulary_id]);
      $vocabulary->save();
    }

    $parent = 0;
    $tid = NULL;
    foreach (explode('/', $path) as $name) {
      $query = $this->entityTypeManager->getStorage('taxonomy_term')->getQuery()
        ->condition('vid', $vocabulary_id)
        ->condition('name', $name)
        ->accessCheck(FALSE);
      if ($parent > 0) {
        $query->condition('parent', $parent);
      }
      $tids = $query->execute();
      if (!empty($tids)) {
        $tid = (int) reset($tids);
      }
      else {
        $term = Term::create([
          'vid' => $vocabulary_id,
          'name' => $name,
          'parent' => $parent > 0 ? [$parent] : [],
        ]);
        $term->save();
        $tid = (int) $term->id();
      }
      $parent = $tid;
    }

    return $tid;
  }

  /**
   * Imports a media entity from a manifest entry.
   *
   * Unified pipeline (local-first, idempotent):
   * 1. EXIF orientation applied on the LOCAL staging file;
   * 2. File entity created (or reused by URI on reimport) -> fid;
   * 3. Thumbnail from LOCAL data (package thumbnail or ffmpeg frame);
   * 4. Media entity referencing the fids.
   * Heavy work happens outside entity save transactions, so presave hooks
   * must not redo it (see media_album_s3_module_implements_alter()).
   */
  protected function importMedia(array $entry, string $files_dir, string $target_scheme, array $tid_map, bool $no_files = FALSE): ?MediaInterface {
    $saver = \Drupal::service('media_album_av_common.media_saver');
    $source_field = $entry['source_field'] ?? $saver->resolveSourceField($entry['bundle'] ?? '');

    // No-files mode: the binary is NOT in the package, but we still create the
    // File entity pointing to the planned target URI ("as if it existed"). The
    // file is expected to be copied manually later to that exact location
    // (same relative directory, different storage root). The media references
    // that fid, so once the binary is present the media resolves through
    // loadFileByUri()/the source plugin exactly like a normal media.
    if ($no_files) {
      $subdir = $this->resolveImportSubdir($entry);
      $planned = $entry['files']['source'] ?? '';
      $orig_name = preg_replace('/^source-\d+-/', '', basename($planned));
      if ($orig_name === '' || $orig_name === NULL) {
        $orig_name = basename($planned);
      }
      $target_uri = ($orig_name !== '' && $orig_name !== NULL)
        ? $target_scheme . '://' . $subdir . '/' . $orig_name
        : '';

      // Idempotence: reuse an existing media/file for the same target URI.
      if ($target_uri !== '') {
        $existing_file = $saver->loadFileByUri($target_uri);
        if ($existing_file) {
          $existing_media = $saver->loadMediaByFile((int) $existing_file->id(), (string) $source_field);
          if ($existing_media) {
            return $existing_media;
          }
        }
      }

      $fields = [];
      foreach ($entry['fields'] ?? [] as $field_name => $values) {
        $fields[$field_name] = $this->remapFieldValues($values, $tid_map);
      }

      // Create the source File entity for the planned target URI, even though
      // the binary is not present on disk yet. The file will be "found" by URI
      // once it is copied to that location (same relative path, other root).
      $file = NULL;
      if ($target_uri !== '') {
        $file = \Drupal\file\Entity\File::create([
          'uri' => $target_uri,
          'status' => 1,
        ]);
        try {
          $file->save();
        }
        catch (\Exception $e) {
          $file = NULL;
        }
      }

      // Create the media entity and link the source field to the file fid.
      $media = $this->entityTypeManager->getStorage('media')->create([
        'bundle' => $entry['bundle'],
        'name' => $entry['name'],
        'status' => $entry['status'] ? 1 : 0,
      ]);
      if ($file instanceof FileInterface && $source_field !== '' && $media->hasField($source_field)) {
        $media->set($source_field, [
          'target_id' => (int) $file->id(),
          'alt' => $entry['name'],
        ]);
      }
      foreach ($fields as $field_name => $field_values) {
        if ($field_name === 'thumbnail' || $field_name === $source_field || !$media->hasField($field_name)) {
          continue;
        }
        try {
          $media->set($field_name, $field_values);
        }
        catch (\Throwable $e) {
        }
      }
      try {
        // Suppress source-reading presave hooks (EXIF orientation, thumbnails,
        // etc.) because the file is not on disk yet and their
        // File::load()->getFileUri() logic would crash.
        MediaSaver::$suppressSourceReadHooks = TRUE;
        try {
          $media->save();
        }
        finally {
          MediaSaver::$suppressSourceReadHooks = FALSE;
        }
      }
      catch (\Exception $e) {
        return NULL;
      }
      return $media;
    }

    // Legacy path: source file must be present in the package directory.
    $source_path = $files_dir . '/' . ($entry['files']['source'] ?? '');
    if (!file_exists($source_path)) {
      return NULL;
    }

    // Reconstruire l'arborescence de stockage depuis le terme "directory"
    // du manifest (ex: AlbumsAV/Puyolles/28eme Puyolles) au lieu de tout
    // aplatir dans album-import/. Le nom du fichier source d'origine est
    // retrouvé en retirant le préfixe "source-<mid>-" ajouté à l'export.
    $subdir = $this->resolveImportSubdir($entry);
    $orig_name = preg_replace('/^source-\d+-/', '', basename($source_path));
    if ($orig_name === '' || $orig_name === NULL) {
      $orig_name = basename($source_path);
    }
    $target_uri = $target_scheme . '://' . $subdir . '/' . $orig_name;

    // Idempotence : si le fichier existe déjà (réimport), réutiliser son
    // entité au lieu de dupliquer. Le média existant pointant dessus est
    // également réutilisé. Délégué au service commun media_saver.
    $existing_file = $saver->loadFileByUri($target_uri);
    if ($existing_file) {
      $existing_media = $saver->loadMediaByFile((int) $existing_file->id(), (string) $source_field);
      if ($existing_media) {
        return $existing_media;
      }
    }

    $local_thumbnail = NULL;
    if (!empty($entry['files']['thumbnail'])) {
      $candidate = $files_dir . '/' . $entry['files']['thumbnail'];
      if (is_file($candidate)) {
        $local_thumbnail = $candidate;
      }
    }
    $thumbnail_uri = NULL;
    $is_video = $this->isVideoEntry($entry, $source_path);
    if ($local_thumbnail !== NULL || $is_video) {
      $thumbnail_filename = basename($local_thumbnail ?? $source_path) . ($local_thumbnail !== NULL ? '' : '.png');
      if (\Drupal::hasService('media_album_s3.thumbnail_storage')) {
        // Follow the configured thumbnail storage instead of writing the
        // thumbnail next to the source file. Videos use the same stable
        // hashed path as the media_thumbnails plugin, so the hook-generated
        // thumbnail is reused rather than duplicated.
        $thumbnail_storage = \Drupal::service('media_album_s3.thumbnail_storage');
        $thumbnail_uri = $is_video
          ? $thumbnail_storage->getVideoThumbnailUri($target_uri)
          : $thumbnail_storage->getThumbnailFileUri($target_uri, $thumbnail_filename, 'image');
      }
      else {
        $thumbnail_uri = $target_scheme . '://' . $subdir . '/thumbnails/' . $thumbnail_filename;
      }
    }

    $fields = [];
    foreach ($entry['fields'] ?? [] as $field_name => $values) {
      $fields[$field_name] = $this->remapFieldValues($values, $tid_map);
    }

    $result = $saver->saveMediaFromLocal(
      $source_path,
      $target_uri,
      $local_thumbnail,
      $thumbnail_uri,
      $entry['bundle'],
      $entry['name'],
      $entry['status'] ? 1 : 0,
      (string) $source_field,
      $fields,
      TRUE
    );
    return $result['media'];
  }

  /**
   * Loads a media entity referencing a file id on its source field.
   *
   * @deprecated Use media_album_av_common.media_saver::loadMediaByFile().
   *   Kept as a thin BC wrapper.
   *
   * @param int $fid
   *   Source file id.
   * @param string $source_field
   *   Source field name.
   *
   * @return \Drupal\media\MediaInterface|null
   *   The media entity, if any.
   */
  protected function loadMediaByFile(int $fid, string $source_field): ?MediaInterface {
    return \Drupal::service('media_album_av_common.media_saver')->loadMediaByFile($fid, $source_field);
  }

  /**
   * Guesses whether a manifest entry is a video.
   *
   * @param array $entry
   *   Manifest media entry.
   * @param string $source_path
   *   Local source path.
   *
   * @return bool
   *   TRUE for video bundles or video mimetypes/extensions.
   */
  protected function isVideoEntry(array $entry, string $source_path): bool {
    $bundle = (string) ($entry['bundle'] ?? '');
    if (str_contains($bundle, 'video')) {
      return TRUE;
    }
    $mime = @mime_content_type($source_path);
    if (is_string($mime) && str_starts_with($mime, 'video/')) {
      return TRUE;
    }
    $ext = strtolower(pathinfo($source_path, PATHINFO_EXTENSION));
    return in_array($ext, ['mp4', 'mov', 'avi', 'webm', 'mkv', 'm4v'], TRUE);
  }

  /**
   * Resolves the storage subdirectory for an imported media.
   *
   * Reproduces the source tree from the "directory" term path stored in the
   * manifest (vocabulary media_album_av_folders, ex:
   * "AlbumsAV/Puyolles/28eme Puyolles"). Falls back to "album-import" when
   * no directory is set. Each segment is sanitized (no "..", no leading
   * dot, no separators) to confine files under the target scheme.
   *
   * @param array $entry
   *   Manifest media entry.
   *
   * @return string
   *   Relative subdirectory (without scheme, without trailing slash).
   */
  protected function resolveImportSubdir(array $entry): string {
    $path = $entry['fields']['directory'][0]['term_path']['path'] ?? '';
    if (!is_string($path) || $path === '') {
      return 'album-import';
    }
    $segments = [];
    foreach (preg_split('#[/\\\\]+#', $path) as $segment) {
      $segment = trim($segment);
      if ($segment === '' || $segment === '.' || $segment === '..') {
        continue;
      }
      // Neutraliser les caractères problématiques pour les filesystems/S3.
      $segment = preg_replace('/[^\p{L}\p{N} _.\-]+/u', '-', $segment);
      $segment = trim($segment, '.- ');
      if ($segment === '' || $segment === '.' || $segment === '..') {
        continue;
      }
      $segments[] = $segment;
    }
    if (empty($segments)) {
      return 'album-import';
    }
    return implode('/', $segments);
  }

  /**
   * Imports the album node from manifest data.
   *
   * Reuses the existing album when it can be found (same nid as the export
   * source, or same title + bundle): missing medias are appended, then the
   * whole field is reordered to match the manifest order. Creates the node
   * otherwise.
   *
   * @param array $album
   *   Album data from exportNodeFields().
   * @param array $mid_map
   *   Map old mid => new mid built by importMedia().
   * @param array $tid_map
   *   Map old tid => new tid.
   * @param int $source_nid
   *   Original nid from the manifest (0 when unknown).
   */
  protected function importNode(array $album, array $mid_map, array $tid_map, int $source_nid = 0, ?array $storage_values = NULL): ?NodeInterface {
    // BUG-8 : création + application des champs + média dans une seule
    // transaction. applyStorageToNode() ne sauve plus le nœud (save unique
    // ci-dessous) pour éviter les états intermédiaires.
    $transaction = \Drupal::database()->startTransaction();
    try {
      // Si un album avec le même nom existe déjà, on en crée un nouveau
      // en rajoutant une extension au titre (ex: "Titre (import)").
      if ($this->findExistingAlbum($album, $source_nid) !== NULL) {
        $album['title'] = $this->makeUniqueAlbumTitle($album['title'] ?? 'Imported album');
      }

      // Créer le nœud (existant ou frais).
      $node = $this->entityTypeManager->getStorage('node')->create([
        'type' => $album['bundle'] ?? 'media_album_av',
        'title' => $album['title'] ?? 'Imported album',
        'status' => $album['status'] ? 1 : 0,
      ]);

      foreach ($album['fields'] ?? [] as $field_name => $values) {
        if (!$node->hasField($field_name)) {
          continue;
        }
        $node->set($field_name, $this->remapFieldValues($values, $tid_map));
      }

      // Fallback vers les settings par défaut pour les styles d'image / thumbnail
      // si l'export ne les contenait pas (export ancien) ou s'ils sont vides.
      $album_config = \Drupal::service('media_album_av.album_config');
      if ($node->hasField('field_mav_image_style') && $node->get('field_mav_image_style')->isEmpty()) {
        $default_style = $album_config->getPreferredImageStyle();
        if ($default_style !== '') {
          $node->set('field_mav_image_style', ['value' => $default_style]);
        }
      }
      if ($node->hasField('field_mav_thumbnail_style') && $node->get('field_mav_thumbnail_style')->isEmpty()) {
        $default_style = $album_config->getPreferredThumbnailStyle();
        if ($default_style !== '') {
          $node->set('field_mav_thumbnail_style', ['value' => $default_style]);
        }
      }

      // Appliquer les choix de stockage du formulaire d'import (emportés dans
      // tempstore par importSubmit()) sans sauvegarde intermédiaire.
      if ($storage_values !== NULL && !empty($storage_values)) {
        \Drupal::service('media_album_av.create')->applyStorageToNode($node, $storage_values, FALSE);
      }

      $node->save();

      // Reajuster l'ordre des médias selon le manifest.
      $this->syncAlbumMedias($node, $album, $mid_map);
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    // Drupal 10 n'expose pas Transaction::commit() : la transaction est
    // validée automatiquement à la destruction de l'objet.
    unset($transaction);
    return $node;
  }

  /**
   * Appends missing medias then reorders the album to the manifest order.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The album node (existing or freshly created).
   * @param array $album
   *   Album data from exportNodeFields().
   * @param array $mid_map
   *   Map old mid => new mid built by importMedia().
   */
  protected function syncAlbumMedias(NodeInterface $node, array $album, array $mid_map): void {
    $ordered_mids = [];
    foreach ($album['media_order'] ?? [] as $old_mid) {
      if (isset($mid_map[$old_mid])) {
        $ordered_mids[] = (int) $mid_map[$old_mid];
      }
    }
    if (empty($ordered_mids)) {
      return;
    }
    $manager = \Drupal::service('media_album_av_common.album_media_manager');
    // addMediaToAlbum() is idempotent: only missing medias are appended.
    $result = $manager->addMediaToAlbum($ordered_mids, $node);
    // Reorder the whole field to the manifest order. Medias already present
    // but absent from the manifest are kept at the end (reorderAlbumMedias
    // behavior), so a partial reimport never deletes anything.
    $manager->reorderAlbumMedias($node, $ordered_mids, $result['field']);
  }

  /**
   * Finds the existing album matching an import, if any.
   *
   * @param array $album
   *   Album data from exportNodeFields().
   * @param int $source_nid
   *   Original nid from the manifest (0 when unknown).
   *
   * @return \Drupal\node\NodeInterface|null
   *   The existing album node, or NULL.
   */
  protected function findExistingAlbum(array $album, int $source_nid = 0): ?NodeInterface {
    $storage = $this->entityTypeManager->getStorage('node');
    $bundle = $album['bundle'] ?? 'media_album_av';
    $title = $album['title'] ?? '';
    if ($title === '') {
      return NULL;
    }
    // Albums created before the idempotent import kept a " (import)" suffix:
    // accept both the original title and that legacy variant.
    $candidates = [
      $title,
      $title . ' (import)',
    ];

    // 1. nid + same title + bundle (reimport on the export source site).
    // The title check prevents "completing" an unrelated node that happens
    // to share the source nid when importing on another site.
    if ($source_nid > 0) {
      try {
        $node = $storage->load($source_nid);
      }
      catch (\Exception $e) {
        $node = NULL;
      }
      if ($node instanceof NodeInterface
        && $node->bundle() === $bundle
        && in_array($node->label(), $candidates, TRUE)) {
        return $node;
      }
    }

    // 2. Same title + bundle (import on another site / nid unknown).
    foreach ($candidates as $candidate) {
      try {
        $nids = $storage->getQuery()
          ->accessCheck(FALSE)
          ->condition('type', $bundle)
          ->condition('title', $candidate)
          ->range(0, 1)
          ->execute();
      }
      catch (\Exception $e) {
        continue;
      }
      if (!empty($nids)) {
        $node = $storage->load(reset($nids));
        if ($node instanceof NodeInterface) {
          return $node;
        }
      }
    }
    return NULL;
  }

  /**
   * Generates a unique album title for a new import when an album with the
   * same name already exists.
   *
   * @param string $title
   *   Original title.
   *
   * @return string
   *   Unique title: "Title (import)", or "Title (import 2)", etc.
   */
  private function makeUniqueAlbumTitle(string $title): string {
    $candidate = $title . ' (import)';
    $storage = $this->entityTypeManager->getStorage('node');
    $i = 1;
    while (TRUE) {
      $query = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('title', $candidate)
        ->range(0, 1);
      if (empty($query->execute())) {
        break;
      }
      $i++;
      $candidate = $title . ' (import ' . $i . ')';
    }
    return $candidate;
  }

  /**
   * Remaps exported term paths to target term IDs.
   */
  protected function remapFieldValues(array $values, array $tid_map): array {
    $remapped = [];
    foreach ($values as $item) {
      if (isset($item['term_path']['tid']) && isset($tid_map[$item['term_path']['tid']])) {
        $remapped[] = ['target_id' => $tid_map[$item['term_path']['tid']]];
      }
      else {
        unset($item['term_path']);
        $remapped[] = $item;
      }
    }

    return $remapped;
  }

}
