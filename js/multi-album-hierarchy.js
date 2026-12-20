/**
 * @file
 * Draggable term order for the multi-album grouping settings.
 *
 * Each .mav-term-list is backed by a hidden input (data-order-id) whose
 * value is the comma-separated list of term IDs in DOM order.
 */
(function (Drupal, once) {
  'use strict';

  function syncOrder(list, input) {
    var ids = [];
    list.querySelectorAll('[data-tid]').forEach(function (item) {
      ids.push(item.getAttribute('data-tid'));
    });
    input.value = ids.join(',');
  }

  Drupal.behaviors.mavMultiAlbumTermOrder = {
    attach: function (context) {
      once('mav-multi-album-term-order', '.mav-term-list', context).forEach(function (list) {
        var orderId = list.getAttribute('data-order-id') || '';
        // Drupal peut rendre l'id sur data-drupal-selector plutôt que id.
        var input = document.getElementById(orderId)
          || document.querySelector('[data-drupal-selector="' + orderId + '"]');
        if (!input) {
          return;
        }
        // Toujours resynchroniser à l'ouverture (valeur initiale = ordre PHP).
        syncOrder(list, input);
        if (window.Sortable) {
          window.Sortable.create(list, {
            handle: '.mav-term-handle',
            draggable: '.mav-term-item',
            animation: 150,
            ghostClass: 'mav-term-ghost',
            chosenClass: 'mav-term-chosen',
            onSort: function () {
              syncOrder(list, input);
            }
          });
        }
      });
    }
  };
})(Drupal, once);
