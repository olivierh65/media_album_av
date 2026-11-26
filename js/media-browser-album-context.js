/**
 * @file
 * Propagates the album context (album_id) into media_directories_ui AJAX calls.
 *
 * The entity browser widget patches drupalSettings.media_directories.url
 * with ?album_id=, but Drupal.ajax({url, submit}) posts `submit` as POST
 * data and the query string can be lost on subsequent round-trips (type tab
 * clicks rebuild the upload form without album_id). This behavior wraps
 * Drupal.MediaBrowser.getUrl() so every media.add URL carries album_id, and
 * also injects album_id into the POST payload of media.add calls.
 */
(function ($, Drupal, drupalSettings) {
  'use strict';

  Drupal.behaviors.mediaAlbumAvBrowserContext = {
    attach: function (context, settings) {
      if (typeof Drupal.MediaBrowser === 'undefined' || !Drupal.MediaBrowser.getUrl) {
        return;
      }
      // Patch once.
      if (Drupal.MediaBrowser.getUrl._mediaAlbumAvPatched) {
        return;
      }
      var originalGetUrl = Drupal.MediaBrowser.getUrl;
      Drupal.MediaBrowser.getUrl = function (actionName) {
        var url = originalGetUrl(actionName);
        var albumId = (drupalSettings.media_album_av && drupalSettings.media_album_av.album_id)
          ? drupalSettings.media_album_av.album_id
          : null;
        if (actionName === 'media.add' && albumId && url && url.indexOf('album_id=') === -1) {
          url += (url.indexOf('?') !== -1 ? '&' : '?') + 'album_id=' + encodeURIComponent(albumId);
        }
        return url;
      };
      Drupal.MediaBrowser.getUrl._mediaAlbumAvPatched = true;

      // Also patch Drupal.ajax to inject album_id into POST data for
      // media.add calls (covers toolbar clicks that build submit: {...}).
      if (!Drupal.ajax._mediaAlbumAvPatched && Drupal.ajax) {
        var originalAjax = Drupal.ajax;
        Drupal.ajax = function (settings) {
          if (settings && settings.url && settings.url.indexOf('/media/add') !== -1) {
            var albumId = (drupalSettings.media_album_av && drupalSettings.media_album_av.album_id)
              ? drupalSettings.media_album_av.album_id
              : null;
            if (albumId) {
              settings.submit = settings.submit || {};
              if (!settings.submit.album_id) {
                settings.submit.album_id = albumId;
              }
              if (settings.url.indexOf('album_id=') === -1) {
                settings.url += (settings.url.indexOf('?') !== -1 ? '&' : '?') + 'album_id=' + encodeURIComponent(albumId);
              }
            }
          }
          return originalAjax.call(this, settings);
        };
        // Preserve static properties.
        Object.keys(originalAjax).forEach(function (key) {
          Drupal.ajax[key] = originalAjax[key];
        });
        Drupal.ajax._mediaAlbumAvPatched = true;
      }
    }
  };
})(jQuery, Drupal, drupalSettings);
