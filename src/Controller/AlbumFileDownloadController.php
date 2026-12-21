<?php

namespace Drupal\media_album_av\Controller;

use Drupal\system\FileDownloadController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controller for secure album file downloads.
 *
 * This controller extends FileDownloadController but uses a simpler
 * constructor to avoid issues with s3fs route subscriber during container build.
 * Dependencies are retrieved via \Drupal::service() for compatibility.
 *
 * Security (SEC-14): the ?file= parameter is confined — no directory
 * traversal (..), no absolute paths, no stream wrapper injection — and the
 * resolved realpath must stay under the scheme root. The HMAC token is bound
 * to the exact file value, so mutating ?file= invalidates the token.
 */
class AlbumFileDownloadController extends FileDownloadController {

  use DownloadSafetyTrait;

  /**
   * Downloads a private file with HMAC validation.
   */
  public function download(Request $request, $scheme = 'private'): Response {
    $target = $request->query->get('file');

    // Generated thumbnails and their derivatives share one storage layout
    // (albumav_thumbnails/styles/{style}/...). Already rendered URLs still
    // point to the image system path: map them before any access check so
    // the request is served from the homogeneous location.
    if (is_string($target) && ($relocated = self::relocateThumbnailDerivativeTarget($target)) !== NULL) {
      $request->query->set('file', $relocated);
      $target = $relocated;
    }

    $n_id = $request->query->get('n_id');
    $m_id = $request->query->get('m_id');

    // Validate n_id is a valid integer before attempting to load.
    if (!is_numeric($n_id) || $n_id <= 0) {
      return parent::download($request, $scheme);
    }

    // Confine the file target (SEC-14): reject traversal, absolute paths
    // and embedded stream wrappers before building the URI.
    if (!is_string($target) || !self::isSafeFileTarget($target)) {
      return parent::download($request, $scheme);
    }
    $uri = $scheme . '://' . $target;

    $node = \Drupal::entityTypeManager()
      ->getStorage('node')
      ->load((int) $n_id);

    // Verify user has access to view the node (and thus album images).
    if ($node && $node->access('view')) {
      /** @var \Drupal\media_album_av\Service\SecureTokenService $secure_token_service */
      $secure_token_service = \Drupal::service('media_album_av.secure_token');
      if ($scheme === 'private' && $secure_token_service->validateToken($request, \Drupal::currentUser(), $target)) {
        $file_system = \Drupal::service('file_system');
        $realpath = $file_system->realpath($uri);

        // Verify physical existence AND confinement under the scheme root:
        // realpath() resolves symlinks and .., so a target that escaped
        // (e.g. via a symlink) is rejected here.
        if ($realpath && file_exists($realpath) && self::isUnderSchemeRoot($realpath, $scheme)) {
          $headers = [
            'Cache-Control' => 'private, no-cache, must-revalidate',
          ];

          // Comme le natif FileDownloadController : $public = FALSE pour
          // préserver nos en-têtes (TRUE forçait setPublic() qui écrase
          // Cache-Control en "public" et casse le streaming vidéo).
          return new \Symfony\Component\HttpFoundation\BinaryFileResponse($uri, 200, $headers, FALSE);
        }
      }
    }

    // Fallback: Let core handle it (hooks will apply).
    return parent::download($request, $scheme);
  }

}
