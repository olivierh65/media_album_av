<?php

namespace Drupal\media_album_av\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\File\FileSystemInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Receives album import archives chunk by chunk (resumable upload).
 *
 * Why chunked upload instead of managed_file?
 * - managed_file uploads the whole file in one HTTP request: no progress
 *   detail, and PHP limits (upload_max_filesize / post_max_size) kill GB
 *   uploads. A 1 GB .zip.partN typically exceeds those limits.
 * - Here the browser splits each file into 8 MB chunks (POST JSON). The
 *   server appends them to temporary://album-import-chunks/<token>/<name>.
 *   An interrupted upload resumes by asking which chunk is next.
 * - Once all chunks are received, the file is validated (.zip / .zip.partN)
 *   and moved to the staging dir (private://album-import/ by default) for
 *   the assembleImportPackage() batch operation.
 */
class ExportUploadController extends ControllerBase {

  /**
   * Chunk size expected from the browser (must match the JS).
   */
  const CHUNK_SIZE = 8 * 1024 * 1024;

  /**
   * Schemes allowed for staging (upload + reassembly + extraction).
   *
   * temporary:// = /tmp (souvent un tmpfs limité + PrivateTmp PHP-FPM) ;
   * private:// = disque, quasi illimité. Défaut : private.
   */
  const STAGING_SCHEMES = ['temporary', 'private'];

  const DEFAULT_STAGING_SCHEME = 'private';

  /**
   * Returns the upload status for a file (for resume).
   *
   * GET ?token=...&name=...&scheme=private → {"received": bytes, "chunkSize": int}
   */
  public function status(Request $request): JsonResponse {
    $token = $this->sanitizeToken($request->query->get('token', ''));
    $name = $this->sanitizeName($request->query->get('name', ''));
    $scheme = $this->sanitizeScheme($request->query->get('scheme', ''));
    $path = $this->chunkPath($token, $name, $scheme);
    return new JsonResponse([
      'received' => ($path && is_file($path)) ? filesize($path) : 0,
      'chunkSize' => self::CHUNK_SIZE,
    ]);
  }

  /**
   * Receives one chunk (POST: token, name, offset, chunk as base64 in JSON).
   *
   * Returns {"received": bytes, "complete": bool, "uri": string|null}.
   * When complete, "uri" is the final temporary://album-import/... URI.
   */
  public function upload(Request $request): JsonResponse {
    // SEC-3 : endpoint state-changing (écriture de fichiers) => CSRF requis.
    $this->assertCsrf($request);
    @set_time_limit(0);
    $data = json_decode($request->getContent(), TRUE);
    if (!is_array($data)) {
      throw new BadRequestHttpException('Invalid JSON body.');
    }
    $token = $this->sanitizeToken($data['token'] ?? '');
    $name = $this->sanitizeName($data['name'] ?? '');
    $scheme = $this->sanitizeScheme($data['scheme'] ?? '');
    $offset = (int) ($data['offset'] ?? -1);
    $chunk_b64 = $data['chunk'] ?? NULL;
    if ($token === '' || $name === '' || $offset < 0 || !is_string($chunk_b64)) {
      throw new BadRequestHttpException('Missing token, name, offset or chunk.');
    }
    $chunk = base64_decode($chunk_b64, TRUE);
    if ($chunk === FALSE) {
      throw new BadRequestHttpException('Invalid base64 chunk.');
    }
    if (strlen($chunk) > self::CHUNK_SIZE + 1024) {
      throw new BadRequestHttpException('Chunk too large.');
    }

    $file_system = \Drupal::service('file_system');
    // Créer explicitement le dossier du token (prepareDirectory sur
    // l'URI complète, pas seulement sur le parent : chunkPath() ne crée
    // que album-import-chunks/, pas album-import-chunks/<token>/, d'où
    // fopen() → "No such file or directory" → "Cannot write chunk.").
    $dir_uri = $scheme . '://album-import-chunks/' . $token;
    $dir_copy = $dir_uri;
    if (!$file_system->prepareDirectory($dir_copy, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      throw new BadRequestHttpException('Cannot create upload directory.');
    }
    $path = $this->chunkPath($token, $name, $scheme);
    if ($path === NULL) {
      throw new BadRequestHttpException('Cannot resolve upload path.');
    }
    // Ceinture et bretelles : le décorateur file_system (s3fs en prod)
    // peut rapporter un succès sans avoir créé le dossier local.
    $chunk_dir = dirname($path);
    if (!is_dir($chunk_dir) && !@mkdir($chunk_dir, 0775, TRUE) && !is_dir($chunk_dir)) {
      throw new BadRequestHttpException('Cannot create upload directory.');
    }

    // Vérifier l'offset (reprise) : doit correspondre à la taille actuelle.
    $current = is_file($path) ? filesize($path) : 0;
    if ($offset !== $current) {
      // Désynchronisé : dire au client où reprendre.
      return new JsonResponse(['received' => $current, 'complete' => FALSE, 'uri' => NULL, 'resync' => TRUE]);
    }

    $fh = fopen($path, 'ab');
    if (!$fh) {
      throw new BadRequestHttpException('Cannot write chunk.');
    }
    fwrite($fh, $chunk);
    fclose($fh);
    clearstatcache(TRUE, $path);
    $received = filesize($path);

    $total = (int) ($data['total'] ?? 0);
    $complete = ($total > 0 && $received >= $total);
    $final_uri = NULL;
    if ($complete) {
      $final_uri = $this->finalize($token, $name, $path, $scheme);
      if ($final_uri === NULL) {
        throw new BadRequestHttpException('Invalid archive file.');
      }
    }
    return new JsonResponse([
      'received' => $received,
      'complete' => $complete,
      'uri' => $final_uri,
    ]);
  }

  /**
   * Validates and moves a completed upload to the import dir.
   *
   * @return string|null
   *   Final URI or NULL if the filename is not an allowed archive.
   */
  protected function finalize(string $token, string $name, string $path, string $scheme): ?string {
    if (!preg_match('/\.zip(\.part\d+)?$/', $name)) {
      try { \Drupal::service('file_system')->delete($path); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
      return NULL;
    }
    $file_system = \Drupal::service('file_system');
    $dest_dir = $scheme . '://album-import/' . $token;
    $dest_copy = $dest_dir;
    $file_system->prepareDirectory($dest_copy, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $dest_real = $file_system->realpath($dest_dir);
    if (!$dest_real) {
      return NULL;
    }
    $dest = $dest_real . '/' . $name;
    // Éviter les collisions entre deux uploads du même nom.
    if (file_exists($dest)) {
      $dest = $dest_real . '/' . time() . '-' . $name;
    }
    if (!@rename($path, $dest)) {
      return NULL;
    }
    // Nettoyer le dossier de chunks s'il est vide.
    $chunk_dir = dirname($path);
    if (is_dir($chunk_dir) && count(scandir($chunk_dir)) === 2) {
      @rmdir($chunk_dir);
    }
    return $scheme . '://album-import/' . $token . '/' . basename($dest);
  }

  /**
   * Resolves the on-disk path of an in-progress upload, confined to base.
   */
  protected function chunkPath(string $token, string $name, string $scheme): ?string {
    if ($token === '' || $name === '') {
      return NULL;
    }
    $base_uri = $scheme . '://album-import-chunks';
    $file_system = \Drupal::service('file_system');
    $base_real = $file_system->realpath($base_uri);
    if (!$base_real) {
      $copy = $base_uri;
      $file_system->prepareDirectory($copy, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $base_real = $file_system->realpath($base_uri);
    }
    if (!$base_real) {
      return NULL;
    }
    $dir = $base_real . '/' . $token;
    $path = $dir . '/' . $name;
    // Confinement : rester sous la base (token/name déjà assainis).
    if (strpos($path, $base_real) !== 0) {
      throw new AccessDeniedHttpException();
    }
    return $path;
  }

  /**
   * Returns live reassembly/extraction progress for the import batch.
   *
   * GET ?dir=<work dir URI, urlencoded> → JSON:
   * {"phase": "reassemble"|"extract"|"done"|"idle",
   *  "written": bytes, "total": bytes, "part": i, "parts": n,
   *  "files_done": int, "files_total": int}
   *
   * - Reassembly: reads the heartbeat file written by combineWithProgress()
   *   (<target>.progress.json) + the current target size as fallback.
   * - Extraction: counts files already present in the extract dir vs the
   *   expected total stored in state by the batch.
   * Only URIs under temporary://album-import* are accepted.
   */
  public function importProgress(Request $request): JsonResponse {
    $dir = (string) $request->query->get('dir', '');
    // Formes acceptées : <scheme>://album-import-parts-<ts> (work dir),
    // <scheme>://album-import/<token> (uploads), <scheme>://album-import-<ts>.
    if (!preg_match('#^(temporary|private)://album-import[^/]*(/[^/]+)?$#', $dir)) {
      throw new BadRequestHttpException('Invalid directory.');
    }
    $file_system = \Drupal::service('file_system');
    $real = $file_system->realpath($dir);
    $out = ['phase' => 'idle', 'written' => 0, 'total' => 0, 'part' => 0, 'parts' => 0, 'files_done' => 0, 'files_total' => 0];
    if (!$real || !is_dir($real)) {
      return new JsonResponse($out);
    }
    // 1. Heartbeat de réassemblage (le plus récent).
    $heartbeats = glob($real . '/*.progress.json') ?: [];
    if (!empty($heartbeats)) {
      usort($heartbeats, function ($a, $b) { return filemtime($b) <=> filemtime($a); });
      $hb = json_decode(@file_get_contents($heartbeats[0]), TRUE);
      if (is_array($hb)) {
        $out['phase'] = 'reassemble';
        $out['written'] = (int) ($hb['written'] ?? 0);
        $out['total'] = (int) ($hb['total'] ?? 0);
        $out['part'] = (int) ($hb['part'] ?? 0);
        $out['parts'] = (int) ($hb['parts'] ?? 0);
        // Fallback : taille réelle du .zip en cours (réponse à "est-il
        // possible de vérifier la taille du fichier en reconstruction ?" :
        // oui, c'est exactement ce heartbeat + cette taille).
        $target = substr($heartbeats[0], 0, -strlen('.progress.json'));
        if (is_file($target)) {
          $out['written'] = max($out['written'], (int) filesize($target));
        }
        return new JsonResponse($out);
      }
    }
    // 2. .zip final présent mais pas encore extrait → phase extraction.
    $zips = glob($real . '/*.zip') ?: [];
    if (!empty($zips)) {
      $out['phase'] = 'extract';
      $out['written'] = (int) filesize($zips[0]);
      $out['total'] = $out['written'];
      return new JsonResponse($out);
    }
    // 3. Dossier avec manifest → terminé.
    if (is_file($real . '/manifest.json')) {
      $out['phase'] = 'done';
      return new JsonResponse($out);
    }
    return new JsonResponse($out);
  }

  /**
   * Checks the X-CSRF-Token header for state-changing endpoints.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   */
  protected function assertCsrf(Request $request): void {
    $token = (string) $request->headers->get('X-CSRF-Token', '');
    if ($token === '' || !\Drupal::csrfToken()->validate($token)) {
      throw new AccessDeniedHttpException('Invalid or missing CSRF token.');
    }
  }

  /**
   * Sanitizes the staging scheme (private by default, temporary allowed).
   */
  protected function sanitizeScheme($scheme): string {
    $scheme = (string) $scheme;
    return in_array($scheme, self::STAGING_SCHEMES, TRUE) ? $scheme : self::DEFAULT_STAGING_SCHEME;
  }

  /**
   * Sanitizes the upload token (alphanumeric, 64 chars max).
   */
  protected function sanitizeToken($token): string {
    $token = (string) $token;
    if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $token)) {
      throw new BadRequestHttpException('Invalid upload token.');
    }
    return $token;
  }

  /**
   * Sanitizes the archive filename.
   */
  protected function sanitizeName($name): string {
    $name = basename((string) $name);
    if ($name === '' || $name[0] === '.' || strpos($name, '..') !== FALSE) {
      throw new BadRequestHttpException('Invalid file name.');
    }
    if (!preg_match('/\.zip(\.part\d+)?$/', $name)) {
      throw new BadRequestHttpException('Only .zip / .zip.partN files are allowed.');
    }
    return $name;
  }

}
