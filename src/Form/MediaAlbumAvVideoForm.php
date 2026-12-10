<?php

namespace Drupal\media_album_av\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\media_album_av_common\Service\MediaSaver;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Diagnostic et correction des vidéos d'albums.
 *
 * Pour chaque fichier vidéo : ffprobe (codecs), moov en tête (faststart),
 * lisibilité navigateur. Actions : remux faststart (sans ré-encodage) ou
 * ré-encodage H.264/AAC (vidéos non lisibles). Les fichiers sont traités
 * en place (même URI, même fid), via un batch avec progression.
 */
class MediaAlbumAvVideoForm extends FormBase {

  public function __construct(
    protected MediaSaver $mediaSaver,
    protected FileSystemInterface $fileSystem,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('media_album_av_common.media_saver'),
      $container->get('file_system'),
      $container->get('entity_type.manager')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'media_album_av_video_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['#tree'] = TRUE;
    // BUG-19 : ce formulaire dépend de l'état des fichiers / médias. Ne pas
    // le mettre en cache plutôt que d'invalider tout le render cache.
    $form['#cache']['max-age'] = 0;
    $rows = $this->scanVideos();

    // Scinde en 2 listes : anomalies (à corriger) vs conformes (OK).
    $issues = [];
    $clean = [];
    foreach ($rows as $fid => $r) {
      if ($r['needs_remux'] || $r['needs_transcode']) {
        $issues[$fid] = $r;
      }
      else {
        $clean[$fid] = $r;
      }
    }

    $need_remux = count(array_filter($issues, fn($r) => $r['needs_remux']));
    $need_transcode = count(array_filter($issues, fn($r) => $r['needs_transcode']));

    $form['summary'] = [
      '#markup' => '<p>' . $this->t('@total vidéos : @issues à vérifier (@remux à remuxer, @transcode à ré-encoder), @ok conforme(s). Le diagnostic précis (codec, faststart) se fait pendant le Rescan, sans téléchargement à l\'affichage.', [
        '@total' => count($rows),
        '@issues' => count($issues),
        '@remux' => $need_remux,
        '@transcode' => $need_transcode,
        '@ok' => count($clean),
      ]) . '</p>',
    ];
    $album_nid = (int) (\Drupal::request()->query->get('album') ?? 0);
    if ($album_nid > 0) {
      // Carried through the POST (the query string is not preserved by
      // the form action) so submit handlers — Rescan in particular —
      // stay scoped to this album.
      $form['album_filter_nid'] = [
        '#type' => 'hidden',
        '#default_value' => $album_nid,
      ];
      try {
        $album = $this->entityTypeManager->getStorage('node')->load($album_nid);
        // SEC-10 : ne pas divulguer le titre d'un album non accessible.
        if ($album && $album->access('view')) {
          $form['album_filter'] = [
            '#markup' => '<p>' . $this->t('Filtré sur l\'album : <strong>@t</strong> (nid @n) — <a href="@url">voir toutes les vidéos</a>', [
              '@t' => $album->label(),
              '@n' => $album_nid,
              '@url' => \Drupal\Core\Url::fromRoute('media_album_av.videos')->toString(),
            ]) . '</p>',
          ];
        }
      }
      catch (\Throwable $e) {
        \Drupal::logger('media_album_av')->warning('Could not load album @nid for video filter: @error', [
          '@nid' => $album_nid,
          '@error' => $e->getMessage(),
        ]);
      }
    }

    $header = [
      'file' => $this->t('Fichier'),
      'size' => $this->t('Taille'),
      'codec' => $this->t('Codec vidéo'),
      'faststart' => $this->t('Faststart'),
      'readable' => $this->t('Lisibilité'),
      'checked' => $this->t('Check'),
      'preview' => $this->t('Aperçu'),
      'action' => $this->t('Action'),
    ];

    // 1re liste : anomalies (ouverte par défaut, sélectionnable).
    $form['issues'] = [
      '#type' => 'details',
      '#title' => $this->t('Anomalies (@n)', ['@n' => count($issues)]),
      '#open' => TRUE,
    ];
    $form['issues']['videos'] = [
      '#type' => 'tableselect',
      '#header' => $header,
      '#options' => $this->buildRows($issues),
      '#empty' => $this->t('Aucune anomalie : toutes les vidéos sont conformes. 🎉'),
    ];

    // 2e liste : conformes (repliée par défaut, lecture seule).
    $form['clean'] = [
      '#type' => 'details',
      '#title' => $this->t('Conformes (@n)', ['@n' => count($clean)]),
      '#open' => FALSE,
    ];
    $form['clean']['table'] = [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $this->buildRows($clean, FALSE),
      '#empty' => $this->t('Aucune vidéo conforme pour le moment.'),
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['back_to_dashboard'] = [
      '#type' => 'link',
      '#title' => $this->t('Retour au dashboard'),
      '#url' => \Drupal\Core\Url::fromRoute('media_album_av.dashboard'),
      '#attributes' => ['class' => ['button']],
    ];
    $form['actions']['remux'] = [
      '#type' => 'submit',
      '#value' => $this->t('Remux faststart (rapide, sans perte)'),
      '#submit' => [[$this, 'submitRemux']],
    ];
    $form['actions']['transcode'] = [
      '#type' => 'submit',
      '#value' => $this->t('Ré-encoder H.264/AAC (vidéos non lisibles)'),
      '#submit' => [[$this, 'submitTranscode']],
    ];
    $form['actions']['rescan'] = [
      '#type' => 'submit',
      '#value' => $album_nid > 0
        ? $this->t('Rescan (cet album uniquement)')
        : $this->t('Rescan all (tout re-vérifier)'),
      '#submit' => [[$this, 'submitRescan']],
    ];
    $form['actions']['delete'] = [
      '#type' => 'submit',
      '#value' => $this->t('Supprimer fichiers + médias sélectionnés'),
      '#submit' => [[$this, 'submitDelete']],
      '#attributes' => ['class' => ['button--danger']],
    ];

    return $form;
  }

  /**
   * Construit les lignes d'un tableau vidéo.
   *
   * @param array $rows
   *   Lignes [fid => diagnostic].
   * @param bool $selectable
   *   TRUE pour tableselect (options), FALSE pour table simple (rows).
   */
  protected function buildRows(array $rows, bool $selectable = TRUE): array {
    // tableselect : les options sont des lignes de cellules ; pour du HTML
    // non échappé, chaque cellule passe par un render array inline_template
    // (les tableaux ['data' => ...] ne sont pas supportés ici).
    $out = [];
    foreach ($rows as $fid => $r) {
      $status = !empty($r['pending'])
        ? $this->t('À vérifier (Rescan)')
        : ($r['needs_transcode']
          ? $this->t('Non lisible → ré-encoder')
          : ($r['needs_remux'] ? $this->t('Remux faststart requis') : $this->t('OK')));
      $cells = [
        'file' => [
          'data' => [
            '#type' => 'inline_template',
            '#template' => '<strong>{{ filename }}</strong><br><small>fid {{ fid }}</small>',
            '#context' => ['filename' => $r['filename'], 'fid' => $fid],
          ],
        ],
        'size' => $r['size_mo'] . ' Mo',
        'codec' => $r['video_codec'] ?: '—',
        'faststart' => [
          'data' => [
            '#type' => 'inline_template',
            '#template' => '{{ mark }}',
            '#context' => ['mark' => ($r['faststart'] ?? NULL) === NULL ? '—' : ($r['faststart'] ? '✅' : '❌')],
          ],
        ],
        'readable' => [
          'data' => [
            '#type' => 'inline_template',
            '#template' => '{{ mark }}',
            '#context' => ['mark' => ($r['browser_readable'] ?? NULL) === NULL ? '—' : ($r['browser_readable'] ? '✅' : '❌')],
          ],
        ],
        'checked' => [
          'data' => [
            '#type' => 'inline_template',
            '#template' => '{{ mark }}',
            '#context' => ['mark' => !empty($r['checked']) ? '✅' : '—'],
          ],
        ],
        'preview' => [
          'data' => [
            '#type' => 'inline_template',
            '#template' => '<a href="{{ url }}" target="_blank" class="button button--small" title="{{ title }}">▶ {{ label }}</a>',
            '#context' => [
              'url' => $r['preview_url'] ?? '#',
              'title' => $this->t('Ouvrir la vidéo dans une petite fenêtre'),
              'label' => $this->t('Voir'),
            ],
          ],
        ],
        'action' => [
          'data' => [
            '#type' => 'inline_template',
            '#template' => '{{ status }}',
            '#context' => ['status' => $status],
          ],
        ],
      ];
      if ($selectable) {
        $out[$fid] = $cells;
      }
      else {
        $out[] = $cells;
      }
    }
    return $out;
  }

  /**
   * Liste les vidéos SANS téléchargement (métadonnées fichier + flag média).
   *
   * Le diagnostic lourd (ffprobe + moov, 32 Mo par fichier) ne se fait QUE
   * dans le batch rescan : afficher le formulaire ne télécharge plus rien,
   * la page s'affiche instantanément même avec 43+ vidéos.
   */
  protected function scanVideos(): array {
    $storage = $this->entityTypeManager->getStorage('file');
    $fids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('filemime', static::videoMimeTypes(), 'IN')
      ->sort('fid')
      ->execute();
    // Filtre optionnel par album (?album=NID) : contrôle ciblé.
    $album_nid = (int) (\Drupal::request()->query->get('album') ?? 0);
    $album_fids = NULL;
    if ($album_nid > 0) {
      $album_fids = $this->findFileIdsByAlbum($album_nid);
    }
    $rows = [];
    $media_storage = $this->entityTypeManager->getStorage('media');
    foreach ($storage->loadMultiple($fids) as $fid => $file) {
      if (is_array($album_fids) && !isset($album_fids[$fid])) {
        continue;
      }
      $uri = $file->getFileUri();
      // Médias liés à ce fichier (pour le flag "vérifié").
      $mid = $this->findMediaIdByFile($fid);
      $checked = FALSE;
      if ($mid !== NULL) {
        $media = $media_storage->load($mid);
        if ($media && $media->hasField('field_media_album_av_video_check')) {
          try {
            $checked = (bool) $media->get('field_media_album_av_video_check')->value;
          }
          catch (\Throwable $e) {
            \Drupal::logger('media_album_av')->warning('Could not read video check flag for media @mid: @error', [
              '@mid' => $mid,
              '@error' => $e->getMessage(),
            ]);
          }
        }
      }
      // Fichier sans média (ou flag jamais posé) mais déjà validé par un
      // rescan : on s'appuie sur l'état persisté par fid.
      if (!$checked && $this->isVerified((int) $fid)) {
        $checked = TRUE;
      }
      // URL de prévisualisation : l'URL stockée en base (file_create_url),
      // qui respecte le scheme réel du fichier (public:// direct,
      // albumav:// via le proxy sécurisé, private:// via file_download).
      $preview_url = '#';
      try {
        $preview_url = \Drupal::service('file_url_generator')->generateString($uri);
      }
      catch (\Throwable $e) {
        \Drupal::logger('media_album_av')->warning('Could not generate preview URL for @uri: @error', [
          '@uri' => $uri,
          '@error' => $e->getMessage(),
        ]);
      }
      // Sans diagnostic lourd ici (pas de téléchargement à l'affichage) :
      // - flag posé → conforme connu (Conformes) ;
      // - sinon → "à vérifier" (Anomalies, statut pending).
      // Le vrai diagnostic (codec/faststart) est fait par le batch rescan
      // et persisté via le flag ; après correction (remux/transcode), le
      // batch pose aussi le flag si le résultat est conforme.
      // Le dernier diagnostic connu (codec/faststart/lisibilité, persisté
      // au rescan/correction) est réaffiché tel quel quand il existe.
      // Sans probe persisté, le seul flag « checked » legacy ne suffit
      // PLUS à déclarer le fichier conforme : il a pu être posé par des
      // rescans anciens (ex. HEVC alors classé lisible) alors que le
      // fichier n'est pas sondé. Ces fichiers repartent donc en
      // « à vérifier » (pending), faststart/lisibilité inconnus (NULL).
      $probe = static::getVideoProbe((int) $fid);
      if ($probe !== NULL) {
        $readable = !empty($probe['browser_readable']);
        $faststart = !empty($probe['faststart']);
        $checked = $readable && $faststart;
        $needs_remux = $readable && !$faststart;
        $needs_transcode = !$readable;
        $pending = FALSE;
      }
      else {
        $readable = NULL;
        $faststart = NULL;
        $checked = FALSE;
        $needs_remux = TRUE;
        $needs_transcode = FALSE;
        $pending = TRUE;
      }
      $rows[$fid] = [
        'filename' => $file->getFilename(),
        'size_mo' => (int) ($file->getSize() / 1048576),
        'video_codec' => $probe['video_codec'] ?? '',
        // Un fichier "checked" ne l'est que si le dernier probe a confirmé
        // lisibilité navigateur + faststart : afficher ces deux colonnes
        // en vert pour rester cohérent avec le ✅ de la colonne Check.
        'faststart' => $faststart,
        'browser_readable' => $readable,
        'needs_remux' => $needs_remux,
        'needs_transcode' => $needs_transcode,
        'checked' => $checked,
        'mid' => $mid,
        'preview_url' => $preview_url,
        'pending' => $pending,
      ];
    }
    return $rows;
  }

  /**
   * Fids des vidéos d'un album (via ses médias).
   *
   * @return array [fid => TRUE]
   */
  protected function findFileIdsByAlbum(int $nid): array {
    $out = [];
    try {
      $node = $this->entityTypeManager->getStorage('node')->load($nid);
      if (!$node || !$node->hasField('field_media_album_av_media')) {
        return $out;
      }
      // N3 (résiduelle SEC-10) : ne pas exposer les term IDs directory/event
      // d'un album que l'utilisateur ne peut pas voir.
      if (!$node->access('view')) {
        return $out;
      }
      $mids = array_column($node->get('field_media_album_av_media')->getValue(), 'target_id');
      if (empty($mids)) {
        return $out;
      }
      $medias = $this->entityTypeManager->getStorage('media')->loadMultiple($mids);
      foreach ($medias as $media) {
        if ($media->bundle() !== 'media_album_av_video' || !$media->hasField('field_media_album_av_video')) {
          continue;
        }
        $fid = $media->get('field_media_album_av_video')->target_id;
        if ($fid) {
          $out[(int) $fid] = TRUE;
        }
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('media_album_av')->warning('Could not resolve file IDs for album filter: @error', [
        '@error' => $e->getMessage(),
      ]);
    }
    return $out;
  }

  /**
   * Retrouve le mid d'un média référençant un fid (bundle vidéo).
   */
  protected function findMediaIdByFile(int $fid): ?int {
    try {
      $mids = static::findMediaIdsByFile($fid);
      return $mids ? (int) reset($mids) : NULL;
    }
    catch (\Throwable $e) {
      \Drupal::logger('media_album_av')->warning('Could not find media for file @fid: @error', [
        '@fid' => $fid,
        '@error' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Returns the video media IDs referencing a file.
   *
   * Single source of truth for the entity query duplicated in the batch
   * operations (BUG/dedup).
   *
   * @param int $fid
   *   File ID.
   *
   * @return int[]
   *   Media IDs.
   */
  protected static function findMediaIdsByFile(int $fid): array {
    return \Drupal::entityTypeManager()->getStorage('media')->getQuery()
      ->accessCheck(FALSE)
      ->condition('bundle', 'media_album_av_video')
      ->condition('field_media_album_av_video', $fid)
      ->execute();
  }

  /**
   * File MIME types considered as videos.
   *
   * @return string[]
   *   MIME types.
   */
  protected static function videoMimeTypes(): array {
    return [
      'video/mp4',
      'video/quicktime',
      'video/x-m4v',
      'video/webm',
      'video/x-msvideo',
      'video/ogg',
    ];
  }

  /**
   * État « vérifié conforme » mémorisé indépendamment du média lié.
   *
   * Un fichier peut n'être référencé par aucun média (doublon/orphelin après
   * un déplacement) : le flag média ne peut alors pas porter son état et le
   * fichier resterait éternellement « À vérifier », sans possibilité de le
   * faire sortir de la liste (un remux/transcode sans effet ne pose aucun
   * flag). On mémorise donc aussi le résultat du rescan par fid.
   *
   * Une clé d'état PAR fid est utilisée (pas une map globale) : plusieurs
   * opérations batch s'exécutent dans la même requête et `State::get()` y
   * renvoie une valeur en cache, ce qui écraserait une map lue puis réécrite.
   */
  protected function isVerified(int $fid): bool {
    return (bool) \Drupal::state()->get('media_album_av.video_verified.' . $fid, FALSE);
  }

  /**
   * Enregistre (ou efface) l'état « vérifié » d'un fid.
   */
  protected static function setVerified(int $fid, bool $verified): void {
    if ($verified) {
      \Drupal::state()->set('media_album_av.video_verified.' . $fid, TRUE);
    }
    else {
      \Drupal::state()->delete('media_album_av.video_verified.' . $fid);
    }
  }

  /**
   * Persists the last ffprobe diagnostic of a file (codec/faststart/readable).
   *
   * Read back by scanVideos() and by the Maintenance check report so both
   * show the video status without re-probing (downloading) on display.
   *
   * @param int $fid
   *   File ID.
   * @param array $probe
   *   Result of MediaSaver::probeVideo() (keys probe, video_codec,
   *   faststart, browser_readable).
   */
  protected static function storeVideoProbe(int $fid, array $probe): void {
    \Drupal::state()->set('media_album_av.video_probe.' . $fid, [
      'probe' => !empty($probe['probe']),
      'video_codec' => (string) ($probe['video_codec'] ?? ''),
      'faststart' => !empty($probe['faststart']),
      'browser_readable' => !empty($probe['browser_readable']),
      'checked_at' => \Drupal::time()->getRequestTime(),
    ]);
  }

  /**
   * Returns the last persisted ffprobe diagnostic of a file, if any.
   *
   * @param int $fid
   *   File ID.
   *
   * @return array|null
   *   ['probe' => bool, 'video_codec' => string, 'faststart' => bool,
   *   'browser_readable' => bool, 'checked_at' => int] or NULL.
   */
  public static function getVideoProbe(int $fid): ?array {
    $probe = \Drupal::state()->get('media_album_av.video_probe.' . $fid);
    return is_array($probe) ? $probe : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
  }

  /**
   * Remux faststart des vidéos sélectionnées (batch avec progression).
   */
  public function submitRemux(array &$form, FormStateInterface $form_state) {
    $this->startBatch($form_state, 'remux');
  }

  /**
   * Ré-encodage H.264/AAC des vidéos sélectionnées (batch avec progression).
   */
  public function submitTranscode(array &$form, FormStateInterface $form_state) {
    $this->startBatch($form_state, 'transcode');
  }

  /**
   * Suppression des fichiers + médias sélectionnés (batch avec progression).
   *
   * Supprime le média (mid lié) puis le fichier (fid + objet S3). Les
   * fichiers de 0 Mo ou de 1-2 Mo douteux peuvent ainsi être purgés après
   * visualisation.
   */
  public function submitDelete(array &$form, FormStateInterface $form_state) {
    $selected = array_filter((array) $form_state->getValue(['issues', 'videos'], []));
    if (empty($selected)) {
      $this->messenger()->addWarning($this->t('Sélectionnez au moins une vidéo dans la liste des anomalies.'));
      return;
    }
    $fids = array_keys($selected);
    $operations = [];
    foreach (array_values($fids) as $fid) {
      $operations[] = [
        [static::class, 'batchDeleteOne'],
        [(int) $fid],
      ];
    }
    $batch = [
      'title' => $this->t('Suppression des vidéos…'),
      'init_message' => $this->t('Démarrage…'),
      'progress_message' => $this->t('Traité @current sur @total.'),
      'error_message' => $this->t('Erreur pendant la suppression.'),
      'operations' => $operations,
      'finished' => [static::class, 'batchDeleteFinished'],
      'file' => str_replace(\Drupal::root() . '/', '', __FILE__),
    ];
    batch_set($batch);
    $batch_ref = &batch_get();
    $last = count($batch_ref['sets']) - 1;
    $batch_ref['sets'][$last]['results']['__total'] = count($fids);
  }

  /**
   * Opération batch suppression : supprime le média puis le fichier.
   */
  public static function batchDeleteOne(int $fid, array &$context): void {
    $file_storage = \Drupal::entityTypeManager()->getStorage('file');
    $media_storage = \Drupal::entityTypeManager()->getStorage('media');
    $file = $file_storage->load($fid);
    $label = $file ? $file->getFilename() . ' (fid ' . $fid . ')' : 'fid ' . $fid;
    $context['message'] = t('Suppression de @f…', ['@f' => $label]);
    // 1. Supprime le(s) média(s) référençant ce fichier.
    try {
      $mids = static::findMediaIdsByFile($fid);
      foreach ($media_storage->loadMultiple($mids) as $media) {
        $media->delete();
        $context['results']['medias'][] = $media->label() . ' (mid ' . $media->id() . ')';
      }
    }
    catch (\Throwable $e) {
      $context['results']['failed'][] = $label . ' : ' . $e->getMessage();
      $context['finished'] = 1;
      return;
    }
    // 2. Supprime le fichier (entité + objet S3 via le wrapper).
    if ($file) {
      try {
        $file->delete();
        $context['results']['files'][] = $label;
      }
      catch (\Throwable $e) {
        $context['results']['failed'][] = $label . ' : ' . $e->getMessage();
      }
    }
    else {
      $context['results']['skipped'][] = $fid;
    }
    $context['finished'] = 1;
  }

  /**
   * Fin du batch suppression.
   */
  public static function batchDeleteFinished(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(t('La suppression a été interrompue.'));
      return;
    }
    unset($results['__total']);
    $files = array_values(array_unique($results['files'] ?? []));
    $medias = array_values(array_unique($results['medias'] ?? []));
    $failed = $results['failed'] ?? [];
    if (!empty($files) || !empty($medias)) {
      $messenger->addStatus(t('@f fichier(s) et @m média(s) supprimé(s), liste mise à jour.', [
        '@f' => count($files),
        '@m' => count($medias),
      ]));
      foreach (array_slice($files, 0, 10) as $label) {
        $messenger->addStatus('• ' . $label);
      }
    }
    if (empty($files) && empty($failed)) {
      $messenger->addStatus(t('Rien à supprimer.'));
    }
    foreach (array_slice($failed, 0, 10) as $msg) {
      $messenger->addError($msg);
    }
  }

  /**
   * Rescan : re-vérifie les vidéos (batch, sans modification).
   *
   * Portée : toutes les vidéos, sauf si le formulaire est filtré sur un
   * album (?album=NID, ex. entrée depuis le menu d'un album) — dans ce
   * cas le scan est limité aux médias de cet album, dont la liste est
   * déjà connue. Met à jour le flag "vérifié" des médias conformes et
   * re-scanne la liste.
   */
  public function submitRescan(array &$form, FormStateInterface $form_state) {
    $storage = $this->entityTypeManager->getStorage('file');
    $fids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('filemime', static::videoMimeTypes(), 'IN')
      ->sort('fid')
      ->execute();

    // Album filter: carried by the hidden field (the POST does not keep
    // the ?album= query string), with the request query as fallback.
    $album_nid = (int) ($form_state->getValue('album_filter_nid') ?? 0);
    if ($album_nid <= 0) {
      $album_nid = (int) (\Drupal::request()->query->get('album') ?? 0);
    }
    if ($album_nid > 0) {
      $album_fids = $this->findFileIdsByAlbum($album_nid);
      $fids = array_values(array_intersect(array_map('intval', $fids), array_map('intval', array_keys($album_fids))));
    }

    if (empty($fids)) {
      $this->messenger()->addWarning($album_nid > 0
        ? $this->t('Aucune vidéo à vérifier dans cet album.')
        : $this->t('Aucune vidéo à vérifier.'));
      return;
    }
    $operations = [];
    foreach (array_values($fids) as $fid) {
      $operations[] = [
        [static::class, 'batchRescanOne'],
        [(int) $fid],
      ];
    }
    $batch = [
      'title' => $this->t('Re-vérification des vidéos…'),
      'init_message' => $this->t('Démarrage…'),
      'progress_message' => $this->t('Traité @current sur @total.'),
      'error_message' => $this->t('Erreur pendant la vérification.'),
      'operations' => $operations,
      'finished' => [static::class, 'batchRescanFinished'],
      'file' => str_replace(\Drupal::root() . '/', '', __FILE__),
    ];
    if ($album_nid > 0) {
      // Return to the album-filtered list after the batch.
      $batch['destination'] = \Drupal\Core\Url::fromRoute('media_album_av.videos', [], ['query' => ['album' => $album_nid]])->toString();
    }
    batch_set($batch);
    $batch_ref = &batch_get();
    $last = count($batch_ref['sets']) - 1;
    $batch_ref['sets'][$last]['results']['__total'] = count($fids);
  }

  /**
   * Opération batch rescan : vérifie un fid, pose le flag si conforme.
   */
  public static function batchRescanOne(int $fid, array &$context): void {
    // Fids déjà traités (anti-rejeu : si l'opération timeout et rejoue,
    // on ne re-télécharge pas).
    if (!isset($context['sandbox']['seen'])) {
      $context['sandbox']['seen'] = [];
    }
    if (isset($context['sandbox']['seen'][$fid])) {
      $context['finished'] = 1;
      return;
    }
    $saver = \Drupal::service('media_album_av_common.media_saver');
    $file_system = \Drupal::service('file_system');
    $storage = \Drupal::entityTypeManager()->getStorage('file');
    $file = $storage->load($fid);
    if (!$file) {
      $context['results']['skipped'][] = $fid;
      $context['finished'] = 1;
      return;
    }
    $label = $file->getFilename() . ' (fid ' . $fid . ')';
    $context['message'] = t('Vérification de @f…', ['@f' => $label]);
    $uri = $file->getFileUri();
    // Streaming : écrit l'échantillon au fur et à mesure (8 Mo max) au lieu
    // de tout charger en mémoire d'un coup. Le process batch ne bloque plus
    // pendant le téléchargement complet, et la mémoire reste stable même
    // avec des vidéos de 100+ Mo.
    $tmp = $file_system->getTempDirectory() . '/videorescan-' . $fid . '.mp4';
    $got = \Drupal\media_album_av_common\Service\MediaSaver::streamSample($uri, $tmp, 8 * 1024 * 1024);
    if ($got === FALSE || $got === 0) {
      static::storeVideoProbe($fid, [
        'probe' => FALSE,
        'video_codec' => '',
        'faststart' => FALSE,
        'browser_readable' => FALSE,
      ]);
      $context['results']['unreadable'][] = $label;
      $context['finished'] = 1;
      return;
    }
    $probe = $saver->probeVideo($tmp);
    try { $file_system->delete($tmp); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
    // Persist the diagnostic (codec/faststart/readable) so the Videos
    // list and the Maintenance report show the last known status
    // without re-downloading/probing every file on display.
    static::storeVideoProbe($fid, $probe);
    $ok = $probe['probe'] && $probe['browser_readable'] && $probe['faststart'];
    // Média éventuellement lié (peut être absent : fichier orphelin).
    $mid = NULL;
    try {
      $mids = array_slice(static::findMediaIdsByFile($fid), 0, 1);
      if ($mids) {
        $mid = (int) reset($mids);
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('media_album_av')->warning('Could not find media for verified file @fid: @error', [
        '@fid' => $fid,
        '@error' => $e->getMessage(),
      ]);
    }
    if ($ok) {
      static::setVerified($fid, TRUE);
      if ($mid !== NULL) {
        $saver->markVideoChecked($mid);
      }
      $context['results']['ok'][] = $label;
    }
    else {
      // Le fichier n'est plus conforme : on efface l'état « vérifié » pour
      // qu'il réapparaisse dans la liste des anomalies et reste corrigeable
      // (sinon un ancien flag=1 le masquait indéfiniment).
      static::setVerified($fid, FALSE);
      if ($mid !== NULL) {
        $saver->markVideoUnchecked($mid);
      }
      $context['results']['issues'][] = $label;
    }
    $context['sandbox']['seen'][$fid] = TRUE;
    $context['finished'] = 1;
  }

  /**
   * Fin du batch rescan.
   */
  public static function batchRescanFinished(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(t('La vérification a été interrompue.'));
      return;
    }
    unset($results['__total']);
    $ok = count($results['ok'] ?? []);
    $issues = $results['issues'] ?? [];
    $unreadable = count($results['unreadable'] ?? []);
    $skipped = count($results['skipped'] ?? []);
    $messenger->addStatus(t('Rescan terminé : @ok conforme(s), @n anomalie(s), @u illisible(s), @s ignorée(s). Liste mise à jour.', [
      '@ok' => $ok,
      '@n' => count($issues),
      '@u' => $unreadable,
      '@s' => $skipped,
    ]));
    foreach (array_slice($issues, 0, 10) as $label) {
      $messenger->addWarning('• ' . $label);
    }
  }

  /**
   * Démarre le batch de traitement des fids sélectionnés.
   */
  protected function startBatch(FormStateInterface $form_state, string $mode): void {
    // Les checkboxes sont dans le fieldset "Anomalies" (issues][videos).
    $selected = array_filter((array) $form_state->getValue(['issues', 'videos'], []));
    if (empty($selected)) {
      $this->messenger()->addWarning($this->t('Sélectionnez au moins une vidéo dans la liste des anomalies.'));
      return;
    }
    $fids = array_keys($selected);
    $file_storage = $this->entityTypeManager->getStorage('file');
    $operations = [];
    foreach ($fids as $fid) {
      // Repart d'un état propre : supprime un éventuel fichier temporaire
      // laissé par un run précédent.
      $file = $file_storage->load($fid);
      if ($file) {
        $tmp = static::tempPathFor((int) $fid, $file->getFileUri());
        try { $this->fileSystem->delete($tmp); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
        try { $this->fileSystem->delete($tmp . '.ok'); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
      }
      // 3 opérations par fichier pour une progression visible :
      // téléchargement (long, S3→local) puis traitement puis upload.
      $operations[] = [[static::class, 'batchDownloadOne'], [(int) $fid, $mode]];
      $operations[] = [[static::class, 'batchProcessOne'], [(int) $fid, $mode]];
      $operations[] = [[static::class, 'batchUploadOne'], [(int) $fid, $mode]];
    }
    $batch = [
      'title' => $mode === 'transcode'
        ? $this->t('Ré-encodage des vidéos…')
        : $this->t('Remux faststart des vidéos…'),
      'init_message' => $this->t('Démarrage…'),
      // Pas de progress_message générique : il compterait les opérations
      // (3 par fichier : download/process/upload → "3 sur 3" pour 1 fichier).
      // Le détail fichier par fichier est affiché via $context['message']
      // dans chaque opération (Téléchargement/Ré-encodage/Envoi de … (i/N)).
      'error_message' => $this->t('Erreur pendant le traitement.'),
      'operations' => $operations,
      'finished' => [static::class, 'batchFinished'],
      'file' => str_replace(\Drupal::root() . '/', '', __FILE__),
    ];
    batch_set($batch);
    // Total transmis à la 1re opération pour le calcul de progression.
    $batch_ref = &batch_get();
    $last = count($batch_ref['sets']) - 1;
    $batch_ref['sets'][$last]['results']['__total'] = count($fids);
  }

  /**
   * Opération 1/3 : téléchargement S3 → local (avec progression).
   *
   * Le téléchargement d'un fichier de 100 Mo via PHP prend du temps :
   * sans cette étape séparée, la barre reste figée sur "Démarrage" pendant
   * que ffmpeg semble déjà tourner (en réalité c'est le download).
   */
  public static function batchDownloadOne(int $fid, string $mode, array &$context): void {
    $storage = \Drupal::entityTypeManager()->getStorage('file');
    $file = $storage->load($fid);
    if (!$file) {
      $context['results']['skipped'][] = $fid;
      $context['finished'] = 1;
      return;
    }
    $uri = $file->getFileUri();
    $label = $file->getFilename() . ' (fid ' . $fid . ')';
    $context['message'] = t('Téléchargement de @f…', ['@f' => $label]);
    $tmp = self::tempPathFor($fid, $uri);
    // Streaming : écrit au fur et à mesure au lieu de tout charger en mémoire.
    // albumav:// : readRange() S3 par tranches de 32 Mo (pas de wrapper
    // 128 Mo). Autres schemes (public://, private://) : copie streamée via
    // le wrapper natif, qui sait les lire (readRange ne gère que albumav://).
    // Pour un transcode/remux il faut TOUT le fichier (pas juste 8 Mo).
    $size = (int) $file->getSize();
    // Reprise après timeout : le sandbox est vidé entre deux opérations, on
    // s'appuie donc sur le fichier temporaire déjà présent.
    $offset = 0;
    if (is_file($tmp)) {
      $existing = (int) filesize($tmp);
      if ($existing > 0 && $existing <= $size) {
        $offset = $existing;
      }
      else {
        try { \Drupal::service('file_system')->delete($tmp); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
      }
    }
    if ($offset >= $size) {
      $context['finished'] = 1;
      $context['message'] = t('Téléchargé : @f', ['@f' => $label]);
      return;
    }
    $out = @fopen($tmp, $offset > 0 ? 'ab' : 'wb');
    if (!$out) {
      $context['results']['failed'][] = $label . ' : tmp illisible';
      $context['finished'] = 1;
      return;
    }
    $ok = TRUE;
    $scheme = \Drupal::service('stream_wrapper_manager')->getScheme($uri);
    try {
      if ($scheme === 'albumav') {
        $gen = \Drupal::service('media_album_s3.presigned_url_generator');
        while ($offset < $size) {
          $end = min($offset + 32 * 1024 * 1024 - 1, $size - 1);
          $chunk = $gen->readRange($uri, $offset, $end);
          if ($chunk === FALSE || $chunk === '') {
            $ok = FALSE;
            break;
          }
          if (fwrite($out, $chunk) === FALSE) {
            $ok = FALSE;
            break;
          }
          unset($chunk);
          $offset = $end + 1;
          $context['message'] = t('Téléchargement de @f (@m Mo)…', ['@f' => $label, '@m' => (int) ($offset / 1048576)]);
        }
      }
      else {
        // Schemes natifs : lecture streamée via le wrapper (fopen/fread),
        // avec reprise à $offset après timeout.
        $in = @fopen($uri, 'rb');
        if (!$in) {
          $ok = FALSE;
        }
        else {
          try {
            if ($offset > 0 && fseek($in, $offset) !== 0) {
              $ok = FALSE;
            }
            else {
              while ($offset < $size && !feof($in)) {
                $chunk = fread($in, (int) min(4 * 1024 * 1024, $size - $offset));
                if ($chunk === FALSE || $chunk === '') {
                  break;
                }
                if (fwrite($out, $chunk) === FALSE) {
                  $ok = FALSE;
                  break;
                }
                $offset += strlen($chunk);
                $context['message'] = t('Téléchargement de @f (@m Mo)…', ['@f' => $label, '@m' => (int) ($offset / 1048576)]);
              }
              // Taille inconnue ou variable (size = 0) : on lit jusqu'à EOF.
              if ($size <= 0) {
                while (!feof($in)) {
                  $chunk = fread($in, 4 * 1024 * 1024);
                  if ($chunk === FALSE || $chunk === '') {
                    break;
                  }
                  if (fwrite($out, $chunk) === FALSE) {
                    $ok = FALSE;
                    break;
                  }
                  $offset += strlen($chunk);
                }
              }
            }
          }
          finally {
            fclose($in);
          }
        }
      }
    }
    finally {
      fclose($out);
    }
    if (!$ok) {
      try { \Drupal::service('file_system')->delete($tmp); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
      $context['results']['failed'][] = $label . ' : illisible';
      $context['finished'] = 1;
      return;
    }
    $context['finished'] = 1;
    $context['message'] = t('Téléchargé : @f', ['@f' => $label]);
  }

  /**
   * Opération 2/3 : remux ou transcodage ffmpeg sur le fichier local.
   */
  public static function batchProcessOne(int $fid, string $mode, array &$context): void {
    $storage = \Drupal::entityTypeManager()->getStorage('file');
    $file = $storage->load($fid);
    if (!$file) {
      $context['finished'] = 1;
      return;
    }
    $tmp = self::tempPathFor($fid, $file->getFileUri());
    if (!is_file($tmp)) {
      // Téléchargement échoué : déjà comptabilisé, on saute.
      $context['finished'] = 1;
      return;
    }
    $label = $file->getFilename() . ' (fid ' . $fid . ')';
    $context['message'] = $mode === 'transcode'
      ? t('Ré-encodage de @f…', ['@f' => $label])
      : t('Remux de @f…', ['@f' => $label]);
    /** @var \Drupal\media_album_av_common\Service\MediaSaver $saver */
    $saver = \Drupal::service('media_album_av_common.media_saver');
    $done = $mode === 'transcode'
      ? $saver->transcodeToBrowserMp4($tmp)
      : $saver->applyFaststart($tmp);
    if ($done) {
      // Le sandbox est vidé entre deux opérations : on transmet le résultat
      // à batchUploadOne via un fichier marqueur.
      @file_put_contents($tmp . '.ok', '1');
    }
    else {
      // Distinguer un vrai échec d'un no-op légitime :
      // - transcode : FALSE = échec (ex. décodeur source absent, cf. HEVC) ;
      // - remux : FALSE peut signifier « moov déjà en tête » (no-op). Échec
      //   seulement si le faststart est toujours manquant.
      $failed = $mode === 'transcode'
        || \Drupal\media_album_av_common\Service\MediaSaver::needsFaststart($tmp);
      if ($failed) {
        $context['results']['failed'][] = $label . ($mode === 'transcode'
          ? ' : ré-encodage échoué (codec source non décodable ou encodeur absent, voir logs)'
          : ' : remux faststart échoué (voir logs)');
        // Supprime le temporaire pour que batchUploadOne ne classe pas ce
        // fichier en « déjà conforme, sans effet ».
        try { \Drupal::service('file_system')->delete($tmp); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
      }
    }
    $context['finished'] = 1;
  }

  /**
   * Opération 3/3 : upload local → S3 + flag vérifié + nettoyage.
   */
  public static function batchUploadOne(int $fid, string $mode, array &$context): void {
    $storage = \Drupal::entityTypeManager()->getStorage('file');
    $file = $storage->load($fid);
    if (!$file) {
      $context['finished'] = 1;
      return;
    }
    $uri = $file->getFileUri();
    $tmp = self::tempPathFor($fid, $uri);
    $marker = $tmp . '.ok';
    $done = is_file($marker);
    $label = $file->getFilename() . ' (fid ' . $fid . ')';
    if (is_file($tmp) && $done) {
      $context['message'] = t('Envoi de @f…', ['@f' => $label]);
      $saver = \Drupal::service('media_album_av_common.media_saver');
      // BUG-4 : prober le fichier LOCAL avant d'écraser l'original. Si le
      // ré-encodage reste non conforme, l'objet S3 d'origine est préservé.
      $probe = $saver->probeVideo($tmp);
      if (!($probe['probe'] && $probe['browser_readable'] && $probe['faststart'])) {
        $context['results']['failed'][] = $label . ' : toujours non conforme après traitement';
      }
      else {
        try {
          if (!\Drupal::service('file_system')->copy($tmp, $uri, \Drupal\Core\File\FileExists::Replace)) {
            throw new \RuntimeException('Could not copy the fixed file over the original.');
          }
          $file->setSize(filesize($tmp));
          $file->save();
          // Fichier corrigé et conforme : mémorise l'état par fid (couvre
          // aussi les fichiers sans média) puis pose le flag sur le média lié.
          static::setVerified($fid, TRUE);
          static::storeVideoProbe($fid, $probe);
          try {
            $mids = array_slice(static::findMediaIdsByFile($fid), 0, 1);
            if ($mids) {
              $mid = (int) reset($mids);
              // Vignette régénérée depuis le fichier LOCAL déjà présent
              // (0 lecture S3) si elle était manquante ou générique.
              $saver->refreshVideoThumbnailFromLocal($mid, $tmp);
              $saver->markVideoChecked($mid);
            }
          }
          catch (\Throwable $e) {
            \Drupal::logger('media_album_av')->warning('Could not refresh thumbnail for media file @fid: @error', [
              '@fid' => $fid,
              '@error' => $e->getMessage(),
            ]);
          }
          $context['results']['fixed'][] = $label;
        }
        catch (\Throwable $e) {
          $context['results']['failed'][] = $label . ' : ' . $e->getMessage();
        }
      }
    }
    elseif (is_file($tmp)) {
      // Téléchargé mais traitement sans effet : rien à envoyer.
      $context['results']['noop'][] = $label;
    }
    if (is_file($tmp)) {
      try { \Drupal::service('file_system')->delete($tmp); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
    }
    if (is_file($marker)) {
      try { \Drupal::service('file_system')->delete($marker); } catch (\Exception $e) { /* Nettoyage best-effort. */ }
    }
    $context['finished'] = 1;
  }

  /**
   * Returns the deterministic local staging path for a file.
   *
   * The batch sandbox is reset after each operation, so the three steps
   * (download/process/upload) cannot share state through it. A deterministic
   * path lets each step find the file produced by the previous one.
   */
  protected static function tempPathFor(int $fid, string $uri): string {
    return \Drupal::service('file_system')->getTempDirectory() . '/videofix-' . $fid . '-' . basename($uri);
  }

  /**
   * Fin du batch : résumé des corrections + rescan (redirect).
   *
   * Redirige vers le formulaire (rebuild) pour que la liste soit
   * re-scannée : les fichiers corrigés basculent dans "Conformes".
   */
  public static function batchFinished(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(t('Le traitement a été interrompu.'));
      return;
    }
    unset($results['__total']);
    // Déduplique (le batch peut rejouer une opération après timeout) :
    // même fichier corrigé 2 fois = compté une seule fois.
    $fixed = array_values(array_unique($results['fixed'] ?? []));
    $noop = array_values(array_unique($results['noop'] ?? []));
    $failed = $results['failed'] ?? [];
    $skipped = count(array_unique($results['skipped'] ?? []));
    // Message clair : détail par fichier, pas de compteurs ambigus.
    if (!empty($fixed)) {
      $messenger->addStatus(t('@n vidéo(s) corrigée(s), liste mise à jour :', ['@n' => count($fixed)]));
      foreach (array_slice($fixed, 0, 10) as $label) {
        $messenger->addStatus('• ' . $label);
      }
      if (count($fixed) > 10) {
        $messenger->addStatus(t('… et @n autres.', ['@n' => count($fixed) - 10]));
      }
    }
    if (!empty($noop)) {
      $messenger->addWarning(t('@n vidéo(s) déjà conforme(s), sans effet :', ['@n' => count($noop)]));
      foreach (array_slice($noop, 0, 10) as $label) {
        $messenger->addWarning('• ' . $label);
      }
    }
    if ($skipped > 0) {
      $messenger->addWarning(t('@n fichier(s) introuvable(s), ignoré(s).', ['@n' => $skipped]));
    }
    if (empty($fixed) && empty($failed)) {
      $messenger->addStatus(t('Rien à corriger : toutes les vidéos sélectionnées sont déjà conformes.'));
    }
    foreach (array_slice($failed, 0, 10) as $msg) {
      $messenger->addError($msg);
    }
    if (count($failed) > 10) {
      $messenger->addError(t('… et @n autres échecs.', ['@n' => count($failed) - 10]));
    }
    // BUG-19 : le re-scan est garanti par #cache['max-age'] = 0 posé dans
    // buildForm(). On n'invalide plus tout le render cache du site.
  }

}
