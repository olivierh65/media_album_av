/**
 * @file
 * Chunked, resumable upload for album import archives with detailed progress.
 *
 * Flow:
 * 1. User selects .zip / .zip.partN files in the import file input.
 * 2. Each file is split into 8 MB chunks, POSTed as base64 JSON to the
 *    export-upload route. A status probe gives the resume offset.
 * 3. Per-file bar (% + sent/total + speed + ETA) + global bar, same look as
 *    the download panel.
 * 4. Completed server URIs are stored as JSON in the hidden uploaded_uris
 *    field; the "Import album" submit then runs prepareImport() on them.
 */
(function (Drupal, drupalSettings) {
  'use strict';

  // Jeton CSRF mis en cache pour la durée de la page. Si drupalSettings ne le
  // contient pas (page/JS en cache), on le récupère via /session/token.
  var csrfTokenPromise = null;

  function getCsrfToken(cfg) {
    var direct = (cfg && cfg.csrfToken)
      || (typeof drupalSettings !== 'undefined'
        && drupalSettings.mediaAlbumAvSecurity
        && drupalSettings.mediaAlbumAvSecurity.csrfToken)
      || '';
    if (direct) {
      return Promise.resolve(direct);
    }
    if (!csrfTokenPromise) {
      csrfTokenPromise = fetch(Drupal.url('session/token'), { credentials: 'same-origin' })
        .then(function (resp) { return resp.ok ? resp.text() : ''; })
        .catch(function () { return ''; });
    }
    return csrfTokenPromise;
  }

  var CHUNK_SIZE = 8 * 1024 * 1024;

  function fmtBytes(n) {
    if (!n || n <= 0) {
      return '0 B';
    }
    var units = ['B', 'KB', 'MB', 'GB', 'TB'];
    var i = Math.min(Math.floor(Math.log(n) / Math.log(1024)), units.length - 1);
    return (n / Math.pow(1024, i)).toFixed(i === 0 ? 0 : 1) + ' ' + units[i];
  }

  function fmtEta(sec) {
    if (!isFinite(sec) || sec < 0) {
      return '—';
    }
    sec = Math.round(sec);
    if (sec < 60) {
      return sec + ' s';
    }
    var m = Math.floor(sec / 60);
    var s = sec % 60;
    if (m < 60) {
      return m + ' min ' + (s < 10 ? '0' : '') + s + ' s';
    }
    return Math.floor(m / 60) + ' h ' + (m % 60) + ' min';
  }

  function makeToken() {
    var s = '';
    var chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    if (window.crypto && window.crypto.getRandomValues) {
      var buf = new Uint32Array(24);
      window.crypto.getRandomValues(buf);
      for (var i = 0; i < buf.length; i++) {
        s += chars[buf[i] % chars.length];
      }
      return s;
    }
    for (var j = 0; j < 24; j++) {
      s += chars[Math.floor(Math.random() * chars.length)];
    }
    return s;
  }

  function blobToBase64(blob) {
    return new Promise(function (resolve, reject) {
      var reader = new FileReader();
      reader.onload = function () {
        var res = reader.result || '';
        var comma = res.indexOf(',');
        resolve(comma >= 0 ? res.slice(comma + 1) : res);
      };
      reader.onerror = reject;
      reader.readAsDataURL(blob);
    });
  }

  Drupal.behaviors.mediaAlbumAvImportUpload = {
    attach: function (context) {
      var cfg = drupalSettings.mediaAlbumAvImportUpload;
      if (!cfg || !cfg.uploadUrl) {
        return;
      }
      var input = context.querySelector
        ? context.querySelector('#media-album-av-import-files')
        : document.getElementById('media-album-av-import-files');
      // Behaviors run on document + AJAX fragments: bind once.
      if (!input || input.dataset.maavUploadBound) {
        return;
      }
      input.dataset.maavUploadBound = '1';

      var hidden = document.getElementById('media-album-av-import-uris');
      var container = document.getElementById('media-album-av-upload-progress');
      var panel = container ? container.querySelector('.media-album-av-dl-panel') : null;
      var list = container ? container.querySelector('.media-album-av-ul-files') : null;
      var totalLabel = container ? container.querySelector('.media-album-av-ul-total-label') : null;
      var totalFill = container ? container.querySelector('.media-album-av-ul-total-fill') : null;
      var importBtn = document.getElementById('media-album-av-import-submit')
        || (input.closest('form')
          ? input.closest('form').querySelector('[data-drupal-selector="edit-import-submit"]')
          : null);
      var form = input.closest('form');
      // Champ "package directory URI" : s'il est rempli, l'import peut partir
      // sans upload (dossier déjà sur le serveur). Le verrou ci-dessous doit
      // en tenir compte, sinon le bouton reste inactif et l'import par URI
      // est impossible.
      // Sélecteur robuste : selon #tree / #parents, le sélecteur peut être
      // edit-import-source ou edit-source ; on essaie plusieurs variantes.
      function findSourceInput() {
        if (!form) {
          return null;
        }
        return form.querySelector('[data-drupal-selector="edit-import-source"]')
          || form.querySelector('[data-drupal-selector="edit-source"]')
          || form.querySelector('#edit-import-source')
          || form.querySelector('#edit-source')
          || form.querySelector('input[name="source"]')
          || form.querySelector('input[name="import[source]"]');
      }
      var sourceInput = findSourceInput();
      // Staging scheme choisi dans le formulaire (private par défaut).
      function currentScheme() {
        var sel = form ? form.querySelector('[data-drupal-selector="edit-import-staging-scheme"]') : null;
        var v = sel ? sel.value : 'private';
        return (v === 'temporary' || v === 'private') ? v : 'private';
      }

      // Les fichiers sont déjà sur le serveur via l'upload chunké (URIs dans
      // le hidden). Il ne faut JAMAIS les renvoyer en multipart classique au
      // submit : avec plusieurs Go, post_max_size est dépassé, PHP jette le
      // POST et le submit est silencieusement perdu (aucun message, aucun
      // import). On désactive donc l'input file au moment du submit.
      if (form && !form.dataset.maavUploadSubmitBound) {
        form.dataset.maavUploadSubmitBound = '1';
        form.addEventListener('submit', function () {
          var valid = 0;
          try {
            var parsed = hidden && hidden.value ? JSON.parse(hidden.value) : [];
            if (Array.isArray(parsed)) {
              valid = parsed.length;
            }
          }
          catch (e) {
            valid = 0;
          }
          if (valid > 0) {
            input.disabled = true;
          }
        });
      }

      var token = makeToken();
      var uris = [];
      try {
        uris = hidden && hidden.value ? JSON.parse(hidden.value) : [];
      }
      catch (e) {
        uris = [];
      }

      function syncHidden() {
        if (hidden) {
          hidden.value = JSON.stringify(uris);
        }
      }

      // Verrou minimal : le bouton est ACTIF par défaut (cas "package
      // directory URI" saisi : aucun upload requis, l'import peut partir).
      // Il n'est verrouillé que pendant un upload chunké en cours, et
      // déverrouillé quand tous les fichiers sont à 100 %. La vraie garde
      // reste côté serveur (importSubmit refuse un submit sans source).
      // NOTE : pas de #states Drupal ici — le verrou dépend d'un état JS pur
      // (progression de l'upload chunké + hidden rempli par JS, invisible
      // pour states.js) avec une condition OU (upload terminé OU URI saisie).
      var expectedCount = 0;
      var uploadInProgress = false;
      function setImportEnabled(enabled, label) {
        if (!importBtn) {
          return;
        }
        importBtn.disabled = !enabled;
        if (label) {
          importBtn.value = label;
        }
      }
      function sourceUriFilled() {
        // Re-résoudre à chaque appel : le DOM peut être re-rendu par AJAX.
        if (!sourceInput || !document.contains(sourceInput)) {
          sourceInput = findSourceInput();
        }
        return !!(sourceInput && sourceInput.value && sourceInput.value.trim() !== '');
      }
      function refreshLockFromHidden() {
        // Pendant un upload : verrouillé jusqu'à 100 %.
        if (uploadInProgress) {
          return;
        }
        // Sinon : toujours actif. Soit une URI est saisie, soit des URIs
        // d'upload sont prêtes, soit le serveur refusera avec un message
        // clair (garde importSubmit). Pas de faux verrou "Select files
        // first" qui bloque le cas URI.
        setImportEnabled(true, Drupal.t('Import album'));
      }
      refreshLockFromHidden();

      input.addEventListener('change', function () {
        var files = Array.prototype.slice.call(input.files || []);
        if (!files.length) {
          return;
        }
        // Validate extensions client-side (.zip only; parts keep .zip.partN).
        var bad = files.filter(function (f) { return !/\.zip(\.part\d+)?$/i.test(f.name); });
        if (bad.length) {
          alert(Drupal.t('Only .zip / .zip.partN files are allowed: @names', {
            '@names': bad.map(function (f) { return f.name; }).join(', ')
          }));
          input.value = '';
          return;
        }
        if (panel) {
          panel.hidden = false;
        }
        if (list) {
          list.innerHTML = '';
        }
        uris = [];
        syncHidden();
        expectedCount = files.length;
        uploadInProgress = true;
        setImportEnabled(false, Drupal.t('Uploading… (0/@count)', { '@count': files.length }));
        uploadAll(files);
      });

      // Si l'utilisateur re-sélectionne après un re-render (input vidé par
      // le navigateur) alors que des URIs valides existent déjà : proposer
      // de garder l'upload existant au lieu de tout renvoyer.
      // (Le change ci-dessus écrase ; on ne fait rien de plus ici, mais le
      // refreshLockFromHidden au prochain attach restaurera l'état.)

      function uploadAll(files) {
        var totalBytes = files.reduce(function (s, f) { return s + f.size; }, 0);
        var totalSent = 0;
        var sentPerFile = files.map(function () { return 0; });
        setImportEnabled(false, Drupal.t('Uploading…'));

        function renderTotal() {
          var pct = totalBytes > 0 ? Math.min(100, (totalSent / totalBytes) * 100) : 0;
          if (totalFill) {
            totalFill.style.width = pct.toFixed(1) + '%';
          }
          if (totalLabel) {
            totalLabel.textContent = fmtBytes(totalSent) + ' / ' + fmtBytes(totalBytes)
              + ' (' + pct.toFixed(1) + '%)';
          }
        }

        var chain = Promise.resolve();
        files.forEach(function (file, idx) {
          chain = chain.then(function () {
            return uploadOne(file, idx, function (sent, speed) {
              var delta = sent - sentPerFile[idx];
              sentPerFile[idx] = sent;
              totalSent += delta;
              renderTotal();
              return { totalSent: totalSent, totalBytes: totalBytes };
            });
          });
        });
        chain.then(function () {
          uploadInProgress = false;
          // Déverrouiller SEULEMENT si tous les fichiers sont complets.
          if (uris.length >= expectedCount && expectedCount > 0) {
            setImportEnabled(true, Drupal.t('Import album'));
            if (totalLabel) {
              totalLabel.textContent += ' — ' + Drupal.t('ready, click Import album');
            }
          }
          else {
            setImportEnabled(false, Drupal.t('Upload incomplete (@done/@count)', {
              '@done': uris.length,
              '@count': expectedCount
            }));
          }
        }).catch(function () {
          uploadInProgress = false;
          setImportEnabled(false, Drupal.t('Upload incomplete — re-select files to resume'));
        });
        renderTotal();
      }

      // Polling de la progression d'assemblage/extraction pendant le batch
      // d'import : le batch redirige vers /batch, on surveille le heartbeat
      // via l'endpoint importProgress et on affiche une barre dédiée.
      // Activé quand l'URL contient batch=1 après un import (param passé par
      // le form via drupalSettings.mediaAlbumAvImportBatch).
      function watchBatchProgress() {
        var batchCfg = drupalSettings.mediaAlbumAvImportBatch;
        if (!batchCfg || !batchCfg.progressUrl || !batchCfg.dir) {
          return;
        }
        var bar = document.querySelector('.media-album-av-batch-progress');
        if (!bar) {
          var wrapper = document.querySelector('.batch-progress, #batch-progress, main, #content');
          if (!wrapper) {
            return;
          }
          bar = document.createElement('div');
          bar.className = 'media-album-av-batch-progress media-album-av-dl-panel';
          bar.innerHTML = '<div class="media-album-av-dl-total"><strong></strong> '
            + '<span class="media-album-av-batch-label"></span></div>'
            + '<div class="media-album-av-dl-total-bar"><div class="media-album-av-batch-fill media-album-av-dl-total-fill"></div></div>'
            + '<div class="media-album-av-dl-status media-album-av-batch-status"></div>';
          bar.querySelector('strong').textContent = Drupal.t('Reassembling archive');
          wrapper.insertBefore(bar, wrapper.firstChild);
        }
        var label = bar.querySelector('.media-album-av-batch-label');
        var fill = bar.querySelector('.media-album-av-batch-fill');
        var status = bar.querySelector('.media-album-av-batch-status');
        var lastWritten = 0;
        var lastTime = performance.now();
        var stalled = 0;

        var timer = setInterval(function () {
          fetch(batchCfg.progressUrl + '?dir=' + encodeURIComponent(batchCfg.dir), { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
              if (!data) {
                return;
              }
              if (data.phase === 'reassemble' && data.total > 0) {
                var pct = Math.min(100, (data.written / data.total) * 100);
                fill.style.width = pct.toFixed(1) + '%';
                var now = performance.now();
                var dt = (now - lastTime) / 1000;
                var speed = dt > 0 ? (data.written - lastWritten) / dt : 0;
                if (speed < 1024) {
                  stalled++;
                }
                else {
                  stalled = 0;
                }
                lastWritten = data.written;
                lastTime = now;
                label.textContent = fmtBytes(data.written) + ' / ' + fmtBytes(data.total)
                  + ' (' + pct.toFixed(1) + '%) — part ' + data.part + '/' + data.parts;
                var eta = speed > 0 ? (data.total - data.written) / speed : NaN;
                status.textContent = Drupal.t('Speed @speed — ETA @eta', {
                  '@speed': fmtBytes(speed) + '/s',
                  '@eta': fmtEta(eta)
                });
                if (stalled >= 12) {
                  status.textContent += ' — ' + Drupal.t('no progress for ~1 min, the server process may be stuck (check logs / PHP timeout)');
                }
              }
              else if (data.phase === 'extract') {
                fill.style.width = '100%';
                label.textContent = Drupal.t('Archive reassembled (@size), extracting…', {
                  '@size': fmtBytes(data.written)
                });
                status.textContent = Drupal.t('Extraction runs file by file, see batch messages below.');
              }
              else if (data.phase === 'done') {
                fill.style.width = '100%';
                label.textContent = Drupal.t('Package ready.');
                clearInterval(timer);
              }
            })
            .catch(function () { /* retry next tick */ });
        }, 5000);
        // Arrêter après 30 min max.
        setTimeout(function () { clearInterval(timer); }, 30 * 60 * 1000);
      }
      watchBatchProgress();

      function uploadOne(file, idx, onProgress) {
        var li = null;
        var fill = null;
        var status = null;
        if (list) {
          li = document.createElement('li');
          li.className = 'media-album-av-dl-file is-active';
          li.innerHTML = '<div class="media-album-av-dl-name"></div>'
            + '<div class="media-album-av-dl-bar"><div class="media-album-av-dl-fill"></div></div>'
            + '<div class="media-album-av-dl-status"></div>';
          li.querySelector('.media-album-av-dl-name').textContent = file.name + ' (' + fmtBytes(file.size) + ')';
          list.appendChild(li);
          fill = li.querySelector('.media-album-av-dl-fill');
          status = li.querySelector('.media-album-av-dl-status');
        }

        function setStatus(text, state) {
          if (!status) {
            return;
          }
          status.textContent = text;
          li.classList.remove('is-done', 'is-error', 'is-active');
          if (state) {
            li.classList.add(state);
          }
        }

        // Resume offset from server (avec le staging scheme choisi).
        var scheme = currentScheme();
        var statusUrl = cfg.statusUrl + '?token=' + encodeURIComponent(token)
          + '&name=' + encodeURIComponent(file.name)
          + '&scheme=' + encodeURIComponent(scheme);
        return fetch(statusUrl, { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (st) {
            var offset = Math.min(st.received || 0, file.size);
            var t0 = performance.now();
            var lastTick = t0;
            var lastSent = offset;

            function sendNext(off) {
              if (off >= file.size) {
                return Promise.resolve(off);
              }
              var end = Math.min(off + CHUNK_SIZE, file.size);
              return blobToBase64(file.slice(off, end)).then(function (b64) {
                return getCsrfToken(cfg).then(function (csrfToken) {
                  return fetch(cfg.uploadUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                      'Content-Type': 'application/json',
                      // SEC-3 : jeton CSRF obligatoire sur l'upload de chunks.
                      'X-CSRF-Token': csrfToken
                    },
                    body: JSON.stringify({
                      token: token,
                      name: file.name,
                      scheme: currentScheme(),
                      offset: off,
                      total: file.size,
                      chunk: b64
                    })
                  });
                }).then(function (resp) {
                  if (!resp.ok) {
                    // N19 : conserver le statut pour distinguer un 403 CSRF
                    // d'une vraie coupure réseau au niveau du catch.
                    var httpErr = new Error('HTTP ' + resp.status);
                    httpErr.status = resp.status;
                    throw httpErr;
                  }
                  return resp.json();
                }).then(function (data) {
                  var now = performance.now();
                  var dt = (now - lastTick) / 1000;
                  var received = data.received || end;
                  if (data.resync) {
                    // Server and client disagreed: resume where the server is.
                    return sendNext(received);
                  }
                  if (dt >= 0.25) {
                    var speed = (received - lastSent) / dt;
                    var remaining = file.size - received;
                    var pct = file.size > 0 ? (received / file.size) * 100 : 0;
                    if (fill) {
                      fill.style.width = Math.min(100, pct).toFixed(1) + '%';
                    }
                    setStatus(
                      fmtBytes(received) + ' / ' + fmtBytes(file.size)
                      + ' (' + pct.toFixed(1) + '%) — ' + fmtBytes(speed) + '/s'
                      + ' — ' + Drupal.t('ETA') + ' ' + fmtEta(speed > 0 ? remaining / speed : NaN),
                      'is-active');
                    onProgress(received, speed);
                    lastTick = now;
                    lastSent = received;
                  }
                  else {
                    onProgress(received, 0);
                  }
                  if (data.complete) {
                    if (data.uri) {
                      uris.push(data.uri);
                      syncHidden();
                    }
                    if (fill) {
                      fill.style.width = '100%';
                    }
                    setStatus(fmtBytes(received) + ' — ' + Drupal.t('Uploaded ✓'), 'is-done');
                    return received;
                  }
                  return sendNext(received);
                });
              });
            }

            if (offset > 0) {
              setStatus(Drupal.t('Resuming at @off…', { '@off': fmtBytes(offset) }), 'is-active');
              onProgress(offset, 0);
            }
            else {
              setStatus(Drupal.t('Starting…'), 'is-active');
            }
            return sendNext(offset);
          })
          .catch(function (err) {
            // N19 : un 403 = jeton CSRF expiré/invalide, pas une coupure
            // réseau — message distinct pour éviter de faire "réessayer" en
            // boucle un upload définitivement refusé.
            if (err && err.status === 403) {
              setStatus(Drupal.t('Session token expired (HTTP 403). Reload the page and retry the upload.'), 'is-error');
            }
            else {
              setStatus(Drupal.t('Interrupted: @error (reload keeps server progress, re-select to resume)', {
                '@error': err.message
              }), 'is-error');
            }
            throw err;
          });
      }
    }
  };

})(Drupal, drupalSettings);
