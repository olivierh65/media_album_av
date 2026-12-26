<?php

namespace Drupal\media_album_av\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\media_album_av\Service\MediaAlbumAvCreateService;
use Drupal\media_album_av\Service\MediaAlbumAvExportImport;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Form to export or import a media album package.
 */
class MediaAlbumAvExportImportForm extends FormBase {

  /**
   * The export/import service.
   *
   * @var \Drupal\media_album_av\Service\MediaAlbumAvExportImport
   */
  protected $exportImport;

  /**
   * The album create service.
   *
   * @var \Drupal\media_album_av\Service\MediaAlbumAvCreateService
   */
  protected $albumCreate;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Constructs a MediaAlbumAvExportImportForm object.
   */
  public function __construct(MediaAlbumAvExportImport $export_import, MediaAlbumAvCreateService $album_create, EntityTypeManagerInterface $entity_type_manager) {
    $this->exportImport = $export_import;
    $this->albumCreate = $album_create;
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('media_album_av.export_import'),
      $container->get('media_album_av.create'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'media_album_av_export_import_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['#attached']['library'][] = 'media_album_av/export-auto-download';

    $form['export'] = [
      '#type' => 'details',
      '#title' => $this->t('Export an album'),
      '#open' => TRUE,
    ];

    $form['export']['nid'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Album'),
      '#target_type' => 'node',
      '#selection_settings' => ['target_bundles' => ['media_album_av']],
      '#description' => $this->t('Select the album to export (taxonomy terms, medias, attributes and files).'),
    ];

    $form['export']['destination'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Destination directory URI'),
      // private:// est servi par Drupal (streaming + contrôle d'accès) ;
      // temporary:// (/tmp) n'est PAS accessible via HTTP, donc pas de
      // téléchargement direct possible.
      '#default_value' => 'private://album-export/album-export-' . date('Ymd-His'),
      '#description' => $this->t('Example: private://album-export/album-157. The manifest and files are written there, plus .zip archive(s) streamed via a download controller (works for multi-GB files).'),
    ];

    $form['export']['part_size'] = [
      '#type' => 'select',
      '#title' => $this->t('Split archive into parts of'),
      '#options' => [
        '0' => $this->t('Single .zip (no split)'),
        '524288000' => $this->t('500 MB parts'),
        '1073741824' => $this->t('1 GB parts'),
        '2147483648' => $this->t('2 GB parts'),
      ],
      '#default_value' => '1073741824',
      '#description' => $this->t('Large archives (several GB) should be split: each part is downloaded separately with resume support (HTTP Range), avoiding PHP memory/timeout limits and browser failures on huge files.'),
    ];

    $form['export']['auto_download'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Start download automatically when the archive is ready'),
      '#default_value' => TRUE,
      '#description' => $this->t('If checked, the browser starts downloading the archive(s) as soon as the export batch finishes. With split archives, downloads start one after another.'),
    ];

    $form['export']['no_files'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Export media references only (do not copy source files)'),
      '#default_value' => FALSE,
      '#description' => $this->t('If checked, only the manifest (album structure, media metadata, taxonomy terms) is exported — no source files are copied into the package. The archive contains manifest.json only and is very small. You will need to copy the source files manually to the target site before import, or add them manually after import.'),
    ];

    $form['export']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Export album'),
      '#submit' => ['::exportSubmit'],
    ];

    // Section "téléchargement" : affichée après un export (liens persistés en
    // tempstore car le batch reconstruit le formulaire sur une requête neuve).
    $downloads = $this->getPendingDownloads();
    if (!empty($downloads)) {
      $form['download'] = [
        '#type' => 'details',
        '#title' => $this->t('Download ready archives (@count)', ['@count' => count($downloads)]),
        '#open' => TRUE,
        '#attributes' => ['id' => 'media-album-av-export-downloads'],
      ];
      $items = [];
      $js_files = [];
      foreach ($downloads as $i => $download) {
        $url = $this->buildDownloadUrl($download['relative']);
        if ($url === NULL) {
          // Route inconnue du routeur (cache non reconstruit après déploiement).
          $items[] = [
            '#markup' => $this->t('@label (@size) — download route unavailable, rebuild caches.', [
              '@label' => $download['label'],
              '@size' => $download['size'],
            ]),
          ];
          continue;
        }
        $url_string = $url->toString();
        $link = Link::fromTextAndUrl($download['label'] . ' (' . $download['size'] . ')', $url)->toString();
        $items[] = [
          '#markup' => $link,
          '#allowed_tags' => ['a'],
        ];
        $js_files[] = [
          'url' => $url_string,
          'name' => $download['label'],
          'relative' => $download['relative'],
          // Taille en octets pour la progression (le libellé formaté reste affiché).
          'size' => $download['bytes'] ?? 0,
        ];
      }
      // Panneau de progression + pilotage JS (barres, débit, ETA).
      if (!empty($js_files)) {
        $form['download']['progress'] = [
          '#type' => 'container',
          '#attributes' => ['id' => 'media-album-av-download-progress'],
        ];
        $form['download']['progress']['panel'] = [
          '#markup' => '<div class="media-album-av-dl-panel" hidden>'
            . '<div class="media-album-av-dl-total"><strong>' . $this->t('Download progress') . '</strong> '
            . '<span class="media-album-av-dl-total-label"></span></div>'
            . '<div class="media-album-av-dl-total-bar"><div class="media-album-av-dl-total-fill"></div></div>'
            . '<ol class="media-album-av-dl-files"></ol>'
            . '</div>',
          '#allowed_tags' => ['div', 'strong', 'span', 'ol', 'li'],
        ];
        $form['#attached']['drupalSettings']['mediaAlbumAvExportAutoDownload'] = [
          'files' => $js_files,
          'auto' => !empty($downloads[0]['auto']),
          'probeUrl' => Url::fromRoute('media_album_av.export_probe')->toString(),
          'doneUrl' => Url::fromRoute('media_album_av.export_done')->toString(),
          'csrfToken' => \Drupal::csrfToken()->get(),
        ];
      }
      if (!empty($downloads[0]['multipart'])) {
        $form['download']['reassemble'] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('Multi-part archive: download ALL parts, then reassemble with: <code>cat @name.part* > @name</code> (Linux/macOS) or <code>copy /b @name.part* @name</code> (Windows).', [
            '@name' => $downloads[0]['basename'],
          ]),
        ];
      }
      $form['download']['clear'] = [
        '#type' => 'submit',
        '#value' => $this->t('Dismiss'),
        '#submit' => ['::clearDownloadsSubmit'],
        '#limit_validation_errors' => [],
      ];
    }

