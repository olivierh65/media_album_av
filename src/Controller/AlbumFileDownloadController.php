<?php

namespace Drupal\media_album_av\Controller;

use Drupal\system\FileDownloadController;
use Drupal\media_album_av\Service\SecureTokenService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Controller for secure album file downloads.
 *
 * This controller extends FileDownloadController but uses a simpler
 * constructor to avoid issues with s3fs route subscriber during container build.
 * Dependencies are retrieved via \Drupal::service() for compatibility.
 */
class AlbumFileDownloadController extends FileDownloadController {

  /**
   * Downloads a private file with HMAC validation.
   */
  public function download(Request $request, $scheme = 'private'): Response {
    $target = $request->query->get('file');
    $uri = $scheme . '://' . $target;

    $n_id = $request->query->get('n_id');
    $m_id = $request->query->get('m_id');

    // Validate n_id is a valid integer before attempting to load.
    if (!is_numeric($n_id) || $n_id <= 0) {
      return parent::download($request, $scheme);
    }

    $node = \Drupal::entityTypeManager()
      ->getStorage('node')
      ->load((int) $n_id);

    // Verify user has access to view the node (and thus album images).
    if ($node && $node->access('view')) {
      /** @var \Drupal\media_album_av\Service\SecureTokenService $secure_token_service */
      $secure_token_service = \Drupal::service('media_album_av.secure_token');
      if ($scheme === 'private' && $secure_token_service->validateToken($request, \Drupal::currentUser())) {
        $file_system = \Drupal::service('file_system');
        $realpath = $file_system->realpath($uri);

        // Verify physical existence.
        if ($realpath && file_exists($realpath)) {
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