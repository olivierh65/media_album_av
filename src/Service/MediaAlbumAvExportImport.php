<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\media_album_av_common\Service\MediaSaver;
use Drupal\media_album_s3\Service\RemoteFileStatusService;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Psr\Log\LoggerInterface;

/**
 * Exports and imports album AV packages.
 *
 * An export package is a directory containing:
 * - manifest.json: album fields, taxonomy terms (by path), medias with their
 *   attributes (directory, event, author, moment, description, title...).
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
   * The authoritative remote file status service.
   *
   * @var \Drupal\media_album_s3\Service\RemoteFileStatusService|null
   */
  protected ?RemoteFileStatusService $remoteFileStatus;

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
   * Writes manifest.json atomically (BUG-11, N6).
   *
   * A crash / disk-full / invalid UTF-8 must never leave a truncated manifest
   * that the import would later reject: encode with JSON_THROW_ON_ERROR,
   * write to a sibling temp file, then rename over the target. No
   * non-atomic fallback: if the temp file cannot be created or renamed, the
   * old manifest (if any) is left untouched and FALSE is returned, so the
   * caller aborts the export instead of shipping a corrupt package.
   * (LOCK_EX is not used: Drupal stream wrappers such as private:// and
   * s3fs do not support flock(), which used to make every write fail.)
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
    try {
      $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      $this->logger->error('Could not encode manifest for @dir: @error', [
        '@dir' => $destination,
        '@error' => $e->getMessage(),
      ]);
      return FALSE;
    }
    $path = $destination . '/manifest.json';
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
    if (@file_put_contents($tmp, $json) === FALSE) {
      $this->logger->error('Could not write manifest temp file @tmp.', ['@tmp' => $tmp]);
      return FALSE;
    }
    if (!@rename($tmp, $path)) {
      try { $this->fileSystem->delete($tmp); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
      $this->logger->error('Could not move manifest @tmp to @path (rename not supported on this stream wrapper).', [
        '@tmp' => $tmp,
        '@path' => $path,
      ]);
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Lock name protecting short export-history critical sections.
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
   * Read/write chunk size for archive assembly and splitting (8 MiB).
   */
  const CHUNK_SIZE = 8 * 1024 * 1024;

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
   * Validates that a URI lives on an allowed staging scheme (SEC-13).
   *
   * Defense-in-depth at the service boundary: callers that bypass the form
   * (which validates with its own regex) cannot smuggle arbitrary URIs such
   * as private://some/other/path.zip.part1 into reassembly.
   *
   * @param string $uri
   *   URI to check.
   *
   * @return bool
   *   TRUE when the scheme is an allowed staging scheme.
   */
  public static function isStagingUri(string $uri): bool {
    $scheme = parse_url($uri, PHP_URL_SCHEME);
    return is_string($scheme) && in_array($scheme, self::STAGING_SCHEMES, TRUE);
  }

  /**
   * Constructs a MediaAlbumAvExportImport object.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, FileSystemInterface $file_system, LoggerInterface $logger, ?RemoteFileStatusService $remote_file_status = NULL) {
    $this->entityTypeManager = $entity_type_manager;
    $this->fileSystem = $file_system;
    $this->logger = $logger;
    $this->remoteFileStatus = $remote_file_status;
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
   *   combineWithProgress() or `cat *.part* > archive.zip`). Each part is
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
    // N6 : si le manifest ne peut pas être écrit atomiquement, aborter
    // l'export plutôt que de livrer un package sans manifest valide.
    if (!$this->writeManifest($destination, $manifest)) {
      return [
        'terms' => 0,
        'archive' => NULL,
        'archives' => [],
        'multipart' => FALSE,
        'part_size' => $part_size,
      ];
    }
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
   * Records an export in the history table.
   *
   * BUG-7 : the history lives in an indexed DB table (one INSERT per export,
   * no read-modify-write of a serialized blob). N4 : the INSERT is not
   * serialized behind a global lock (a plain per-row INSERT is concurrency
   * safe), so an export is never dropped under contention.
   *
   * @param int $nid
   *   Exported album node ID.
   * @param string $destination
   *   Package directory URI.
   * @param string[] $archives
   *   Archive URIs produced for this export.
   */
  public function recordExport(int $nid, string $destination, array $archives): void {
    // N4 : l'ancien code sérialisait l'INSERT derrière un verrou global et
    // abandonnait l'entrée sous contention soutenue (package non tracé sur
    // disque). Un INSERT par ligne est sûr en concurrence (pas de RMW) : on
    // l'exécute directement, sans verrou, et on logue seulement une vraie
    // erreur SQL (qui doit alors être corrigée, pas ignorée).
    try {
      \Drupal::database()->insert('media_album_av_export_history')
        ->fields([
          'nid' => $nid,
          'destination' => $destination,
          'archives' => json_encode(array_values($archives)),
          'uid' => (int) \Drupal::currentUser()->id(),
          'created' => \Drupal::time()->getRequestTime(),
        ])
        ->execute();
    }
    catch (\Exception $e) {
      $this->logger->error('Could not record export of album @nid: @error.', [
        '@nid' => $nid,
        '@error' => $e->getMessage(),
      ]);
    }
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
    $lock = \Drupal::lock();
    if (!$lock->acquire(self::HISTORY_LOCK, 30)) {
      $this->logger->warning('Could not acquire export history lock to purge album @nid.', ['@nid' => $nid]);
      return 0;
    }
    try {
      $removed = 0;
      $rows = \Drupal::database()->select('media_album_av_export_history', 'h')
        ->fields('h', ['id', 'destination', 'archives'])
        ->condition('nid', $nid)
        ->condition('destination', $except_destination, '<>')
        ->execute()
        ->fetchAllAssoc('id');
      foreach ($rows as $id => $row) {
        $this->deleteExportPackage([
          'destination' => $row->destination,
          'archives' => json_decode($row->archives ?? '[]', TRUE) ?: [],
        ]);
        \Drupal::database()->delete('media_album_av_export_history')
          ->condition('id', $id)
          ->execute();
        $removed++;
      }
      if ($removed > 0) {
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
        try { $this->fileSystem->delete($real); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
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
    // BUG-6/BUG-7 : l'historique est une table indexée — la purge des
    // entrées est un simple DELETE WHERE created <= cutoff, sans
    // read-modify-write d'un blob sérialisé. N10 : le verrou n'est pris que
    // pour de courtes sections critiques (une ligne à la fois), jamais pour
    // toute la boucle de suppression sur disque.
    $now = \Drupal::time()->getRequestTime();
    $removed_entries = 0;
    $removed_orphans = 0;
    $connection = \Drupal::database();

    $cutoff = $max_age > 0 ? $now - $max_age : $now;
    $rows = $connection->select('media_album_av_export_history', 'h')
      ->fields('h', ['id', 'destination', 'archives', 'created'])
      ->condition('created', $cutoff, '<=')
      ->execute()
      ->fetchAllAssoc('id');
    $known_destinations = [];
    foreach ($rows as $id => $row) {
      $known_destinations[$row->destination] = TRUE;
      $this->deleteExportPackage([
        'destination' => $row->destination,
        'archives' => json_decode($row->archives ?? '[]', TRUE) ?: [],
      ]);
      // v2-6 : un DELETE par clé primaire est atomique — inutile de le
      // conditionner à un verrou (l'ancien code laissait une "ghost row"
      // quand le verrou n'était pas acquis). Si le process meurt entre la
      // suppression des fichiers et cette ligne, la ghost row est simplement
      // re-sélectionnée puis supprimée au prochain run (deleteExportPackage
      // est idempotent sur une destination absente).
      $connection->delete('media_album_av_export_history')
        ->condition('id', $id)
        ->execute();
      $removed_entries++;
    }

    // Orphelins : dossiers sous la base avec manifest.json du module, sans
    // entrée d'historique, plus vieux que $max_age. Vérification stricte :
    // le manifest doit contenir version + nid + album (signature du module).
    // N5 : quand $max_age vaut 0 (purge tout), on ne touche JAMAIS aux
    // dossiers sans entrée d'historique — un export en cours (writeManifest
    // fait, recordExport pas encore) n'a pas encore d'entrée et serait
    // sinon supprimé comme orphelin (TOCTOU).
    if ($max_age > 0) {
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
          if (($now - (int) @filemtime($manifest_path)) < $max_age) {
            continue;
          }
          // Supprimer le dossier orphelin + archives soeurs éventuelles.
          $this->fileSystem->deleteRecursive($real_candidate);
          foreach (glob($real_candidate . '.zip*') ?: [] as $sibling) {
            if (is_file($sibling)) {
              try { $this->fileSystem->delete($sibling); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
            }
          }
          $removed_orphans++;
          $this->logger->info('Purged orphan export directory @dir.', ['@dir' => $candidate]);
        }
      }
    }

    if ($removed_entries > 0) {
      $this->logger->info('Purged @count expired export(s).', ['@count' => $removed_entries]);
    }
    return ['entries' => $removed_entries, 'orphans' => $removed_orphans];
  }

  /**
   * Reads and decodes the manifest.json of an extracted package.
   *
   * @param string $extract_dir
   *   Extracted package directory URI.
   *
   * @return array|null
   *   Decoded manifest, or NULL if missing/invalid.
   */
  protected function loadManifest(string $extract_dir): ?array {
    $path = rtrim($extract_dir, '/') . '/manifest.json';
    if (!is_file($path)) {
      return NULL;
    }
    $manifest = json_decode(@file_get_contents($path), TRUE);
    return is_array($manifest) ? $manifest : NULL;
  }

  /**
   * Recreates manifest terms and returns the old tid => new tid map.
   *
   * @param array $terms
   *   Manifest term definitions.
   *
   * @return array<int, int>
   *   Old term ID => new term ID.
   */
  protected function buildTermMap(array $terms): array {
    $tid_map = [];
    foreach ($terms as $term_info) {
      $tid = $this->ensureTermByPath($term_info);
      if ($tid !== NULL) {
        $tid_map[$term_info['tid']] = $tid;
      }
    }
    return $tid_map;
  }

  /**
   * Imports a single media entry without carrying the manifest in the batch.
   *
   * Le manifest est relu depuis le dossier extrait (cache OS, coût
   * négligeable) au lieu d'être sérialisé dans chaque opération du batch
   * (cause de "MySQL server has gone away" via dépassement de
   * max_allowed_packet).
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
    $manifest = $this->loadManifest($extract_dir);
    $entry = $manifest['medias'][$index] ?? NULL;
    if (!is_array($entry)) {
      $result['errors']++;
      return $result;
    }
    // Recréer les termes manquants à la volée (idempotent : ensureTermByPath
    // retrouve le terme existant par son chemin).
    $tid_map = $this->buildTermMap($manifest['terms'] ?? []);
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
    $manifest = $this->loadManifest($extract_dir);
    if ($manifest === NULL || empty($manifest['album'])) {
      return ['nid' => 0, 'errors' => 1];
    }
    $tid_map = $this->buildTermMap($manifest['terms'] ?? []);
    $node = $this->importNode($manifest['album'], $mid_map, $tid_map, (int) ($manifest['nid'] ?? 0), $storage_values);
    if ($node instanceof NodeInterface) {
      return ['nid' => $node->id(), 'errors' => 0];
    }
    return ['nid' => 0, 'errors' => 1];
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
    $chunk = self::CHUNK_SIZE;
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
          try { $this->fileSystem->delete($real_part); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
        }
      }
      return [$archive_uri];
    }

    // Succès : l'original est remplacé par les parts (économie disque).
    try { $this->fileSystem->delete($real_archive); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
    return $parts;
  }

  /**
   * Reassembles parts with batch progress reporting (heartbeat).
   *
   * Reassembles binary-split parts and writes a JSON heartbeat file after
   * each chunk (self::CHUNK_SIZE): {"written": bytes, "total": bytes,
   * "part": i, "parts": n}.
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
    // SEC-13 : refuser les URIs hors staging dès la frontière du service.
    if (!self::isStagingUri($archive_uri)) {
      $this->logger->error('Refusing to assemble archive outside staging schemes: @uri.', ['@uri' => $archive_uri]);
      $context['finished'] = 1;
      return NULL;
    }
    foreach ($parts as $part_uri) {
      if (!self::isStagingUri($part_uri)) {
        $this->logger->error('Refusing to assemble part outside staging schemes: @uri.', ['@uri' => $part_uri]);
        $context['finished'] = 1;
        return NULL;
      }
    }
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
          $context['finished'] = 1;
          return NULL;
        }
        $total += $size;
      }
      $real_target = $this->fileSystem->realpath($this->fileSystem->dirname($archive_uri));
      if (!$real_target) {
        $context['finished'] = 1;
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
    $chunk = self::CHUNK_SIZE;

    while ($sandbox['index'] < $n) {
      $i = $sandbox['index'];
      $real_part = $this->fileSystem->realpath($parts[$i]);
      if (!$real_part || !is_file($real_part)) {
        try { $this->fileSystem->delete($sandbox['real_target']); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
        try { $this->fileSystem->delete($sandbox['heartbeat']); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
        unset($context['sandbox']['combine']);
        $context['finished'] = 1;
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
        $context['finished'] = 1;
        return NULL;
      }
      // Si reprise au milieu d'une part, se positionner (fseek sur la part,
      // le fichier cible est déjà à la bonne taille via append).
      $in = fopen($real_part, 'rb');
      if (!$in) {
        fclose($out);
        unset($context['sandbox']['combine']);
        $context['finished'] = 1;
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
            '@written' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create($sandbox['written']), fn() => format_size($sandbox['written'])),
            '@total' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create($sandbox['total']), fn() => format_size($sandbox['total'])),
            '@pct' => $sandbox['total'] > 0 ? round($sandbox['written'] / $sandbox['total'] * 100, 1) : 0,
          ]);
          return NULL; // Pas terminé : $context['finished'] < 1.
        }
      }
      fclose($in);
      fclose($out);
      $sandbox['index']++;
      $sandbox['offset'] = 0;
      $context['message'] = t('Reassembling archive: part @i/@n done (@written / @total).', [
        '@i' => $i + 1,
        '@n' => $n,
        '@written' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create($sandbox['written']), fn() => format_size($sandbox['written'])),
        '@total' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create($sandbox['total']), fn() => format_size($sandbox['total'])),
      ]);
    }

    // Terminé.
    try { $this->fileSystem->delete($sandbox['heartbeat']); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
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
   * - array of URIs → copied to the staging work dir, then reassembled
   *   with progress;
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
      // SEC-13 : refuser les sources hors staging dès la frontière du service.
      if (!self::isStagingUri($source)) {
        $this->logger->error('Refusing import source outside staging schemes: @uri.', ['@uri' => $source]);
        $context['finished'] = 1;
        return NULL;
      }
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
    // SEC-13 : ne jamais réassembler des URIs hors staging, même si un
    // appelant contourne la validation du formulaire.
    $part_uris = array_values(array_filter($part_uris, [self::class, 'isStagingUri']));
    if (empty($part_uris)) {
      $this->logger->error('No import parts on an allowed staging scheme.');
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
      // BUG-12 : ne pas ignorer un échec de copie, sinon le .zip assemblé
      // serait silencieusement incomplet/corrompu.
      if (!@copy($part['real'], $work_dir . '/' . $part['name'])) {
        $this->logger->error('Could not copy archive part @name to work directory @dir.', [
          '@name' => $part['name'],
          '@dir' => $work_dir,
        ]);
        return NULL;
      }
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
   * Exports album node fields (excluding the media references themselves).
   */
  protected function exportNodeFields(NodeInterface $node): array {
    $data = [
      'bundle' => $node->bundle(),
      'title' => $node->label(),
      'status' => $node->isPublished(),
      'fields' => [],
      'media_order' => [],
      // Accès par lien album->media (allowed_roles, allowed_users,
      // in_album_gallery, visu_public), indexé par ancien mid. Clé additive au
      // manifest (version 1) : media_order reste une liste d'entiers
      // pour les anciens consommateurs.
      'media_link_access' => [],
    ];

    foreach ($node->getFields() as $field_name => $field) {
      // Export all "field_media_album_av_*" fields, plus the
      // field_mav_thumbnail_storage derivative storage field, plus the
      // image, thumbnail and light table style fields, which do not share
      // the prefix.
      if (!in_array($field_name, [
            'field_mav_thumbnail_storage',
            'field_mav_image_style',
            'field_mav_thumbnail_style',
            'field_mav_light_table_style',
            'field_mav_caption_field',
            'field_mav_media_caption_field',
          ], TRUE)
        && strpos($field_name, 'field_media_album_av_') !== 0) {
        continue;
      }
      if ($field_name === 'field_media_album_av_media') {
        foreach ($node->get($field_name)->getValue() as $item) {
          $data['media_order'][] = (int) $item['target_id'];
          // Les colonnes du lien (rôles/utilisateurs autorisés et flag
          // d'affichage dans cet album) font partie du delta, pas du
          // média : sans sérialisation ici, l'import les perdrait et
          // les médias restreints deviendraient publics/visibles.
          $mid = (int) ($item['target_id'] ?? 0);
          if ($mid > 0) {
            $gallery = $item['in_album_gallery'] ?? NULL;
            $visu_public = $item['visu_public'] ?? NULL;
            $data['media_link_access'][(string) $mid] = [
              'allowed_roles' => $this->decodeLinkIdList($item['allowed_roles'] ?? NULL),
              'allowed_users' => $this->decodeLinkIdList($item['allowed_users'] ?? NULL),
              'in_album_gallery' => ($gallery === NULL || $gallery === '') ? NULL : (int) (bool) $gallery,
              'visu_public' => ($visu_public === NULL || $visu_public === '') ? NULL : (int) (bool) $visu_public,
            ];
          }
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
      // Ancien flag global d'affichage, remplacé par in_album_gallery
      // sur le lien album->media et en cours de suppression
      // (update 10314) : ne plus l'exporter, même sur un site qui
      // n'a pas encore appliqué la mise à jour de suppression.
      if ($field_name === 'field_media_album_av_in_gallery') {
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
      elseif ($this->fileNotKnownMissing($file->getFileUri()) && @copy($file->getFileUri(), $files_dir . '/' . $relative)) {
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
        elseif ($this->fileNotKnownMissing($thumbnail->getFileUri()) && @copy($thumbnail->getFileUri(), $files_dir . '/' . $relative)) {
          $entry['files']['thumbnail'] = $relative;
        }
        else {
          // N9 : ne pas dropper silencieusement — le manifest doit refléter
          // l'échec pour que l'import ne confonde pas avec une absence.
          $this->logger->warning('Could not copy thumbnail @uri for media @mid; export entry marked partial.', [
            '@uri' => $thumbnail->getFileUri(),
            '@mid' => $media->id(),
          ]);
          $entry['thumbnail_missing'] = TRUE;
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
   * Returns FALSE only when the URI is known to be absent.
   *
   * The file_exists() function misses S3 objects uploaded directly to the bucket
   * (stale s3fs metadata cache), which used to silently drop source files
   * from exports. An unknown status returns TRUE so the copy is attempted;
   * a failed copy still marks the entry as incomplete upstream.
   */
  protected function fileNotKnownMissing(string $uri): bool {
    if ($this->remoteFileStatus !== NULL) {
      return !$this->remoteFileStatus->isKnownMissing($uri);
    }
    return file_exists($uri);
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

    // SEC-17 : le vid vient d'un manifest importé (non trusted) — refuser
    // tout ce qui n'est pas un identifiant de vocabulaire valide avant de
    // créer quoi que ce soit.
    if (!preg_match('/^[a-z0-9_]{1,32}$/', $vocabulary_id)) {
      $this->logger->error('Refusing to create vocabulary from manifest: invalid vid @vid.', [
        '@vid' => substr((string) $vocabulary_id, 0, 64),
      ]);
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
        // Manifest legacy : l'ancien flag global est supprimé
        // (update 10314), ne pas tenter de l'appliquer au média cible.
        if ($field_name === 'field_media_album_av_in_gallery') {
          continue;
        }
        $fields[$field_name] = $this->remapFieldValues($values, $tid_map);
      }

      // Create the source File entity for the planned target URI, even though
      // the binary is not present on disk yet. The file will be "found" by URI
      // once it is copied to that location (same relative path, other root).
      // N8 : status=0 (temporary) tant que le binaire n'est pas copié — un
      // status=1 permanent sur un fichier absent casserait les listings.
      $file = NULL;
      if ($target_uri !== '') {
        $file = \Drupal\file\Entity\File::create([
          'uri' => $target_uri,
          'status' => 0,
        ]);
        // If the binary was already synced to its target location, record
        // its authoritative size now: core preSave() cannot read it back
        // through an S3-backed wrapper, and no later step revisits this
        // entity in no_files mode.
        $known_size = $this->remoteFileStatus?->getStatus($target_uri)['size'] ?? NULL;
        if ($known_size !== NULL && $known_size > 0) {
          $file->setSize((int) $known_size);
        }
        try {
          $file->save();
        }
        catch (\Exception $e) {
          // N8 : ne pas avaler silencieusement l'échec de création du File.
          $this->logger->warning('no_files: could not create File for target @uri: @error.', [
            '@uri' => $target_uri,
            '@error' => $e->getMessage(),
          ]);
          $file = NULL;
        }
      }

      // N8 : en mode no_files le binaire n'existe pas encore — le média
      // est créé non publié pour ne pas exposer de référence cassée. Il
      // sera publié quand le binaire sera copié à l'URI cible.
      $media = $this->entityTypeManager->getStorage('media')->create([
        'bundle' => $entry['bundle'],
        'name' => $entry['name'],
        'status' => ($no_files ? 0 : ($entry['status'] ? 1 : 0)),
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
          // N8 : ne jamais avaler silencieusement — tracer le champ fautif.
          $this->logger->warning('Could not set field @field on imported media @name: @error.', [
            '@field' => $field_name,
            '@name' => $entry['name'] ?? '',
            '@error' => $e->getMessage(),
          ]);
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
        // N8 : tracer l'échec de sauvegarde du média au lieu de renvoyer NULL
        // silencieusement.
        $this->logger->error('no_files: could not save imported media @name: @error.', [
          '@name' => $entry['name'] ?? '',
          '@error' => $e->getMessage(),
        ]);
        return NULL;
      }
      return $media;
    }

    // Legacy path: source file must be present in the package directory.
    $source_path = $files_dir . '/' . ($entry['files']['source'] ?? '');
    if (!$this->fileNotKnownMissing($source_path)) {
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
      if (\Drupal::hasService('media_album_av_common.derivative_placement')) {
        // Follow the configured thumbnail storage instead of writing the
        // thumbnail next to the source file. Videos use the same stable
        // hashed path as the media_thumbnails plugin, so the hook-generated
        // thumbnail is reused rather than duplicated.
        $thumbnail_storage = \Drupal::service('media_album_av_common.derivative_placement');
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
      // Manifest legacy : l'ancien flag global est supprimé
      // (update 10314), ne pas tenter de l'appliquer au média cible.
      if ($field_name === 'field_media_album_av_in_gallery') {
        continue;
      }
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
      if ($node->hasField('field_mav_light_table_style') && $node->get('field_mav_light_table_style')->isEmpty()) {
        $default_style = $album_config->getPreferredLightTableStyle();
        if ($default_style !== '') {
          $node->set('field_mav_light_table_style', ['value' => $default_style]);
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
    // addMediaToAlbum()/reorderAlbumMedias() ne posent que target_id :
    // restaurer les colonnes du lien (rôles/utilisateurs autorisés,
    // flag d'affichage dans cet album) depuis le manifest, sinon les
    // médias restreints importés deviennent publics et visibles.
    $this->applyMediaLinkAccess($node, $album, $mid_map, $result['field']);
  }

  /**
   * Décode une liste d'identifiants portée par un lien album->media.
   *
   * En base, allowed_roles/allowed_users sont stockés en JSON ; dans le
   * manifest ils sont exportés en tableau. Les deux formes sont
   * acceptées ici (manifest anciens ou fabriqués à la main inclus).
   *
   * @return string[]
   *   Identifiants non vides, dédoublonnés, en chaînes.
   */
  protected function decodeLinkIdList($value): array {
    if (is_string($value)) {
      $value = json_decode($value, TRUE);
    }
    if (!is_array($value)) {
      return [];
    }
    $list = [];
    foreach ($value as $entry) {
      if (is_scalar($entry) && ($entry = trim((string) $entry)) !== '') {
        $list[] = $entry;
      }
    }
    return array_values(array_unique($list));
  }

  /**
   * Restaure les colonnes du lien album->media depuis le manifest.
   *
   * addMediaToAlbum() et reorderAlbumMedias() (media_album_av_common)
   * ne posent que target_id : sans cette restauration, les médias
   * restreints à certains rôles/utilisateurs deviendraient publics, les
   * médias masqués dans l'album source réapparaîtraient et le flag
   * visu_public serait perdu. Les manifests sans media_link_access
   * (anciens exports) sont ignorés : les liens gardent alors les défauts
   * (public, visible, visu_public NULL).
   *
   * Les rôles/uids du manifest inconnus sur le site cible sont
   * détectés et journalisés (warning) mais conservés tels quels :
   * filtrer un rôle inconnu rendrait le lien public si c'était la
   * seule restriction (fail-open), alors que le comportement actuel
   * reste fail-closed (lien inaccessible tant que le rôle n'existe
   * pas sur la cible).
   *
   * @param array $mid_map
   *   Map ancien mid => nouveau mid.
   */
  protected function applyMediaLinkAccess(NodeInterface $node, array $album, array $mid_map, ?string $field_name = NULL): void {
    $access = $album['media_link_access'] ?? [];
    if (!is_array($access) || $access === []) {
      return;
    }
    $by_new_mid = [];
    foreach ($access as $old_mid => $values) {
      if (!is_array($values) || !isset($mid_map[(int) $old_mid])) {
        continue;
      }
      $by_new_mid[(int) $mid_map[(int) $old_mid]] = $values;
    }
    if ($by_new_mid === []) {
      return;
    }

    $this->logUnknownLinkAccess($by_new_mid, (int) $node->id());

    $field = $field_name ?: 'field_media_album_av_media';
    // Recharge le nœud : add/reorder ont pu sauver via leur propre copie.
    $fresh = $this->entityTypeManager->getStorage('node')->load($node->id());
    if (!$fresh instanceof NodeInterface || !$fresh->hasField($field)) {
      return;
    }

    $changed = FALSE;
    foreach ($fresh->get($field) as $item) {
      $mid = (int) ($item->target_id ?? 0);
      if (!isset($by_new_mid[$mid])) {
        continue;
      }
      $values = $by_new_mid[$mid];
      try {
        $roles = $this->decodeLinkIdList($values['allowed_roles'] ?? NULL);
        if (method_exists($item, 'setAllowedRoles')) {
          $item->setAllowedRoles($roles);
        }
        else {
          $item->set('allowed_roles', $roles ? json_encode(array_values($roles)) : NULL);
        }

        $users = array_values(array_unique(array_filter(
          array_map('intval', $this->decodeLinkIdList($values['allowed_users'] ?? NULL)),
          static fn($uid) => $uid > 0
        )));
        if (method_exists($item, 'setAllowedUsers')) {
          $item->setAllowedUsers($users);
        }
        else {
          $item->set('allowed_users', $users ? json_encode($users) : NULL);
        }

        if (array_key_exists('in_album_gallery', $values)) {
          $gallery = $values['in_album_gallery'];
          if ($gallery === NULL || $gallery === '') {
            $item->set('in_album_gallery', NULL);
          }
          elseif (method_exists($item, 'setInAlbumGallery')) {
            $item->setInAlbumGallery((bool) $gallery);
          }
          else {
            $item->set('in_album_gallery', (int) (bool) $gallery);
          }
        }

        if (array_key_exists('visu_public', $values)) {
          $visu_public = $values['visu_public'];
          if ($visu_public === NULL || $visu_public === '' || !(bool) $visu_public) {
            if (method_exists($item, 'setVisuPublic')) {
              $item->setVisuPublic(FALSE);
            }
            else {
              $item->set('visu_public', NULL);
            }
          }
          elseif (method_exists($item, 'setVisuPublic')) {
            $item->setVisuPublic(TRUE);
          }
          else {
            $item->set('visu_public', 1);
          }
        }
        $changed = TRUE;
      }
      catch (\Throwable $e) {
        // Champ cible sans les colonnes du lien (entity_reference
        // standard) : ne pas faire échouer l'import pour autant.
        $this->logger->warning('Could not restore link access for media @mid in album @nid: @error.', [
          '@mid' => $mid,
          '@nid' => $node->id(),
          '@error' => $e->getMessage(),
        ]);
      }
    }

    if ($changed) {
      $fresh->save();
    }
  }

  /**
   * Liste les rôles/uids d'accès inconnus sur le site cible.
   *
   * @param array $by_new_mid
   *   Map nouveau mid => valeurs media_link_access du manifest.
   * @param array $existing_role_ids
   *   Machine names des rôles présents sur la cible.
   * @param array $existing_user_ids
   *   Uids présents sur la cible.
   *
   * @return array{roles: array<string, int[]>, users: array<int, int[]>}
   *   Rôles/uids inconnus, chacun associé aux nouveaux mids concernés.
   */
  protected function findUnknownLinkAccess(array $by_new_mid, array $existing_role_ids, array $existing_user_ids): array {
    $known_roles = array_flip(array_map('strval', $existing_role_ids));
    $known_users = array_flip(array_map('intval', $existing_user_ids));
    $unknown = ['roles' => [], 'users' => []];

    foreach ($by_new_mid as $mid => $values) {
      if (!is_array($values)) {
        continue;
      }
      foreach ($this->decodeLinkIdList($values['allowed_roles'] ?? NULL) as $role) {
        if (!isset($known_roles[$role])) {
          $unknown['roles'][$role][] = (int) $mid;
        }
      }
      foreach ($this->decodeLinkIdList($values['allowed_users'] ?? NULL) as $uid) {
        $uid = (int) $uid;
        if ($uid > 0 && !isset($known_users[$uid])) {
          $unknown['users'][$uid][] = (int) $mid;
        }
      }
    }

    return $unknown;
  }

  /**
   * Journalise les rôles/uids d'accès inconnus sans les modifier.
   *
   * Les valeurs restent restaurées telles quelles par
   * applyMediaLinkAccess() (fail-closed) : seul un warning est émis,
   * regroupé par rôle/uid inconnu, pour que l'admin cible crée le
   * rôle ou corrige les liens concernés.
   *
   * @param array $by_new_mid
   *   Map nouveau mid => valeurs media_link_access du manifest.
   */
  protected function logUnknownLinkAccess(array $by_new_mid, int $nid): void {
    try {
      $existing_roles = array_keys($this->entityTypeManager
        ->getStorage('user_role')
        ->loadMultiple());

      $candidate_uids = [];
      foreach ($by_new_mid as $values) {
        if (!is_array($values)) {
          continue;
        }
        foreach ($this->decodeLinkIdList($values['allowed_users'] ?? NULL) as $uid) {
          $uid = (int) $uid;
          if ($uid > 0) {
            $candidate_uids[] = $uid;
          }
        }
      }
      $existing_users = $candidate_uids === [] ? [] : array_keys($this->entityTypeManager
        ->getStorage('user')
        ->loadMultiple(array_values(array_unique($candidate_uids))));

      $unknown = $this->findUnknownLinkAccess($by_new_mid, $existing_roles, $existing_users);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Could not verify imported link access roles/users for album @nid: @error.', [
        '@nid' => $nid,
        '@error' => $e->getMessage(),
      ]);
      return;
    }

    foreach ($unknown['roles'] as $role => $mids) {
      $this->logger->warning('Import: unknown role @role referenced by @count album->media link(s) in album @nid (media @mids). Kept as-is (fail-closed): create the role on this site or fix the links.', [
        '@role' => $role,
        '@count' => count($mids),
        '@nid' => $nid,
        '@mids' => $this->formatMidList($mids),
      ]);
    }
    foreach ($unknown['users'] as $uid => $mids) {
      $this->logger->warning('Import: unknown user @uid referenced by @count album->media link(s) in album @nid (media @mids). Kept as-is: this uid matches no account on this site (it may also belong to a different account).', [
        '@uid' => $uid,
        '@count' => count($mids),
        '@nid' => $nid,
        '@mids' => $this->formatMidList($mids),
      ]);
    }
  }

  /**
   * Formate une liste de mids pour un log (tronquée au-delà de 20).
   *
   * @param int[] $mids
   */
  protected function formatMidList(array $mids): string {
    $shown = implode(', ', array_slice($mids, 0, 20));
    if (count($mids) > 20) {
      $shown .= ', …';
    }
    return $shown;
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
