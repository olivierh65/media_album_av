/**
 * @file
 * Behavior JS du tableau de bord.
 *
 * Le tableau de bord est essentiellement rendu côté serveur; le JS se borne
 * à marquer les liens d'ouverture de modale avec la classe use-ajax si elle
 * n'est pas déjà présente (compatibilité de repli) et à exposer l'URL de la
 * modale pour debug éventuel.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.groupingHierarchyUiDashboard = {
    attach: function (context) {
      var links = once('ghui-dashboard-links', '.grouping-dashboard-actions a.use-ajax', context);
      if (!links || !links.length) {
        return;
      }
      links.forEach(function (link) {
        // S'assure que le comportement AJAX de Drupal prend en charge le lien.
        if (!link.hasAttribute('data-dialog-type')) {
          link.setAttribute('data-dialog-type', 'modal');
        }
      });
    }
  };
})(Drupal, once);
