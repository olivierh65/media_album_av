(function ($, Drupal, once) {
  'use strict';

  Drupal.behaviors.mediaAlbumMediaReferenceWidget = {
    attach: function (context, settings) {
      $(once('media-album-media-reference', '.media-album-media-reference-widget', context)).each(function () {
        const $widget = $(this);
        const $targetId = $widget.find('[data-drupal-selector="edit-target-id"]');
        const $allowedRoles = $widget.find('[data-drupal-selector="edit-allowed-roles"]');
        const $allowedUsers = $widget.find('[data-drupal-selector="edit-allowed-users"]');

        // When media is selected, we could auto-populate roles from media terms if needed.
        // For now, just ensure the hidden fields are properly updated.
        $widget.on('change', 'input, select', function () {
          // Trigger change on parent for form validation.
          $widget.trigger('mediaAlbumMediaReferenceChange');
        });
      });
    }
  };

  /**
   * Custom element type for the composite widget.
   */
  Drupal.webform = Drupal.webform || {};
  Drupal.webform.elements = Drupal.webform.elements || {};

  Drupal.webform.elements.media_album_media_reference_widget = function (element) {
    // This is handled by the behavior above.
    return element;
  };

})(jQuery, Drupal, once);