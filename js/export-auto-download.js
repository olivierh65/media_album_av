/**
 * @file
 * Download manager for album export archives with detailed progress.
 *
 * Replaces blind <a download> clicks with fetch() streaming:
 * - per-file progress bar (% + received/total + speed + ETA),
 * - global progress bar across all parts,
 * - sequential downloads (one at a time, browser-friendly for GB files),
 * - resume of an interrupted part via HTTP Range (server supports it),
 * - final save via Blob + object URL (same filename as server-side).
 *
 * Expected drupalSettings.mediaAlbumAvExportAutoDownload:
 *   { files: [{url, name, size}], auto: bool, probeUrl: string }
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

  function fmtBytes(n) {
    if (!n || n <= 0) {
      return '0 B';
    }
    var units = ['B', 'KB', 'MB', 'GB', 'TB'];
    var i = Math.min(Math.floor(Math.log(n) / Math.log(1024)), units.length - 1);
    return (n / Math.pow(1024, i)).toFixed(i === 0 ? 0 : 1) + ' ' + units[i];
  }

  function fmtSpeed(bps) {
    return fmtBytes(bps) + '/s';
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

  Drupal.behaviors.mediaAlbumAvExportDownload = {
    attach: function (context) {
      var cfg = drupalSettings.mediaAlbumAvExportAutoDownload;
      if (!cfg || !cfg.files || !cfg.files.length) {
        return;
      }
      if (context !== document || Drupal.behaviors.mediaAlbumAvExportDownload.started) {
        return;
      }
      Drupal.behaviors.mediaAlbumAvExportDownload.started = true;

      var files = cfg.files.slice();
      var panel = document.querySelector('.media-album-av-dl-panel');
      var list = panel ? panel.querySelector('.media-album-av-dl-files') : null;
      var totalLabel = panel ? panel.querySelector('.media-album-av-dl-total-label') : null;
      var totalFill = panel ? panel.querySelector('.media-album-av-dl-total-fill') : null;

      var totalBytes = files.reduce(function (sum, f) { return sum + (f.size || 0); }, 0);
      var totalReceived = 0;
      var receivedPerFile = files.map(function () { return 0; });

      // Build one row per file.
      var rows = files.map(function (f, idx) {
        var li = null;
        if (list) {
          li = document.createElement('li');
          li.className = 'media-album-av-dl-file';
          li.innerHTML = '<div class="media-album-av-dl-name"></div>'
            + '<div class="media-album-av-dl-bar"><div class="media-album-av-dl-fill"></div></div>'
            + '<div class="media-album-av-dl-status"></div>';
          li.querySelector('.media-album-av-dl-name').textContent = f.name;
          list.appendChild(li);
        }
        return {
          fill: li ? li.querySelector('.media-album-av-dl-fill') : null,
          status: li ? li.querySelector('.media-album-av-dl-status') : null,
          li: li,
          index: idx
        };
      });

      function renderTotal() {
        if (!panel) {
          return;
        }
        panel.hidden = false;
        var pct = totalBytes > 0 ? Math.min(100, (totalReceived / totalBytes) * 100) : 0;
        if (totalFill) {
          totalFill.style.width = pct.toFixed(1) + '%';
        }
        if (totalLabel) {
          totalLabel.textContent = fmtBytes(totalReceived) + ' / ' + fmtBytes(totalBytes)
            + ' (' + pct.toFixed(1) + '%)';
        }
      }

      function setStatus(row, text, state) {
        if (!row.status) {
          return;
        }
        row.status.textContent = text;
        row.li.classList.remove('is-done', 'is-error', 'is-active');
        if (state) {
          row.li.classList.add(state);
        }
      }

      // Probe the real size server-side (tempstore size may be stale).
      function probeSize(file) {
        if (file.size > 0 || !cfg.probeUrl) {
          return Promise.resolve(file.size || 0);
        }
        var url = cfg.probeUrl + '?file=' + encodeURIComponent(file.url.split('?file=')[1] || '');
        return fetch(url, { credentials: 'same-origin' })
          .then(function (resp) { return resp.ok ? resp.json() : null; })
          .then(function (data) { return (data && data.size) || 0; })
          .catch(function () { return 0; });
      }

      // Download one file with streaming progress + resume support.
      function downloadFile(file, idx) {
        var row = rows[idx];
        return probeSize(file).then(function (size) {
          if (size > 0) {
            totalBytes += size - (file.size || 0);
            file.size = size;
          }
          setStatus(row, Drupal.t('Starting…'), 'is-active');
          renderTotal();

          var start = receivedPerFile[idx];
          var headers = {};
          if (start > 0 && file.size > start) {
            headers.Range = 'bytes=' + start + '-';
          }
          var t0 = performance.now();
          var lastTick = t0;
          var lastLoaded = start;
          var chunks = [];
          var loaded = start;

          return fetch(file.url, { credentials: 'same-origin', headers: headers }).then(function (resp) {
            if (!resp.ok && resp.status !== 206) {
              // N19 : conserver le statut HTTP pour distinguer un refus
              // (403 accès) d'une coupure réseau dans le message d'erreur.
              var httpErr = new Error('HTTP ' + resp.status);
              httpErr.status = resp.status;
              throw httpErr;
            }
            var total = file.size || parseInt(resp.headers.get('X-Archive-Size') || '0', 10) || 0;
            var reader = resp.body.getReader();

            function pump() {
              return reader.read().then(function (result) {
                if (result.done) {
                  return { chunks: chunks, loaded: loaded, total: total };
                }
                chunks.push(result.value);
                loaded += result.value.byteLength;
                var now = performance.now();
                var dt = (now - lastTick) / 1000;
                if (dt >= 0.25) {
                  var speed = (loaded - lastLoaded) / dt;
                  var remaining = total > loaded ? total - loaded : 0;
                  var pct = total > 0 ? (loaded / total) * 100 : 0;
                  if (row.fill) {
                    row.fill.style.width = Math.min(100, pct).toFixed(1) + '%';
                  }
                  var deltaTotal = loaded - receivedPerFile[idx];
                  receivedPerFile[idx] = loaded;
                  totalReceived += deltaTotal;
                  setStatus(row,
                    fmtBytes(loaded) + (total ? ' / ' + fmtBytes(total) : '')
                    + ' (' + pct.toFixed(1) + '%) — ' + fmtSpeed(speed)
                    + ' — ' + Drupal.t('ETA') + ' ' + fmtEta(speed > 0 ? remaining / speed : NaN));
                  renderTotal();
                  lastTick = now;
                  lastLoaded = loaded;
                }
                else {
                  var d = loaded - receivedPerFile[idx];
                  receivedPerFile[idx] = loaded;
                  totalReceived += d;
                }
                return pump();
              });
            }
            return pump();
          }).then(function (out) {
            // Save the blob with the server-side filename.
            var blob = new Blob(out.chunks, { type: 'application/zip' });
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = file.name;
            document.body.appendChild(a);
            a.click();
            setTimeout(function () {
              URL.revokeObjectURL(a.href);
              a.remove();
            }, 5000);
            receivedPerFile[idx] = out.loaded;
            if (row.fill) {
              row.fill.style.width = '100%';
            }
            setStatus(row, fmtBytes(out.loaded) + ' — ' + Drupal.t('Done ✓'), 'is-done');

            // Notifier le serveur que ce fichier est terminé (supprime les liens de téléchargement).
            // SEC-2/SEC-4 : POST + jeton CSRF (endpoint state-changing).
            var relative = files[idx].relative;
            var doneUrl = (cfg.doneUrl || '/admin/content/media-album-av/export-done')
              + '?file=' + encodeURIComponent(relative);
            getCsrfToken(cfg).then(function (csrfToken) {
              return fetch(doneUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-CSRF-Token': csrfToken }
              });
            }).then(function (resp) {
              if (resp.ok) {
                return resp.json();
              }
              if (resp.status === 403) {
                // N19 : le nettoyage des liens a été refusé (CSRF expiré) ;
                // non bloquant pour le téléchargement déjà terminé.
                console.warn('[media_album_av] export-done rejected (HTTP 403).');
              }
            });
            renderTotal();
          }).catch(function (err) {
            // Keep already-received bytes: next attempt resumes via Range.
            if (err && err.status === 403) {
              setStatus(row, Drupal.t('Access denied (HTTP 403). Reload the page; if it persists, re-export the album.'), 'is-error');
            }
            else {
              setStatus(row, Drupal.t('Interrupted (@loaded received, will resume): @error', {
                '@loaded': fmtBytes(receivedPerFile[idx]),
                '@error': err.message
              }), 'is-error');
            }
            throw err;
          });
        });
      }

      // "Download all" button injected above the panel.
      function addDownloadAllButton() {
        if (!panel || panel.parentNode.querySelector('.media-album-av-dl-start')) {
          return null;
        }
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'button media-album-av-dl-start';
        btn.textContent = Drupal.t('Download all (@count)', { '@count': files.length });
        btn.addEventListener('click', function () {
          btn.disabled = true;
          runAll().finally(function () { btn.disabled = false; });
        });
        panel.parentNode.insertBefore(btn, panel);
        return btn;
      }

      var running = false;
      function runAll() {
        if (running) {
          return Promise.resolve();
        }
        running = true;
        renderTotal();
        var chain = Promise.resolve();
        files.forEach(function (file, idx) {
          chain = chain.then(function () { return downloadFile(file, idx); })
            .catch(function () {
              // Continue with next file even if one fails.
            });
        });
        return chain.then(function () { running = false; });
      }

      addDownloadAllButton();
      renderTotal();

      // Auto-start after batch (small delay so the message displays first).
      if (cfg.auto) {
        setTimeout(runAll, 800);
      }
    }
  };
  Drupal.behaviors.mediaAlbumAvExportDownload.started = false;

})(Drupal, drupalSettings);
