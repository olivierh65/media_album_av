<?php

namespace Drupal\media_album_av\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Liste les modifications de routes pour media_album_av.
 */
class RouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection) {
    // SEC-16: only hijack the album-scoped routes. system.files (public
    // downloads site-wide) stays with core so a regression here cannot
    // break serving of every private/public file on the site.
    if ($route = $collection->get('system.private_file_download')) {
      $route->setDefault('_controller', '\Drupal\media_album_av\Controller\AlbumFileDownloadController::download');
    }
    if ($route = $collection->get('image.style_private')) {
      $route->setDefault('_controller',
      '\Drupal\media_album_av\Controller\AlbumImageStyleDownloadController::deliver');
    }
  }

}
