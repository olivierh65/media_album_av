/**
 * @file
 * Fallback placeholder for broken read-only media thumbnails.
 */

(function (Drupal) {
  'use strict';

  const PLACEHOLDER_URL = '/core/misc/icons/55565b/media.svg';

  function applyPlaceholder(img) {
    if (img.dataset.placeholderApplied === '1') {
      return;
    }
    img.dataset.placeholderApplied = '1';
    img.src = PLACEHOLDER_URL;
    img.classList.add(
      'media-directories-browser-widget__preview-img--placeholder',
    );
  }

  Drupal.behaviors.mediaAlbumAvReadonlyMediaBrowser = {
    attach: function (context) {
      once(
        'media-album-av-readonly-media-fallback',
        '.media-album-av-readonly img.media-directories-browser-widget__preview-img',
        context,
      ).forEach(function (img) {
        img.addEventListener('error', function () {
          applyPlaceholder(img);
        });
        if (img.complete && img.naturalWidth === 0) {
          applyPlaceholder(img);
        }
      });
    },
  };
})(Drupal);
