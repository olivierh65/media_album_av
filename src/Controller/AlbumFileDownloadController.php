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

  /**
   * Downloads a private file with HMAC validation.
   */
  public function download(Request $request, $scheme = 'private'): Response {
    $target = $request->query->get('file');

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

  /**
   * Checks that a ?file= target cannot escape its scheme directory.
   *
   * @param string $target
   *   Raw ?file= value.
   *
   * @return bool
   *   TRUE if the target is a plain relative path without traversal.
   */
  public static function isSafeFileTarget(string $target): bool {
    if ($target === '' || $target[0] === '/' || $target[0] === '\\') {
      return FALSE;
    }
    // No stream wrapper injection (scheme://) and no null bytes.
    if (str_contains($target, '://') || str_contains($target, "\0")) {
      return FALSE;
    }
    // No traversal segments and no Windows drive letters.
    foreach (explode('/', str_replace('\\', '/', $target)) as $segment) {
      if ($segment === '..' || ($segment !== '' && preg_match('/^[A-Za-z]:$/', $segment))) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Checks that a resolved realpath stays under the scheme root.
   *
   * @param string $realpath
   *   Resolved absolute path.
   * @param string $scheme
   *   Stream wrapper scheme.
   *
   * @return bool
   *   TRUE if confined, FALSE otherwise (or if the root is unknown).
   */
  public static function isUnderSchemeRoot(string $realpath, string $scheme): bool {
    $root = \Drupal::service('file_system')->realpath($scheme . '://');
    if (!$root) {
      return FALSE;
    }
    $root = rtrim($root, '/\\') . DIRECTORY_SEPARATOR;
    return str_starts_with($realpath, $root);
  }

}
