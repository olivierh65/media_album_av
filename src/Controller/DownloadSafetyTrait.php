<?php

namespace Drupal\media_album_av\Controller;

/**
 * Shared path-confinement helpers for album file/image-style downloads.
 *
 * SEC-14/15: the ?file= parameter must never escape its stream wrapper. These
 * helpers were duplicated between AlbumFileDownloadController (static call) and
 * AlbumImageStyleDownloadController; extracting them here removes the hard
 * class coupling (P2 refactor) and makes them unit-testable.
 */
trait DownloadSafetyTrait {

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

  /**
   * Maps a legacy image-style target of a generated thumbnail.
   *
   * Image style derivatives of generated video/media thumbnails used to be
   * written by the image system to
   * private://styles/{style}/private/albumav_thumbnails/{path}. They now live
   * in the homogeneous layout
   * private://albumav_thumbnails/styles/{style}/{path} (see
   * DerivativePlacementService), while already rendered URLs keep the old
   * path.
   *
   * @param string $target
   *   Raw ?file= value.
   *
   * @return string|null
   *   The homogenized target, or NULL when the target is not a generated
   *   thumbnail derivative.
   */
  public static function relocateThumbnailDerivativeTarget(string $target): ?string {
    if (!preg_match('#^styles/([A-Za-z0-9_]+)/private/albumav_thumbnails/(.+)$#', $target, $matches)) {
      return NULL;
    }
    $relocated = 'albumav_thumbnails/styles/' . $matches[1] . '/' . $matches[2];
    return self::isSafeFileTarget($relocated) ? $relocated : NULL;
  }

}