    $form['import'] = [
      '#type' => 'details',
      '#title' => $this->t('Import an album package'),
      '#open' => TRUE,
    ];

    $form['import']['archive_files'] = [
      '#type' => 'file',
      '#title' => $this->t('Package archive (.zip, or all .zip.partN for multi-part)'),
      '#multiple' => TRUE,
      '#attributes' => [
        // Pas d'attribut accept restrictif : les parts multi-part
        // (archive.zip.part1, .part2, ...) ont pour extension .partN et
        // seraient masquées par accept=".zip". Le filtrage est fait côté
        // JS (regex .zip / .zip.partN) + validation serveur stricte.
        'id' => 'media-album-av-import-files',
      ],
      '#description' => $this->t('Select the package archive created by the export. For a multi-part export, select ALL .zip.partN files at once. Upload is chunked (8 MB) with progress, speed and resume — no PHP upload size limit.'),
    ];
    // URIs finales (temporary://album-import/<token>/...) remplies par le JS.
    $form['import']['uploaded_uris'] = [
      '#type' => 'hidden',
      '#attributes' => ['id' => 'media-album-av-import-uris'],
      '#default_value' => '',
    ];
    $form['import']['upload_progress'] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'media-album-av-upload-progress'],
    ];
    $form['import']['upload_progress']['panel'] = [
      '#markup' => '<div class="media-album-av-dl-panel" hidden>'
        . '<div class="media-album-av-dl-total"><strong>' . $this->t('Upload progress') . '</strong> '
        . '<span class="media-album-av-ul-total-label"></span></div>'
        . '<div class="media-album-av-dl-total-bar"><div class="media-album-av-ul-total-fill media-album-av-dl-total-fill"></div></div>'
        . '<ol class="media-album-av-ul-files media-album-av-dl-files"></ol>'
        . '</div>',
      '#allowed_tags' => ['div', 'strong', 'span', 'ol', 'li'],
    ];
    $form['#attached']['drupalSettings']['mediaAlbumAvImportUpload'] = [
      'statusUrl' => Url::fromRoute('media_album_av.export_upload_status')->toString(),
      'uploadUrl' => Url::fromRoute('media_album_av.export_upload')->toString(),
      'csrfToken' => \Drupal::csrfToken()->get(),
    ];
    $form['#attached']['library'][] = 'media_album_av/export-upload';

    $form['import']['staging_scheme'] = [
      '#type' => 'select',
      '#title' => $this->t('Staging storage for upload'),
      '#options' => [
        'private' => $this->t('Private files (private://) — recommended for large archives (disk, quasi unlimited)'),
        'temporary' => $this->t('Temporary files (temporary://) — /tmp, may be a small tmpfs'),
      ],
      '#default_value' => 'private',
      '#description' => $this->t('Where uploaded parts, the reassembled archive and the extraction live. Use private for multi-GB imports.'),
    ];

    $form['import']['source'] = [
      '#type' => 'textfield',
      '#title' => $this->t('... or package directory URI'),
      '#default_value' => '',
      '#description' => $this->t('Alternative to the upload: directory containing manifest.json and files/. Missing taxonomy terms are recreated from their paths.'),
    ];

    $form['import']['target_scheme'] = [
      '#type' => 'select',
      '#title' => $this->t('Storage location'),
      '#options' => $this->albumCreate->getStorageLocationOptions(),
      '#default_value' => $this->albumCreate->getPreferredStorageLocation(),
      '#required' => TRUE,
      '#description' => $this->t('Where media files are stored for the imported album.'),
    ];

    $form['import']['thumbnail_storage'] = [
      '#type' => 'select',
      '#title' => $this->t('Derivatives storage location'),
      '#options' => $this->albumCreate->getThumbnailStorageOptions(),
      '#default_value' => $this->albumCreate->getPreferredThumbnailStorage(),
      '#required' => FALSE,
      '#description' => $this->t('Where generated thumbnails and image style derivatives for the imported album are stored.'),
    ];

    $form['import']['no_files'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Import media references only (skip missing source files)'),
      '#default_value' => FALSE,
      '#description' => $this->t('If checked, media entries without source files in the package are imported as media entities without file references (metadata only). The source files should be copied manually later, then the media file references can be set.'),
    ];

    $form['import']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Import album'),
      '#submit' => ['::importSubmit'],
      // Verrouillé tant que l'upload chunké n'est pas terminé (le JS le
      // déverrouille). Sécurité serveur dans importSubmit() : refuse si les
      // URIs ne correspondent pas à des fichiers complets.
      '#attributes' => ['id' => 'media-album-av-import-submit'],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
  }

  /**
   * Handles the export button.
   */
  public function exportSubmit(array &$form, FormStateInterface $form_state) {
    // Note: entity_autocomplete is not #tree here, values arrive flat.
    $nid = (int) $form_state->getValue('nid');
    $destination = trim((string) $form_state->getValue('destination'));
    $part_size = (int) $form_state->getValue('part_size');
    $auto_download = (bool) $form_state->getValue('auto_download');
    if ($nid <= 0 || $destination === '') {
      $this->messenger()->addError($this->t('Select an album and a destination directory.'));
      return;
    }
    // SEC-9 : ne jamais faire confiance au nid posté (un POST forgé peut
    // cibler n'importe quel album). Vérifier l'accès en lecture au nœud.
    $album = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$album || $album->bundle() !== 'media_album_av' || !$album->access('view')) {
      $this->messenger()->addError($this->t('You are not allowed to export this album.'));
      return;
    }

    // Sécuriser : forcer l'export sous private://album-export (téléchargeable
    // via le contrôleur). temporary:// (/tmp) n'est pas servi par le web.
    $destination = $this->normalizeExportDestination($destination);

    $manifest = $this->exportImport->prepareExport($nid, $destination);
    if ($manifest === NULL) {
      $this->messenger()->addError($this->t('Could not prepare the export package.'));
      return;
    }

    // Export option: no files (media references only).
    $no_files = (bool) $form_state->getValue('no_files');
    $manifest['no_files'] = $no_files;

    $operations = [];
    foreach ($manifest['mids'] as $mid) {
      $operations[] = [
        [static::class, 'processExportMedia'],
        [$manifest, $mid],
      ];
    }
    // Finalize even with zero media (writes manifest + archive).
    $operations[] = [
      [static::class, 'finishExport'],
      [$manifest, $part_size, $auto_download],
    ];

    batch_set([
      'title' => $this->t('Exporting album @nid', ['@nid' => $nid]),
      'operations' => $operations,
      'finished' => [static::class, 'finishedExport'],
      'file' => str_replace(\Drupal::root() . '/', '', __FILE__),
    ]);
  }

  /**
   * Batch operation: exports a single media.
   */
  public static function processExportMedia(array $manifest, int $mid, array &$context): void {
    $service = \Drupal::service('media_album_av.export_import');
    if (!isset($context['results']['manifest'])) {
      $context['results']['manifest'] = $manifest;
      $context['results']['stats'] = ['medias' => 0, 'files' => 0, 'errors' => 0];
    }

    $result = $service->exportSingleMedia($context['results']['manifest'], $mid);
    foreach ($result as $key => $value) {
      $context['results']['stats'][$key] += $value;
    }
    $context['message'] = t('Exported media @mid.', ['@mid' => $mid]);
  }

  /**
   * Batch operation: writes the manifest and creates the archive.
   */
  public static function finishExport(array $manifest, int $part_size, bool $auto_download, array &$context): void {
    $service = \Drupal::service('media_album_av.export_import');
    // Merge medias exported by previous operations.
    if (isset($context['results']['manifest']['medias'])) {
      $manifest['medias'] = $context['results']['manifest']['medias'];
    }
    $final = $service->finalizeExport($manifest, $part_size);
    $context['results']['stats']['terms'] = $final['terms'];
    $context['results']['archives'] = $final['archives'];
    $context['results']['multipart'] = $final['multipart'];
    $context['results']['auto_download'] = $auto_download;
    $context['results']['destination'] = $manifest['destination'];
    $context['results']['nid'] = $manifest['nid'] ?? 0;
  }

  /**
   * Batch finished callback for export.
   */
  public static function finishedExport(bool $success, array $results, array $operations): void {
    $stats = $results['stats'] ?? ['medias' => 0, 'files' => 0, 'errors' => 0, 'terms' => 0];
    if ($success) {
      $archives = $results['archives'] ?? [];
      $multipart = !empty($results['multipart']);
      $auto_download = !empty($results['auto_download']);
      $destination = $results['destination'] ?? '';

      // Le nouvel export a réussi : supprimer le précédent export du même
      // album (devenu inutile). Seuls les fichiers suivis sont supprimés.
      $nid = (int) ($results['nid'] ?? 0);
      if ($nid > 0 && $destination !== '') {
        \Drupal::service('media_album_av.export_import')->purgePreviousAlbumExports($nid, $destination);
      }

      // Persister les liens en tempstore : le batch redirige vers une requête
      // neuve, donc $results ne survit pas jusqu'au buildForm suivant.
      $downloads = [];
      foreach ($archives as $archive_uri) {
        $relative = preg_replace('#^private://album-export/#', '', $archive_uri);
        if ($relative === $archive_uri) {
          continue;
        }
        $real = \Drupal::service('file_system')->realpath($archive_uri);
        // PHP natif uniquement : le service file_system est décoré par s3fs
        // en prod (S3fsFileSystemD103) et n'offre ni getFileSize() ni
        // formatSize(). filesize()/format_size() n'ont aucune dépendance.
        $size = ($real && is_file($real)) ? (int) @filesize($real) : 0;
        $downloads[] = [
          'relative' => $relative,
          // SEC-9 : nid de l'album exporté, re-vérifié au téléchargement.
          'nid' => (int) ($results['nid'] ?? 0),
          'label' => basename($archive_uri),
          'basename' => preg_replace('/\.part\d+$/', '', basename($archive_uri)),
          'size' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create($size), fn() => format_size($size)),
          'bytes' => $size,
          'multipart' => $multipart,
          'auto' => $auto_download,
          // SEC-8 : propriétaire de l'archive (contrôlé au téléchargement).
          'uid' => (int) \Drupal::currentUser()->id(),
        ];
      }
      if (!empty($downloads)) {
        \Drupal::service('tempstore.private')->get('media_album_av')->set('export_downloads', $downloads);
      }

      // Message SANS HTML : le messenger échappe les balises (d'où le
      // "<a href...>" affiché en texte). Les vrais liens cliquables sont
      // rendus dans la section "Download ready archives" du formulaire.
      \Drupal::messenger()->addStatus(t(
        'Export done. Medias: @medias, files: @files, terms: @terms, errors: @errors. @count archive(s) ready below (@mode).',
        [
          '@medias' => $stats['medias'],
          '@files' => $stats['files'],
          '@terms' => $stats['terms'] ?? 0,
          '@errors' => $stats['errors'],
          '@count' => count($downloads),
          '@mode' => $multipart ? t('multi-part')->render() : t('single archive')->render(),
        ]
      ));
    }
    else {
      \Drupal::messenger()->addError(t('Export did not complete. Check the logs.'));
    }
  }

  /**
   * Normalizes the export destination under private://album-export.
   */
  protected function normalizeExportDestination(string $destination): string {
    $destination = rtrim($destination, '/');
    // Refuser les schemes non téléchargeables (temporary://, public:// brut...).
    if (strpos($destination, 'private://album-export') !== 0) {
      // Extraire un nom de dossier sûr depuis la saisie.
      $base = basename(preg_replace('#^[a-z0-9]+://#i', '', $destination));
      $base = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $base);
      if ($base === '' || $base === '-') {
        $base = 'album-export-' . date('Ymd-His');
      }
      $destination = 'private://album-export/' . $base;
      $this->messenger()->addWarning($this->t('Destination moved under @dest so archives can be downloaded (temporary:// is not web-accessible).', ['@dest' => $destination]));
    }
    return $destination;
  }

  /**
   * Returns pending download links stored by the last export.
   *
   * @return array[]
   *   List of ['relative', 'label', 'basename', 'size', 'multipart', 'auto'].
   */
  protected function getPendingDownloads(): array {
    try {
      $downloads = \Drupal::service('tempstore.private')->get('media_album_av')->get('export_downloads') ?? [];
    }
    catch (\Exception $e) {
      return [];
    }
    // Ne garder que les fichiers existants.
    $file_system = \Drupal::service('file_system');
    $valid = [];
    foreach ($downloads as $download) {
      $real = $file_system->realpath('private://album-export/' . ($download['relative'] ?? ''));
      if ($real && is_file($real)) {
        $valid[] = $download;
      }
    }
    // Si tous les fichiers sont marqués 'done', on désactive le mode auto.
    $all_done = TRUE;
    foreach ($valid as $download) {
      if (empty($download['done'])) {
        $all_done = FALSE;
        break;
      }
    }
    if ($all_done) {
      foreach ($valid as &$download) {
        $download['auto'] = FALSE;
      }
      unset($download);
    }
    return $valid;
  }

  /**
   * Builds the download URL for an export file, or NULL if unavailable.
   *
   * Never throws: Url::fromRoute() raises RouteNotFoundException when the
   * route cache does not know media_album_av.export_download yet (code
   * deployed but caches not rebuilt). A 500 here would break the whole form.
   */
  protected function buildDownloadUrl(string $relative): ?Url {
    try {
      $url = Url::fromRoute('media_album_av.export_download', [], ['query' => ['file' => $relative]]);
      // Force la génération pour détecter une route manquante tout de suite.
      $url->toString();
      return $url;
    }
    catch (\Exception $e) {
      \Drupal::logger('media_album_av')->warning('Export download route unavailable for @file: @error', [
        '@file' => $relative,
        '@error' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Dismisses the download section.
   */
  public function clearDownloadsSubmit(array &$form, FormStateInterface $form_state) {
    \Drupal::service('tempstore.private')->get('media_album_av')->delete('export_downloads');
    $this->messenger()->addStatus($this->t('Download links dismissed (files are kept under private://album-export).'));
  }

  /**
   * Handles the import button.
   */
  public function importSubmit(array &$form, FormStateInterface $form_state) {
    // Note: fields are not #tree here, values arrive flat.
    $source = trim((string) $form_state->getValue('source'));

    // Upload chunké (JS) : URIs finales en JSON dans le champ hidden.
    $staging_scheme = MediaAlbumAvExportImport::resolveStagingScheme((string) $form_state->getValue('staging_scheme'));
    $uploaded_uris = [];
    $raw_uris = trim((string) $form_state->getValue('uploaded_uris'));
    if ($raw_uris !== '') {
      $decoded = json_decode($raw_uris, TRUE);
      if (is_array($decoded)) {
        // Confinement : uniquement <staging>://album-import/<token>/<name>.zip*.
        foreach ($decoded as $uri) {
          if (is_string($uri) && preg_match('#^(?:temporary|private)://album-import/[A-Za-z0-9_-]{8,64}/[^/]+\.zip(\.part\d+)?$#', $uri) && file_exists($uri)) {
            $uploaded_uris[] = $uri;
          }
        }
      }
    }
    if (!empty($uploaded_uris)) {
      // Un seul .zip complet : chaîne simple. Sinon (parts) : tableau pour
      // réassemblage multi-part dans assembleWithProgress().
      $source = count($uploaded_uris) === 1 && substr($uploaded_uris[0], -4) === '.zip'
        ? $uploaded_uris[0]
        : $uploaded_uris;
    }

    if (empty($source)) {
      $this->messenger()->addError($this->t('Upload a .zip archive (or all .zip.partN files) or enter a package directory URI.'));
      return;
    }

    $target_scheme = (string) $form_state->getValue('target_scheme');

    // Garde serveur : si des URIs uploadées sont déclarées, elles doivent
    // exister ET être complètes (taille > 0). Sinon l'utilisateur a cliqué
    // "Import album" avant la fin de l'upload (JS contourné / double-clic).
    if (!empty($uploaded_uris)) {
      foreach ($uploaded_uris as $uri) {
        $real = \Drupal::service('file_system')->realpath($uri);
        if (!$real || !is_file($real) || filesize($real) <= 0) {
          $this->messenger()->addError($this->t('Upload is not finished yet (@file is incomplete). Wait for all progress bars to reach 100% before clicking Import album.', ['@file' => basename($uri)]));
          return;
        }
      }
    }

    // Diagnostic espace disque : l'assemblage + extraction d'un multi-Go
    // nécessite ~3x la taille de l'archive sur le staging choisi. Si le
    // staging est plein, le batch resterait bloqué sans message — d'où un
    // refus explicite ici.
    if (!empty($uploaded_uris)) {
      $needed = 0;
      foreach ($uploaded_uris as $uri) {
        $real = \Drupal::service('file_system')->realpath($uri);
        $needed += ($real && is_file($real)) ? filesize($real) : 0;
      }
      // Besoin estimé : parts + zip réassemblé + extraction ≈ 3x.
      $needed *= 3;
      $staging_real = \Drupal::service('file_system')->realpath($staging_scheme . '://');
      $free = $staging_real ? @disk_free_space($staging_real) : FALSE;
      if ($needed > 0 && $free !== FALSE && $free < $needed) {
        $this->messenger()->addError($this->t('Not enough disk space for import on @scheme: need ~@need free, only @free available on @path. Free up space or switch staging storage. The upload itself is kept and can be resumed.', [
          '@scheme' => $staging_scheme . '://',
          '@need' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create($needed), fn() => format_size($needed)),
          '@free' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create($free), fn() => format_size($free)),
          '@path' => $staging_real,
        ]));
        \Drupal::logger('media_album_av')->error('Import refused: need ~@need free on @scheme, only @free available.', [
          '@need' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create($needed), fn() => format_size($needed)),
          '@scheme' => $staging_scheme . '://',
          '@free' => \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.2.0', fn() => \Drupal\Core\StringTranslation\ByteSizeMarkup::create($free), fn() => format_size($free)),
        ]);
        return;
      }
    }

    // Batch en phases visibles : assemblage → extraction → import médias →
    // finalisation. assembleImportPackage() et extractImportPackage() sont
    // des opérations batch avec progression, au lieu d'un appel bloquant
    // avant batch_set() qui figeait la page sans retour.
    // Le watcher JS (page /batch) surveille le heartbeat via tempstore.
    // Tous les dossiers de travail vivent sur le staging choisi (private
    // par défaut : disque, pas le tmpfs limité de temporary://).
    $watch_dir = is_array($source) ? $staging_scheme . '://album-import-parts-' . time() . '-' . bin2hex(random_bytes(4)) : (string) $source;
    if (is_string($source) && preg_match('/\.zip\.part\d+$/', $source)) {
      $watch_dir = preg_replace('/\.part\d+$/', '', $source);
      $watch_dir = substr($watch_dir, 0, strrpos($watch_dir, '/'));
    }
    elseif (is_string($source) && substr($source, -4) === '.zip') {
      $watch_dir = substr($source, 0, strrpos($source, '/'));
    }
    try {
      \Drupal::service('tempstore.private')->get('media_album_av')->set('import_batch_watch', [
        'dir' => $watch_dir,
        'progress_url' => Url::fromRoute('media_album_av.export_import_progress')->toString(),
        'started' => \Drupal::time()->getRequestTime(),
      ]);
    }
    catch (\Exception $e) {
    }

    // Stockez les choix de stockage faits par l'utilisateur sur le formulaire
    // (emplacement source + stockage des dérivés) pour qu'ils soient appliqués
    // à l'album créé lors de finishImport() (tempstore traverse les
    // requêtes du batch qui reconstruisent le formulaire).
    $storage_values = [
      'storage_location' => (string) ($form_state->getValue('target_scheme') ?? ''),
      'thumbnail_storage' => (string) ($form_state->getValue('thumbnail_storage') ?? ''),
    ];
    try {
      \Drupal::service('tempstore.private')->get('media_album_av')->set('import_storage', $storage_values);
    }
    catch (\Exception $e) {
    }

    // BUG-5 : les opérations sont toutes déclarées ici, avant batch_set().
    // La phase médias est UNE seule opération qui boucle sur ses médias via
    // $context['sandbox'] (le sandbox est persisté par le batch entre les
    // passages HTTP) : plus aucune manipulation des internals du batch
    // (_batch_queue, $batch['sets'][...]['count'|'total']), qui cassaient
    // silencieusement quand le format interne changeait.
    $operations = [
      [
        [static::class, 'assembleImportPackage'],
        [$source, $staging_scheme],
      ],
      [
        [static::class, 'extractImportPackage'],
        [$staging_scheme],
      ],
      [
        [static::class, 'importMediaBatch'],
        [$target_scheme],
      ],
      [
        [static::class, 'finishImport'],
        [],
      ],
    ];

    batch_set([
      'title' => $this->t('Importing album package'),
      'operations' => $operations,
      'finished' => [static::class, 'finishedImport'],
      'file' => str_replace(\Drupal::root() . '/', '', __FILE__),
    ]);
  }

  /**
   * Batch operation: assembles uploaded parts into a single .zip.
   *
   * Reports progress (bytes written / expected) so a multi-GB reassembly
   * shows activity instead of a frozen page.
   */
  public static function assembleImportPackage(string|array $source, string $staging_scheme, array &$context): void {
    $service = \Drupal::service('media_album_av.export_import');
    if (!isset($context['sandbox']['assemble'])) {
      $context['sandbox']['assemble'] = ['started' => FALSE];
      $context['results']['assemble_source'] = $source;
    }
    if (is_string($source) && substr($source, -4) === '.zip') {
      // Pas d'assemblage nécessaire.
      $context['results']['assembled'] = $source;
      $context['finished'] = 1;
      $context['message'] = t('Single archive, no reassembly needed.');
      return;
    }
    // Déléguer au service : itératif (budget ~20 s par passage HTTP).
    // BUG-13 : plus de sentinelle 'IN_PROGRESS'. NULL + finished < 1 signifie
    // « budget épuisé, on reprendra » ; NULL + finished = 1 signifie échec.
    $assembled = $service->assembleWithProgress($source, $context, $staging_scheme);
    if ($assembled === NULL) {
      if (($context['finished'] ?? 1) < 1) {
        // Pas terminé : le batch rappellera avec le sandbox persisté.
        return;
      }
      $context['results']['assemble_error'] = TRUE;
      $context['finished'] = 1;
      return;
    }
    $context['results']['assembled'] = $assembled;
    $context['finished'] = 1;
    $context['message'] = t('Archive reassembled.');
  }

  /**
   * Batch operation: extracts the assembled .zip with progress.
   *
   * It only records the extracted directory in $context['results']; the next
   * declared operation (importMediaBatch) then consumes it.
   */
  public static function extractImportPackage(string $staging_scheme, array &$context): void {
    if (!empty($context['results']['assemble_error'])) {
      $context['finished'] = 1;
      return;
    }
    $assembled = $context['results']['assembled'] ?? NULL;
    if (!is_string($assembled)) {
      $context['results']['assemble_error'] = TRUE;
      $context['finished'] = 1;
      return;
    }
    if (substr($assembled, -4) !== '.zip' && !preg_match('/\.zip\.part\d+$/', $assembled)) {
      // Déjà un dossier extrait : importMediaBatch() le consommera.
      $context['results']['extracted'] = $assembled;
      $context['finished'] = 1;
      $context['message'] = t('Package directory ready.');
      return;
    }
    $service = \Drupal::service('media_album_av.export_import');
    $scheme = MediaAlbumAvExportImport::resolveStagingScheme($staging_scheme);
    // IMPORTANT : dossier stable entre les passages du batch. Avec time() ici,
    // chaque passage créait un NOUVEAU dossier vide pendant que le sandbox
    // disait "done=20" → seuls les 20 derniers fichiers survivaient dans le
    // dernier dossier (130 médias manquants, errors: 130).
    if (empty($context['sandbox']['extract_dir'])) {
      // BUG-9 : suffixe aléatoire pour éviter que deux imports lancés la
      // même seconde partagent le même répertoire d'extraction.
      $context['sandbox']['extract_dir'] = $scheme . '://album-import-' . time() . '-' . bin2hex(random_bytes(4));
    }
    $extract_dir = $context['sandbox']['extract_dir'];
    $ok = $service->extractWithProgress($assembled, $extract_dir, $context);
    if (!$ok) {
      // Extraction pas encore finie (nouveau passage batch) ou échec.
      // extractWithProgress() retourne FALSE dans les deux cas : on distingue
      // via $context['finished'] (< 1 = encore du travail → on revient).
      if (($context['finished'] ?? 1) < 1) {
        return;
      }
      $context['results']['assemble_error'] = TRUE;
      $context['finished'] = 1;
      return;
    }
    // Extraction terminée : importMediaBatch() consommera le dossier.
    $context['results']['extracted'] = $extract_dir;
    $context['finished'] = 1;
    $context['message'] = t('Archive extracted.');
  }

  /**
   * Batch operation: imports all media entries, one per sandbox iteration.
   *
   * BUG-5 : the media phase is a single declared operation. It loops over the
   * manifest on its own using $context['sandbox'] (persisted by the batch API
   * between HTTP passes), instead of appending hidden operations to the batch
   * queue and mutating $batch['sets'][...]['count'|'total'].
   *
   * Only scalar counters live in the sandbox: never the manifest (several MB)
   * nor the extracted directory array, so the serialized batch stays small.
   * Each iteration reloads the manifest from disk (OS page cache) through
   * importSingleMediaFromDir().
   */
  public static function importMediaBatch(string $target_scheme, array &$context): void {
    if (!empty($context['results']['assemble_error'])) {
      $context['finished'] = 1;
      return;
    }
    $extract_dir = $context['results']['extracted'] ?? NULL;
    if (!is_string($extract_dir) || $extract_dir === '') {
      $context['results']['assemble_error'] = TRUE;
      $context['finished'] = 1;
      return;
    }

    // Initialisation du sandbox : on ne garde que le nombre total de médias.
    if (!isset($context['sandbox']['total'])) {
      $manifest_path = rtrim($extract_dir, '/') . '/manifest.json';
      $manifest = is_file($manifest_path) ? json_decode((string) @file_get_contents($manifest_path), TRUE) : NULL;
      if (!is_array($manifest) || empty($manifest['album'])) {
        $context['results']['assemble_error'] = TRUE;
        $context['finished'] = 1;
        return;
      }
      $context['sandbox']['total'] = count($manifest['medias'] ?? []);
      $context['sandbox']['current'] = 0;
      $context['results']['stats'] = ['medias' => 0, 'files' => 0, 'errors' => 0];
      $context['results']['terms'] = count($manifest['terms'] ?? []);
      $context['results']['mid_map'] = [];
    }

    $total = (int) $context['sandbox']['total'];
    if ($total <= 0) {
      $context['finished'] = 1;
      $context['message'] = t('No media entry to import.');
      return;
    }

    $index = (int) $context['sandbox']['current'];
    $service = \Drupal::service('media_album_av.export_import');
    $result = $service->importSingleMediaFromDir($extract_dir, $index, $target_scheme, $context['results']['mid_map']);
    foreach (['medias', 'files', 'errors'] as $key) {
      $context['results']['stats'][$key] += $result[$key] ?? 0;
    }
    if (isset($result['terms'])) {
      $context['results']['terms'] = $result['terms'];
    }

    $index++;
    $context['sandbox']['current'] = $index;
    // Progression : le batch rappellera cette opération tant que < 1.
    $context['finished'] = min(1, $index / $total);
    $context['message'] = t('Imported media entry @index of @total.', [
      '@index' => $index,
      '@total' => $total,
    ]);
  }

  /**
   * Batch operation: recreates the album node.
   */
  public static function finishImport(array &$context): void {
    if (!empty($context['results']['assemble_error'])) {
      $context['finished'] = 1;
      return;
    }
    $extract_dir = $context['results']['extracted'] ?? NULL;
    if (!is_string($extract_dir) || $extract_dir === '') {
      $context['results']['assemble_error'] = TRUE;
      $context['finished'] = 1;
      return;
    }
    $service = \Drupal::service('media_album_av.export_import');
    $mid_map = $context['results']['mid_map'] ?? [];
    unset($context['results']['mid_map']);
    $context['results']['stats'] = $context['results']['stats'] ?? ['medias' => 0, 'files' => 0, 'errors' => 0];

    // Appliquer les choix de stockage du formulaire d'import (emportés dans
    // tempstore par importSubmit()).
    $storage_values = [];
    try {
      $storage_values = \Drupal::service('tempstore.private')->get('media_album_av')->get('import_storage') ?? [];
    }
    catch (\Exception $e) {
    }
    $storage_values = array_filter($storage_values) ?: NULL;

    $final = $service->finalizeImportFromDir($extract_dir, $mid_map, $storage_values);
    $context['results']['nid'] = $final['nid'];
    $context['results']['stats']['errors'] += $final['errors'];
  }

  /**
   * Batch finished callback for import.
   */
  public static function finishedImport(bool $success, array $results, array $operations): void {
    if (!$success || !empty($results['assemble_error'])) {
      \Drupal::messenger()->addError(t('Could not read the package (reassembly or extraction failed, or manifest.json missing/invalid). Check the logs.'));
      return;
    }
    $stats = $results['stats'] ?? ['medias' => 0, 'files' => 0, 'errors' => 0];
    if ($success) {
      \Drupal::messenger()->addStatus(t(
        'Import done. New album NID: @nid, medias: @medias, files: @files, terms: @terms, errors: @errors.',
        [
          '@nid' => $results['nid'] ?? 0,
          '@medias' => $stats['medias'],
          '@files' => $stats['files'],
          '@terms' => $results['terms'] ?? 0,
          '@errors' => $stats['errors'],
        ]
      ));
    }
    else {
      \Drupal::messenger()->addError(t('Import did not complete. Check the logs.'));
    }
  }

}
