/**
 * @file
 * Behavior JS de la modale d'ordonnancement.
 *
 * Utilise la librairie commune media_album_av_common/sortablejs
 * (window.Sortable, Sortable 1.15.x, non minifiée).
 *
 * - #ghui-levels : cartes de niveaux réordonnables + groupe partagé
 *   "ghui-levels" avec #ghui-pool (ajout/suppression de niveaux par drag).
 * - chaque .ghui-terms : lignes de termes réordonnables (intra-liste).
 * - bouton × par carte : retire le niveau vers le réservoir.
 * - #ghui-save : collecte {levels: [prefixed...], terms: {field: [tids]}}.
 *
 * Contrat d'affichage (données = TaxonomyHierarchyProvider, TOUT structuré) :
 * - le PHP transmet TOUTES les taxonomies avec leurs termes
 *   (niveaux : taxo + termes ; réservoir : taxo + termes embarqués en
 *   data-ghui-terms-json mais masqués) ;
 * - le JS affiche ce qui est nécessaire : nom seul dans le réservoir,
 *   taxo + termes dans le tri. Quand une taxo est retirée du tri, elle
 *   revient dans le réservoir et n'affiche que son nom.
 */

(function (Drupal, once) {
  'use strict';

  function sortableLib() {
    return window.Sortable || null;
  }

  function saveUrl() {
    if (window.drupalSettings && window.drupalSettings.grouping_hierarchy_ui
      && window.drupalSettings.grouping_hierarchy_ui.saveUrl) {
      return window.drupalSettings.grouping_hierarchy_ui.saveUrl;
    }
    return Drupal.url('admin/config/grouping-hierarchy-ui/save');
  }

  function saveToken() {
    if (window.drupalSettings && window.drupalSettings.grouping_hierarchy_ui
      && window.drupalSettings.grouping_hierarchy_ui.saveToken) {
      return window.drupalSettings.grouping_hierarchy_ui.saveToken;
    }
    return '';
  }

  function termsUrl(prefixed) {
    if (window.drupalSettings && window.drupalSettings.grouping_hierarchy_ui
      && window.drupalSettings.grouping_hierarchy_ui.termsUrl) {
      return window.drupalSettings.grouping_hierarchy_ui.termsUrl.replace('FIELD', encodeURIComponent(prefixed));
    }
    return null;
  }

  function fetchTerms(prefixed) {
    var url = termsUrl(prefixed);
    if (!url) {
      return Promise.resolve(null);
    }
    return fetch(url, {
      method: 'GET',
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'XMLHttpRequest'
      }
    })
      .then(function (resp) {
        if (!resp.ok) {
          throw new Error('HTTP ' + resp.status);
        }
        return resp.json();
      })
      .then(function (data) {
        if (data && data.status === 'ok') {
          return data;
        }
        throw new Error((data && data.message) ? data.message : 'Erreur inconnue.');
      });
  }

  function setStatus(msg, isErr) {
    var el = document.getElementById('ghui-status');
    if (!el) {
      return;
    }
    el.textContent = msg || '';
    el.classList.toggle('ghui-modal__status--error', !!isErr);
  }

  function closeDialog(root) {
    // La modale est une dialog Drupal (jQuery UI) : fermer le conteneur
    // de dialogue qui contient la racine, pour declencher detach()
    // (destruction des Sortable) comme une fermeture manuelle.
    if (!window.jQuery || !root) {
      return;
    }
    var $ = window.jQuery;
    var $content = $(root).closest('.ui-dialog-content');
    if ($content.length && typeof $content.dialog === 'function') {
      $content.dialog('close');
      return;
    }
    var $dialog = $(root).closest('.ui-dialog');
    if ($dialog.length && typeof $dialog.dialog === 'function') {
      try {
        $dialog.dialog('close');
      } catch (e) { /* deja detachee : on laisse le statut visible */ }
    }
  }

  function renumberLevels(root) {
    var container = (root || document).querySelector('#ghui-levels');
    if (!container) {
      return;
    }
    container.querySelectorAll(':scope > .ghui-level').forEach(function (el, i) {
      el.setAttribute('data-ghui-level', String(i + 1));
      var badge = el.querySelector('.ghui-level__badge');
      if (badge) {
        badge.textContent = 'Level ' + (i + 1);
      }
    });
  }

  function collectOrders(root) {
    var scope = root || document;
    var container = scope.querySelector('#ghui-levels');
    var levelEls = container ? container.querySelectorAll(':scope > .ghui-level') : [];
    var levels = [];
    var termsByField = {};

    levelEls.forEach(function (levelEl) {
      var prefixed = levelEl.getAttribute('data-ghui-prefixed')
        || levelEl.getAttribute('data-ghui-field');
      if (prefixed) {
        levels.push(prefixed);
      }
      var termsList = levelEl.querySelector('[data-ghui-terms]');
      if (!termsList) {
        return;
      }
      var field = termsList.getAttribute('data-ghui-field')
        || levelEl.getAttribute('data-ghui-field');
      var ids = [];
      termsList.querySelectorAll('[data-ghui-term-id]').forEach(function (termEl) {
        var id = parseInt(termEl.getAttribute('data-ghui-term-id'), 10);
        if (!isNaN(id)) {
          ids.push(id);
        }
      });
      if (field) {
        termsByField[field] = ids;
      }
    });

    return { levels: levels, terms: termsByField };
  }

  function save(root) {
    var payload = collectOrders(root);
    setStatus('Enregistrement…', false);
    var btn = (root || document).querySelector('#ghui-save');
    if (btn) {
      btn.setAttribute('disabled', 'disabled');
    }
    fetch(saveUrl(), {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': saveToken()
      },
      body: JSON.stringify(payload)
    })
      .then(function (resp) {
        if (!resp.ok) {
          throw new Error('HTTP ' + resp.status);
        }
        return resp.json();
      })
      .then(function (data) {
        if (data && data.status === 'ok') {
          setStatus('Enregistré (' + (data.levels || 0) + ' niveaux, ' + (data.terms || 0) + ' termes).', false);
          closeDialog(root);
        } else {
          setStatus((data && data.message) ? data.message : 'Erreur inconnue.', true);
        }
      })
      .catch(function (err) {
        setStatus('Erreur: ' + err.message, true);
      })
      .finally(function () {
        if (btn) {
          btn.removeAttribute('disabled');
        }
      });
  }

  function parseTermsJson(card) {
    var raw = card.getAttribute('data-ghui-terms-json');
    if (!raw) {
      return null;
    }
    try {
      var parsed = JSON.parse(raw);
      return Array.isArray(parsed) ? parsed : null;
    } catch (e) {
      return null;
    }
  }

  function buildTermsList(card, field, terms) {
    var ul = document.createElement('ul');
    ul.setAttribute('class', 'ghui-terms');
    ul.setAttribute('data-ghui-terms', '');
    ul.setAttribute('data-ghui-field', field);
    // Termes fournis par l'AJAX (route hierarchy-terms, même calcul que le
    // widget) ; fallback sur le JSON embarqué si l'AJAX n'a rien retourné.
    var list = Array.isArray(terms) ? terms : parseTermsJson(card);
    if (list && list.length) {
      list.forEach(function (t) {
        var li = document.createElement('li');
        li.setAttribute('class', 'ghui-term');
        li.setAttribute('data-ghui-term-id', String(t.id));
        if (t.vid) {
          li.setAttribute('data-ghui-vid', t.vid);
        }
        var handle = document.createElement('span');
        handle.setAttribute('class', 'ghui-term__handle');
        handle.setAttribute('aria-hidden', 'true');
        handle.textContent = '⠿';
        var label = document.createElement('span');
        label.setAttribute('class', 'ghui-term__label');
        label.textContent = t.label;
        li.appendChild(handle);
        li.appendChild(label);
        if (t.vid) {
          var badge = document.createElement('span');
          badge.setAttribute('class', 'ghui-term__badge');
          badge.textContent = t.vid;
          li.appendChild(badge);
        }
        ul.appendChild(li);
      });
    } else {
      var li = document.createElement('li');
      li.setAttribute('class', 'ghui-term ghui-term--empty');
      li.textContent = 'Aucun terme pour ce niveau.';
      ul.appendChild(li);
    }
    return ul;
  }

  function cardLabel(card) {
    var label = card.querySelector('.ghui-level__label');
    return (label ? label.textContent : card.getAttribute('data-ghui-field') || '').trim().toLowerCase();
  }

  function sortPoolAlphabetically(root) {
    var pool = (root || document).querySelector('#ghui-pool');
    if (!pool) {
      return;
    }
    var cards = Array.prototype.slice.call(pool.querySelectorAll(':scope > .ghui-level'));
    cards.sort(function (a, b) {
      var la = cardLabel(a);
      var lb = cardLabel(b);
      return la < lb ? -1 : la > lb ? 1 : 0;
    });
    cards.forEach(function (card) {
      pool.appendChild(card);
    });
  }

  function stripToPoolCard(card, root) {
    // Retour réservoir : n'affiche que le nom (plus de termes ni de niveau).
    var terms = card.querySelector('[data-ghui-terms]');
    if (terms) {
      terms.parentNode.removeChild(terms);
    }
    card.classList.add('ghui-level--pool');
    card.classList.remove('ghui-level--collapsed');
    var toggle = card.querySelector('[data-ghui-toggle]');
    if (toggle && toggle.parentNode) {
      toggle.parentNode.removeChild(toggle);
    }
    var badge = card.querySelector('.ghui-level__badge');
    if (badge && badge.parentNode) {
      badge.parentNode.removeChild(badge);
    }
    var count = card.querySelector('.ghui-level__count');
    if (count && count.parentNode) {
      count.parentNode.removeChild(count);
    }
    var remove = card.querySelector('[data-ghui-remove]');
    if (remove && remove.parentNode) {
      remove.parentNode.removeChild(remove);
    }
    // Réinsertion alphabétique dans le réservoir (par label).
    if (root) {
      sortPoolAlphabetically(root);
    }
  }

  function enableTermsSortable(card, root) {
    // (Ré)active le drag des termes de cette carte.
    var Sortable = sortableLib();
    if (Sortable && root) {
      var list = card.querySelector('[data-ghui-terms]');
      if (list) {
        root._ghuiSortables.push(Sortable.create(list, {
          handle: '.ghui-term__handle',
          draggable: '.ghui-term:not(.ghui-term--empty)',
          animation: 150,
          ghostClass: 'ghui-ghost',
          chosenClass: 'ghui-chosen',
          onSort: function () {
            setStatus('Ordre des termes modifié (non sauvegardé).', false);
          }
        }));
      }
    }
  }

  function renderTermsIntoCard(card, root, terms) {
    // Champ PRÉFIXÉ (node:xxx / media:yyy / global:vid) : deux champs
    // homonymes album + média ne doivent pas partager la même liste.
    var field = card.getAttribute('data-ghui-prefixed')
      || card.getAttribute('data-ghui-field') || '';
    var old = card.querySelector('[data-ghui-terms]');
    if (old) {
      old.parentNode.removeChild(old);
    }
    card.appendChild(buildTermsList(card, field, terms));
    enableTermsSortable(card, root);
  }

  function expandToLevelCard(card, root) {
    // Arrivée dans le tri : affiche le champ + ses termes.
    // Les termes sont chargés en AJAX (route hierarchy-terms, même calcul
    // que le widget Drupal) ; en attendant, affiche un placeholder.
    card.classList.remove('ghui-level--pool');
    var header = card.querySelector('.ghui-level__header');
    var field = card.getAttribute('data-ghui-prefixed')
      || card.getAttribute('data-ghui-field') || '';
    var title = card.querySelector('.ghui-level__title');
    // Bulle "Level N" (absente des cartes du réservoir) : la recréer.
    if (title && !card.querySelector('.ghui-level__badge')) {
      var badge = document.createElement('span');
      badge.setAttribute('class', 'ghui-level__badge');
      badge.textContent = 'Level …';
      title.insertBefore(badge, title.firstChild);
    }
    if (header && !card.querySelector('[data-ghui-toggle]')) {
      var toggle = document.createElement('button');
      toggle.setAttribute('type', 'button');
      toggle.setAttribute('class', 'ghui-level__toggle');
      toggle.setAttribute('data-ghui-toggle', '');
      toggle.setAttribute('title', 'Replier / déplier les termes');
      toggle.setAttribute('aria-label', 'Replier / déplier les termes');
      toggle.setAttribute('aria-expanded', 'true');
      toggle.textContent = '▾';
      var handle = header.querySelector('.ghui-level__handle');
      if (handle && handle.nextSibling) {
        header.insertBefore(toggle, handle.nextSibling);
      } else {
        header.appendChild(toggle);
      }
    }
    if (header && !card.querySelector('[data-ghui-remove]')) {
      var remove = document.createElement('button');
      remove.setAttribute('type', 'button');
      remove.setAttribute('class', 'ghui-level__remove');
      remove.setAttribute('data-ghui-remove', '');
      remove.setAttribute('title', 'Retirer ce niveau');
      remove.setAttribute('aria-label', 'Retirer ce niveau');
      remove.textContent = '×';
      header.appendChild(remove);
    }
    if (!card.querySelector('[data-ghui-terms]')) {
      card.appendChild(buildTermsList(card, field, null));
      setStatus('Chargement des termes…', false);
      var prefixed = card.getAttribute('data-ghui-prefixed') || field;
      fetchTerms(prefixed)
        .then(function (data) {
          if (!data) {
            return;
          }
          // Champ non-taxo : aucun terme à afficher, on retire le placeholder.
          if (data.is_taxonomy === false) {
            var empty = card.querySelector('[data-ghui-terms]');
            if (empty) {
              empty.parentNode.removeChild(empty);
            }
            setStatus('Niveau ajouté (non sauvegardé).', false);
            return;
          }
          renderTermsIntoCard(card, card._ghuiRoot || root, data.terms || []);
          renumberLevels(card._ghuiRoot || root || document);
          setStatus('Niveau ajouté (non sauvegardé).', false);
        })
        .catch(function (err) {
          setStatus('Termes non chargés (' + err.message + '), ordre embarqué utilisé.', true);
        });
    }
    enableTermsSortable(card, card._ghuiRoot || root);
  }

  function destroySortables(root) {
    if (!root || !root._ghuiSortables) {
      return;
    }
    root._ghuiSortables.forEach(function (s) {
      try { s.destroy(); } catch (e) { /* ignore */ }
    });
    root._ghuiSortables = [];
  }

  function initSortables(root) {
    var Sortable = sortableLib();
    if (!Sortable) {
      setStatus('Librairie Sortable introuvable (media_album_av_common/sortablejs).', true);
      return;
    }
    destroySortables(root);
    root._ghuiSortables = [];

    var levelsContainer = root.querySelector('#ghui-levels');
    var poolContainer = root.querySelector('#ghui-pool');

    // Groupe partagé niveaux <-> réservoir : ajout/suppression par drag.
    // filter: les clics sur boutons/liens/champs ne déclenchent pas le drag
    // (sinon Sortable mange le clic sur ▾ / ×).
    var groupOpts = { name: 'ghui-levels', pull: true, put: true };
    var noDragFilter = 'button, a, input, select, textarea, [data-ghui-toggle], [data-ghui-remove]';
    if (levelsContainer) {
      root._ghuiSortables.push(Sortable.create(levelsContainer, {
        group: groupOpts,
        handle: '.ghui-level__handle',
        draggable: '.ghui-level',
        filter: noDragFilter,
        preventOnFilter: false,
        animation: 150,
        ghostClass: 'ghui-ghost',
        chosenClass: 'ghui-chosen',
        onAdd: function (evt) {
          var card = evt.item;
          card._ghuiRoot = root;
          // Carte venue du réservoir : charge les termes en AJAX (même
          // calcul que le widget) puis affiche champ + termes.
          expandToLevelCard(card, root);
          renumberLevels(root);
        },
        onRemove: function () {
          renumberLevels(root);
          setStatus('Niveau retiré (non sauvegardé).', false);
        },
        onSort: function () {
          renumberLevels(root);
          setStatus('Ordre des niveaux modifié (non sauvegardé).', false);
        }
      }));
    }
    if (poolContainer) {
      root._ghuiSortables.push(Sortable.create(poolContainer, {
        group: groupOpts,
        handle: '.ghui-level__handle',
        draggable: '.ghui-level',
        filter: noDragFilter,
        preventOnFilter: false,
        animation: 150,
        ghostClass: 'ghui-ghost',
        chosenClass: 'ghui-chosen',
        onAdd: function (evt) {
          var card = evt.item;
          // Retour réservoir : n'affiche que le nom + réinsertion alpha.
          stripToPoolCard(card, root);
          renumberLevels(root);
          setStatus('Niveau retiré vers le réservoir (non sauvegardé).', false);
        },
        onSort: function () {
          setStatus('Réservoir réorganisé (non sauvegardé).', false);
        }
      }));
    }

    // Termes : réordonnables à l'intérieur de chaque niveau uniquement.
    // Les cartes du réservoir n'ont pas de liste de termes.
    root.querySelectorAll('#ghui-levels [data-ghui-terms]').forEach(function (list) {
      root._ghuiSortables.push(Sortable.create(list, {
        handle: '.ghui-term__handle',
        draggable: '.ghui-term:not(.ghui-term--empty)',
        animation: 150,
        ghostClass: 'ghui-ghost',
        chosenClass: 'ghui-chosen',
        onSort: function () {
          setStatus('Ordre des termes modifié (non sauvegardé).', false);
        }
      }));
    });
  }

  function bindRemoveButtons(root) {
    // Délégation sur la racine : fonctionne aussi pour les cartes déplacées
    // entre niveaux et réservoir (pas de re-bind nécessaire).
    if (root.dataset.ghuiRemoveBound === '1') {
      return;
    }
    root.dataset.ghuiRemoveBound = '1';
    root.addEventListener('click', function (evt) {
      var btn = evt.target.closest ? evt.target.closest('[data-ghui-remove]') : null;
      if (!btn || !root.contains(btn)) {
        return;
      }
      var card = btn.closest('.ghui-level');
      var pool = root.querySelector('#ghui-pool');
      if (card && pool) {
        // Retrait via × : la carte revient dans le réservoir, nom seul,
        // réinsérée au bon ordre alphabétique.
        stripToPoolCard(card, root);
        pool.appendChild(card);
        sortPoolAlphabetically(root);
        renumberLevels(root);
        setStatus('Niveau retiré vers le réservoir (non sauvegardé).', false);
      }
    });
  }

  function bindToggleButtons(root) {
    // Délégation sur la racine : un seul listener, insensible aux
    // déplacements DOM des cartes par Sortable.
    if (root.dataset.ghuiToggleBound === '1') {
      return;
    }
    root.dataset.ghuiToggleBound = '1';
    root.addEventListener('click', function (evt) {
      var btn = evt.target.closest ? evt.target.closest('[data-ghui-toggle]') : null;
      if (!btn || !root.contains(btn)) {
        return;
      }
      // Ne pas déclencher le drag du header.
      evt.stopPropagation();
      evt.preventDefault();
      var card = btn.closest('.ghui-level');
      if (!card) {
        return;
      }
      var collapsed = card.classList.toggle('ghui-level--collapsed');
      btn.textContent = collapsed ? '▸' : '▾';
      btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    });
  }

  function attachModal(root) {
    // Mémorise la racine sur chaque carte (pour expandToLevelCard).
    root.querySelectorAll('.ghui-level').forEach(function (card) {
      card._ghuiRoot = root;
    });
    initSortables(root);
    bindRemoveButtons(root);
    bindToggleButtons(root);

    var saveBtn = root.querySelector('#ghui-save');
    if (saveBtn && !saveBtn.dataset.ghuiBound) {
      saveBtn.dataset.ghuiBound = '1';
      saveBtn.addEventListener('click', function () { save(root); });
    }
    var resetBtn = root.querySelector('#ghui-reset');
    if (resetBtn && !resetBtn.dataset.ghuiBound) {
      resetBtn.dataset.ghuiBound = '1';
      resetBtn.addEventListener('click', function () {
        setStatus('Rechargez la modale pour annuler (données non sauvegardées).', false);
      });
    }
    setStatus('Prêt. Réordonnez, puis « Enregistrer ».', false);
  }

  Drupal.behaviors.groupingHierarchyUiModal = {
    attach: function (context) {
      // La modale est injectée via AJAX dans un dialog jQuery UI : le
      // contexte change à chaque ouverture. On (ré)initialise à chaque
      // fois que la racine est présente, sans once() bloquant.
      var roots = context.querySelectorAll
        ? context.querySelectorAll('#ghui-modal-root')
        : [];
      // Cas où context EST la racine (dialog AJAX).
      if (context.id === 'ghui-modal-root') {
        roots = [context];
      }
      roots.forEach(function (root) {
        if (root.dataset.ghuiAttached === '1') {
          return;
        }
        root.dataset.ghuiAttached = '1';
        attachModal(root);
      });
    },
    detach: function (context) {
      var roots = context.querySelectorAll
        ? context.querySelectorAll('#ghui-modal-root')
        : [];
      if (context.id === 'ghui-modal-root') {
        roots = [context];
      }
      roots.forEach(function (root) {
        destroySortables(root);
        delete root.dataset.ghuiAttached;
      });
    }
  };
})(Drupal, once);
