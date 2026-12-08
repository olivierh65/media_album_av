<?php

namespace Drupal\media_album_av\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Streams album export archives stored under private://.
 *
 * Why a dedicated controller instead of a direct file URL?
 * - temporary:// (/tmp) is NOT web-accessible and FileUrlGenerator cannot
 *   produce a working HTTP URL for it.
 * - private:// files are served by Drupal (/system/files) but a dedicated
 *   route gives us: permission check, path confinement, Content-Disposition
 *   attachment, Accept-Ranges + automatic Range support (resume) via
 *   BinaryFileResponse, and correct handling of very large files (several GB,
 *   streamed without loading into memory).
 */
class ExportDownloadController extends ControllerBase {

  /**
   * Allowed export base directory (URI).
   */
  const EXPORT_BASE_URI = 'private://album-export';

  /**
   * Streams one export file.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   Request with ?file=<relative path inside private://album-export>.
   *
   * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
   *   The streamed download response (supports Range / resume).
   */
  public function download(Request $request): BinaryFileResponse {
    $realpath = $this->resolvePath($request);
    // SEC-8 : un utilisateur ne peut télécharger que les archives listées
    // dans SON tempstore (donc exportées par lui).
    $this->assertOwnedDownload($request);

    // Pas de limite de temps pour les archives de plusieurs Go.
    @set_time_limit(0);
    // Couper le output buffering pour streamer.
    while (ob_get_level() > 0) {
      @ob_end_clean();
    }

    $size = filesize($realpath);
    $etag = '"' . $size . '-' . filemtime($realpath) . '"';
    $response = new BinaryFileResponse($realpath, 200, [
      'Content-Type' => 'application/zip',
      'Accept-Ranges' => 'bytes',
      'Cache-Control' => 'private, no-cache, must-revalidate',
      'ETag' => $etag,
      // Exposer la taille au JS (fetch ne voit que les headers exposés en CORS ;
      // même origine ici, mais explicite = robuste).
      'X-Archive-Size' => (string) $size,
      'X-Archive-Name' => basename($realpath),
    ], FALSE);
    // Attachment => force le téléchargement avec le bon nom de fichier.
    $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, basename($realpath));
    // Active la gestion des requêtes Range (reprise) et l'envoi par chunks.
    // BinaryFileResponse gère If-Range / Range automatiquement dans prepare().
    return $response;
  }

  /**
   * File size probe for the progress UI (HEAD or ?probe=1).
   *
   * Returns JSON: {"name": ..., "size": bytes}. Lets the browser display the
   * expected size and compute % / speed / ETA before downloading.
   */
  public function probe(Request $request): JsonResponse {
    $realpath = $this->resolvePath($request);
    $this->assertOwnedDownload($request);
    return new JsonResponse([
      'name' => basename($realpath),
      'size' => filesize($realpath),
    ]);
  }

  /**
   * Resolves and confines the ?file= parameter to the export base dir.
   *
   * @return string
   *   Real path of the archive.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   */
  protected function resolvePath(Request $request): string {
    $relative = (string) $request->query->get('file', '');
    // Confinement strict : pas de chemin absolu, pas de "..", pas de scheme.
    $relative = trim($relative, "/");
    if ($relative === '' || strpos($relative, '..') !== FALSE || strpos($relative, ':') !== FALSE || $relative[0] === '.') {
      throw new NotFoundHttpException();
    }
    // N'autoriser que les archives produites par l'export.
    if (!preg_match('/\.zip(\.part\d+)?$/', $relative)) {
      throw new NotFoundHttpException();
    }

    $uri = self::EXPORT_BASE_URI . '/' . $relative;
    $file_system = \Drupal::service('file_system');
    $realpath = $file_system->realpath($uri);
    if (!$realpath || !is_file($realpath) || !is_readable($realpath)) {
      throw new NotFoundHttpException();
    }

    // Double confinement : le chemin réel doit rester sous le dossier d'export.
    $base_real = $file_system->realpath(self::EXPORT_BASE_URI);
    if (!$base_real || strpos($realpath, $base_real) !== 0) {
      throw new AccessDeniedHttpException();
    }
    return $realpath;
  }

  /**
   * Marks the export download for a given file as done (auto-download
   * suppression). POST ?file=<relative path> + X-CSRF-Token header.
   *
   * SEC-2/SEC-4 : state-changing endpoint => POST + CSRF token.
   * SEC-8 : only the owner's own tempstore entries may be updated.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   Request with ?file=<relative path inside private://album-export>.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   {"ok": true} on success.
   */
  public function done(Request $request): JsonResponse {
    $this->assertCsrf($request);

    $relative = trim((string) $request->query->get('file', ''), "/");
    // Confinement strict.
    if ($relative === '' || strpos($relative, '..') !== FALSE || strpos($relative, ':') !== FALSE || $relative[0] === '.') {
      return new JsonResponse(['ok' => FALSE], 400);
    }
    $this->assertOwnedDownload($request);

    $tempstore = \Drupal::service('tempstore.private')->get('media_album_av');
    $downloads = $tempstore->get('export_downloads') ?? [];

    foreach ($downloads as &$download) {
      if ($download['relative'] === $relative) {
        $download['done'] = TRUE;
        break;
      }
    }
    unset($download);

    if (!empty($downloads)) {
      $tempstore->set('export_downloads', $downloads);
    }
    else {
      $tempstore->delete('export_downloads');
    }

    return new JsonResponse(['ok' => TRUE]);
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
   * Ensures the requested file belongs to the current user's export list and
   * that the exported album is still viewable by that user.
   *
   * SEC-8 : le tempstore.private est scopé par utilisateur et le uid est
   * obligatoire. SEC-9 : en plus de la propriété tempstore, on re-vérifie
   * l'accès au nœud de façon indépendante (defense in depth) — une entrée
   * sans nid est rejetée (fail-closed).
   *
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   */
  protected function assertOwnedDownload(Request $request): void {
    $relative = trim((string) $request->query->get('file', ''), '/');
    $downloads = \Drupal::service('tempstore.private')->get('media_album_av')->get('export_downloads') ?? [];
    $uid = (int) \Drupal::currentUser()->id();
    foreach ($downloads as $download) {
      if (($download['relative'] ?? NULL) !== $relative
        || !array_key_exists('uid', $download)
        || (int) $download['uid'] !== $uid) {
        continue;
      }
      // SEC-9 : re-check indépendant de l'accès au nœud exporté.
      $nid = (int) ($download['nid'] ?? 0);
      if ($nid <= 0) {
        continue;
      }
      $album = \Drupal::entityTypeManager()->getStorage('node')->load($nid);
      if ($album && $album->access('view')) {
        return;
      }
    }
    throw new AccessDeniedHttpException('Download not owned by the current user.');
  }

}
