<?php

namespace Drupal\media_album_av\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\media_album_av\Service\MediaAlbumAvChecker;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Form to check and display media album references.
 *
 * This is the "Maintenance" tab: integrity checks (references, files,
 * storage configuration, videos) with, in the results, the repair of
 * broken references and links to correct unreadable videos.
 */
class MediaAlbumAvCheckForm extends FormBase {

  /**
   * The media album checker service.
   */
  protected MediaAlbumAvChecker $checker;

  /**
   * The integrity checker used by the embedded repair section.
   */
  protected ?\Drupal\media_album_av\Service\MediaAlbumAvIntegrityChecker $integrityChecker;

  public function __construct(MediaAlbumAvChecker $checker, ?\Drupal\media_album_av\Service\MediaAlbumAvIntegrityChecker $integrity_checker = NULL) {
    $this->checker = $checker;
    $this->integrityChecker = $integrity_checker;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('media_album_av.checker'),
      $container->get('media_album_av.integrity_checker')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'media_album_av_check_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    // Step 1: selection form (fast, no album loading).
    // BUG-16 : ne pas consommer le rapport dès le premier build. Il doit
    // survivre aux rebuilds (AJAX, erreur de validation) ; il n'est effacé
    // que lorsqu'un nouveau check est explicitement lancé (submitForm()).
    $stored = \Drupal::service('tempstore.private')->get('media_album_av')->get('check_results');
    if (is_array($stored) && !empty($stored['albums'])) {
      $form_state->set('media_album_av_check_results', $stored);
    }
    if (!$form_state->get('media_album_av_check_results')) {
      return $this->buildSelectionForm($form, $form_state);
    }

    // Step 2: display batch results.
    return $this->buildResultsForm($form, $form_state);
  }

  /**
   * Builds the check selection form.
   */
  protected function buildSelectionForm(array $form, FormStateInterface $form_state): array {
    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Select the checks to run. Each check runs in batch so large galleries stay responsive.') . '</p>',
    ];

    $form['checks'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Checks to run'),
      '#options' => [
        'references' => $this->t('Media references (broken links, missing media)'),
        'files' => $this->t('Source files (existence on storage)'),
        'storage_config' => $this->t('Album storage configuration (storage location, derivatives storage)'),
        'videos' => $this->t('Videos (not yet verified: may be unreadable in the browser — codec/faststart; correction is proposed in the results, via the Videos tool)'),
      ],
      '#default_value' => ['references', 'files', 'storage_config', 'videos'],
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Run checks'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * Builds the results display from batch results.
   */
  protected function buildResultsForm(array $form, FormStateInterface $form_state): array {
    $results = $form_state->get('media_album_av_check_results') ?? [];
    $albums = $results['albums'] ?? [];
    $selected = $results['selected'] ?? [];
    if (empty($albums)) {
      $form['status'] = [
        '#markup' => '<p><strong>ℹ️ ' . $this->t('No albums found.') . '</strong></p>',
      ];
      return $form;
    }

    $form['#attached']['library'][] = 'media_album_av/album_check';

    // Global counters and a flat anomaly list so broken links are visible
    // without opening every album.
    $totals = [
      'media' => 0,
      'missing_media' => 0,
      'no_file' => 0,
      'missing_files' => 0,
      'files_checked' => 0,
      'videos_unchecked' => 0,
      'videos_total' => 0,
      'videos_ok' => 0,
      'videos_probed_bad' => 0,
      'videos_unprobed' => 0,
    ];
    $anomalies = [];
    $video_rows = [];
    // Albums with reference/file anomalies: candidates for the repair
    // section below (same scope as MediaAlbumAvIntegrityChecker::repair()).
    $repairable = [];
    foreach ($albums as $nid => $album_data) {
      $album_label = $this->t('@title (NID @nid)', [
        '@title' => $album_data['title'],
        '@nid' => $nid,
      ]);

      foreach ($album_data['media'] as $media_info) {
        $totals['media']++;

        $media_name = Html::escape($media_info['media_name']);
        if ($media_info['media_path']) {
          $media_name = '<span class="media-album-av-tip" title="'
            . Html::escape((string) $this->t('Media path: @path', ['@path' => $media_info['media_path']]))
            . '">' . $media_name . '</span>';
        }

        if (!$media_info['media_exists']) {
          $totals['missing_media']++;
          $repairable[$nid] = $album_data['title'];
          $anomalies[] = [
            'album' => $album_label,
            'delta' => $media_info['delta'],
            'media_id' => $media_info['media_id'],
            'media_name' => ['data' => ['#markup' => '❌ ' . $media_name]],
            'problem' => $this->t('Broken reference (media missing)'),
            'file' => '-',
          ];
          continue;
        }

        if (empty($media_info['files'])) {
          $totals['no_file']++;
          $repairable[$nid] = $album_data['title'];
          $anomalies[] = [
            'album' => $album_label,
            'delta' => $media_info['delta'],
            'media_id' => $media_info['media_id'],
            'media_name' => ['data' => ['#markup' => '⚠️ ' . $media_name]],
            'problem' => $this->t('Media without file'),
            'file' => '-',
          ];
          continue;
        }

        foreach ($media_info['files'] as $file_info) {
          $totals['files_checked']++;
          if ($file_info['exists']) {
            continue;
          }
          $totals['missing_files']++;
          $repairable[$nid] = $album_data['title'];
          $file_markup = '<span class="media-album-av-tip" title="'
            . Html::escape((string) $this->t('File path: @uri', ['@uri' => $file_info['uri']]))
            . '">' . Html::escape($file_info['filename']) . '</span>';
          if (!empty($file_info['size'])) {
            $file_markup .= ' <small>(' . Html::escape($file_info['size']) . ')</small>';
          }
          $file_markup .= '<br><small class="media-album-av-path">'
            . Html::escape($file_info['uri']) . '</small>';
          $anomalies[] = [
            'album' => $album_label,
            'delta' => $media_info['delta'],
            'media_id' => $media_info['media_id'],
            'media_name' => ['data' => ['#markup' => '❌ ' . $media_name]],
            'problem' => $this->t('Missing file'),
            'file' => ['data' => ['#markup' => $file_markup]],
          ];
        }

        // Video check: status from the last persisted ffprobe diagnostic
        // (codec/faststart/browser readability, written by the Videos
        // tool rescan/corrections). Every video is listed in the Videos
        // section below; unverified or non-compliant ones also appear in
        // the anomalies with a correction link to the Videos tool.
        $video_info = $media_info['video'] ?? NULL;
        if (!empty($video_info['is_video'])) {
          $totals['videos_total']++;
          $probed = !empty($video_info['probed']);
          $probe_ok = $probed && !empty($video_info['readable']) && !empty($video_info['faststart']);
          if ($probe_ok) {
            $totals['videos_ok']++;
          }
          elseif ($probed) {
            $totals['videos_probed_bad']++;
          }
          else {
            $totals['videos_unprobed']++;
          }
          $videos_url = \Drupal\Core\Url::fromRoute('media_album_av.videos', [], ['query' => ['album' => $nid]])->toString();
          $fix_link = '<a href="' . Html::escape($videos_url) . '">' . $this->t('Videos tool (album @nid)', ['@nid' => $nid]) . '</a>';
          $mark = static fn($value) => $value === NULL ? '—' : ($value ? '✅' : '❌');
          $video_rows[] = [
            'album' => $album_data['title'],
            'media' => ['data' => ['#markup' => $media_name . ' <small>(mid ' . (int) $media_info['media_id'] . ')</small>']],
            // Cells containing HTML (fid in <small>, correction link) must
            // use #markup, otherwise the table escapes the tags literally.
            'file' => ['data' => ['#markup' => Html::escape($video_info['filename'] ?: '-') . (!empty($video_info['fid']) ? ' <small>(fid ' . (int) $video_info['fid'] . ')</small>' : '')]],
            'codec' => Html::escape($video_info['codec'] ?? '') ?: '—',
            'faststart' => $mark($video_info['faststart'] ?? NULL),
            'readable' => $mark($video_info['readable'] ?? NULL),
            'status' => ['data' => ['#markup' => $probe_ok
              ? '✅ ' . $this->t('Compliant')
              : ($probed
                ? '❌ ' . $this->t('To fix') . ' — ' . $fix_link
                : '⚠️ ' . $this->t('Not probed yet (rescan required)') . ' — ' . $fix_link)]],
          ];
          if (!$probe_ok) {
            $totals['videos_unchecked']++;
            $anomalies[] = [
              'album' => $album_label,
              'delta' => $media_info['delta'],
              'media_id' => $media_info['media_id'],
              'media_name' => ['data' => ['#markup' => '🎬 ' . $media_name]],
              'problem' => $probed
                ? $this->t('Video not readable / not faststart (codec: @codec)', ['@codec' => $video_info['codec'] ?: '—'])
                : $this->t('Video not verified (possibly unreadable)'),
              'file' => ['data' => ['#markup' => Html::escape($video_info['filename'] ?: $media_info['media_name']) . '<br>' . $fix_link]],
            ];
          }
        }
      }
    }

    $has_issues = $totals['missing_media'] || $totals['no_file'] || $totals['missing_files'] || $totals['videos_unchecked'];
    $summary = '<p class="media-album-av-summary' . ($has_issues ? ' has-issues' : '') . '">'
      . $this->t('@albums albums, @media media, @broken broken media references, @nofile media without files, @missing missing files.', [
        '@albums' => count($albums),
        '@media' => $totals['media'],
        '@broken' => $totals['missing_media'],
        '@nofile' => $totals['no_file'],
        '@missing' => $totals['missing_files'],
      ])
      . '</p>';
    if (in_array('videos', $selected, TRUE)) {
      $summary .= '<p class="media-album-av-summary' . ($totals['videos_unchecked'] ? ' has-issues' : '') . '">'
        . $this->t('@count video(s) to fix or not verified yet (see Videos section below).', ['@count' => $totals['videos_unchecked']])
        . '</p>';
    }

    // Album storage configuration check (Option C prerequisites).
    $storage_issues = $this->collectStorageConfigIssues(array_keys($albums));
    if (!empty($storage_issues)) {
      $has_issues = TRUE;
      $summary .= '<p class="media-album-av-summary has-issues">'
        . $this->t('@count album(s) with missing storage configuration (see Storage configuration section).', [
          '@count' => count($storage_issues),
        ])
        . '</p>';
    }

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Anomalies are grouped in the section below. Broken references can be repaired from the Repair section; videos are detailed in the Videos section (codec, faststart, readability) with corrections via the Videos tool. The full list of media album references is available further down; hover a name to see its full path.') . '</p>' . $summary,
    ];

    // Verified-points summary: every selected check with its counts, so
    // the report shows what was actually verified — not only anomalies.
    $verified_rows = [];
    if (in_array('references', $selected, TRUE)) {
      $verified_rows[] = [
        $totals['missing_media'] ? '⚠️' : '✅',
        $this->t('Media references'),
        $totals['media'],
        $totals['media'] - $totals['missing_media'],
        $totals['missing_media'],
      ];
    }
    if (in_array('files', $selected, TRUE)) {
      $verified_rows[] = [
        ($totals['missing_files'] || $totals['no_file']) ? '⚠️' : '✅',
        $this->t('Source files'),
        $totals['files_checked'],
        $totals['files_checked'] - $totals['missing_files'],
        $totals['missing_files'] + $totals['no_file'],
      ];
    }
    if (in_array('storage_config', $selected, TRUE)) {
      $verified_rows[] = [
        $storage_issues ? '⚠️' : '✅',
        $this->t('Storage configuration'),
        count($albums),
        count($albums) - count($storage_issues),
        count($storage_issues),
      ];
    }
    if (in_array('videos', $selected, TRUE)) {
      $verified_rows[] = [
        $totals['videos_unchecked'] ? '⚠️' : '✅',
        $this->t('Videos (codec / faststart / readability)'),
        $totals['videos_total'],
        $totals['videos_ok'],
        $totals['videos_total'] - $totals['videos_ok'],
      ];
    }
    if ($verified_rows !== []) {
      $form['verified_points'] = [
        '#type' => 'details',
        '#title' => $this->t('Verified points (@count)', ['@count' => count($verified_rows)]),
        '#open' => TRUE,
        '#attributes' => ['class' => ['media-album-av-verified-points']],
      ];
      $form['verified_points']['table'] = [
        '#type' => 'table',
        '#header' => [
          'status' => '',
          'point' => $this->t('Checked point'),
          'checked' => $this->t('Checked'),
          'compliant' => $this->t('Compliant'),
          'anomalies' => $this->t('Anomalies'),
        ],
        '#rows' => $verified_rows,
        '#attributes' => ['class' => ['media-album-av-check-table', 'media-album-av-verified-points-table']],
      ];
    }

    $anomaly_count = count($anomalies);
    $form['anomalies'] = [
      '#type' => 'details',
      '#title' => $this->t('Anomalies (@count)', ['@count' => $anomaly_count]),
      '#open' => TRUE,
      '#attributes' => [
        'class' => array_merge(
          ['media-album-av-anomalies'],
          $anomaly_count ? ['has-issues'] : []
        ),
      ],
    ];
    if ($anomaly_count) {
      $form['anomalies']['table'] = [
        '#type' => 'table',
        '#header' => [
          'album' => $this->t('Album'),
          'delta' => $this->t('Delta'),
          'media_id' => $this->t('Media ID'),
          'media_name' => $this->t('Media Name'),
          'problem' => $this->t('Problem'),
          'file' => $this->t('File'),
        ],
        '#rows' => $anomalies,
        '#attributes' => [
          'class' => ['media-album-av-check-table', 'media-album-av-anomalies-table'],
        ],
      ];
    }
    else {
      $form['anomalies']['status'] = [
        '#markup' => '<p class="media-album-av-summary"><strong>✅ '
        . $this->t('No anomaly detected.') . '</strong></p>',
      ];
    }

    // Videos section: every checked video with its last known diagnostic
    // (codec, faststart, browser readability from the Videos tool rescan).
    if (in_array('videos', $selected, TRUE) && $video_rows !== []) {
      $form['videos'] = [
        '#type' => 'details',
        '#title' => $this->t('Videos (@total: @ok compliant, @bad to fix, @unprobed not probed yet)', [
          '@total' => $totals['videos_total'],
          '@ok' => $totals['videos_ok'],
          '@bad' => $totals['videos_probed_bad'],
          '@unprobed' => $totals['videos_unprobed'],
        ]),
        '#open' => $totals['videos_unchecked'] > 0,
        '#attributes' => [
          'class' => array_merge(
            ['media-album-av-videos'],
            $totals['videos_unchecked'] ? ['has-issues'] : []
          ),
        ],
      ];
      $form['videos']['table'] = [
        '#type' => 'table',
        '#header' => [
          'album' => $this->t('Album'),
          'media' => $this->t('Media'),
          'file' => $this->t('File'),
          'codec' => $this->t('Codec'),
          'faststart' => $this->t('Faststart'),
          'readable' => $this->t('Browser readable'),
          'status' => $this->t('Status'),
        ],
        '#rows' => $video_rows,
        '#attributes' => ['class' => ['media-album-av-check-table', 'media-album-av-videos-table']],
      ];
      $form['videos']['help'] = [
        '#markup' => '<p>' . $this->t('Codec/faststart/readability come from the last Videos tool rescan (ffprobe) or correction. Videos never probed show “—”: run “Rescan all” in the Videos tool to establish their status, then remux/transcode the ones to fix.') . '</p>',
      ];
    }

    // Repair section (formerly the separate "Repair" tab): remove broken
    // references (and optionally media with missing files) from the
    // albums flagged above. Only album references are removed; media
    // entities themselves are kept (same semantics as the Repair form).
    if (!empty($repairable)) {
      $form['repair'] = [
        '#type' => 'details',
        '#title' => $this->t('Repair album references (@count album(s))', ['@count' => count($repairable)]),
        '#open' => TRUE,
        '#attributes' => ['class' => ['media-album-av-repair']],
      ];
      $repair_options = [];
      foreach ($repairable as $repair_nid => $repair_title) {
        $repair_options[$repair_nid] = $this->t('@title (NID @nid)', ['@title' => $repair_title, '@nid' => $repair_nid]);
      }
      $form['repair']['albums'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Albums to repair'),
        '#options' => $repair_options,
        '#default_value' => array_keys($repair_options),
        '#parents' => ['repair_albums'],
      ];
      $form['repair']['remove_missing_files'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Also remove media whose file is missing'),
        '#default_value' => FALSE,
        '#description' => $this->t('Only references are removed from the album; the media entities themselves are kept. Leave unchecked to only remove broken media references.'),
        '#parents' => ['repair_remove_missing_files'],
        '#return_value' => TRUE,
      ];
      $form['repair']['submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Repair selected albums'),
        '#button_type' => 'primary',
        '#submit' => [[$this, 'submitRepair']],
        '#limit_validation_errors' => [],
      ];
    }

    $form['storage_config'] = [
      '#type' => 'details',
      '#title' => $this->t('Storage configuration (@count)', ['@count' => count($storage_issues)]),
      '#open' => !empty($storage_issues),
      '#attributes' => [
        'class' => array_merge(
          ['media-album-av-storage-config'],
          !empty($storage_issues) ? ['has-issues'] : []
        ),
      ],
    ];
    if (!empty($storage_issues)) {
      $form['storage_config']['table'] = [
        '#type' => 'table',
        '#header' => [
          'album' => $this->t('Album'),
          'nid' => $this->t('NID'),
          'missing' => $this->t('Missing fields'),
        ],
        '#rows' => array_map(fn (array $row) => [
          'album' => $row['title'],
          'nid' => $row['nid'],
          'missing' => implode(', ', $row['missing']),
        ], $storage_issues),
        '#attributes' => [
          'class' => ['media-album-av-check-table', 'media-album-av-storage-table'],
        ],
      ];
      $form['storage_config']['help'] = [
        '#markup' => '<p>' . $this->t('These albums were created before the storage fields existed or outside the creation form. Edit each album to set Media storage location and Derivatives storage.') . '</p>',
      ];
    }
    else {
      $form['storage_config']['status'] = [
        '#markup' => '<p class="media-album-av-summary"><strong>✅ '
        . $this->t('All albums have their storage configuration.') . '</strong></p>',
      ];
    }

    foreach ($albums as $nid => $album_data) {
      $form["album_$nid"] = [
        '#type' => 'details',
        '#title' => $this->t(
          '@title (NID: @nid) - @count media',
          [
            '@title' => $album_data['title'],
            '@nid' => $nid,
            '@count' => $album_data['media_count'],
          ]
        ),
        '#open' => FALSE,
      ];

      $rows = [];
      foreach ($album_data['media'] as $media_info) {
        $status_icon = $media_info['media_exists'] ? '✅' : '❌';
        if (!$media_info['media_exists']) {
          $media_status_icon = '❌';
        }
        elseif ($media_info['media_status'] === 'Published') {
          $media_status_icon = '✅';
        }
        else {
          $media_status_icon = '⚠️';
        }

        $media_path = $media_info['media_path'] ?: '-';
        $source_uris = [];
        $files_list = '';
        if (!empty($media_info['files'])) {
          $files_list = '<ul>';
          foreach ($media_info['files'] as $file_info) {
            $file_status_icon = $file_info['exists'] ? '✅' : '❌';
            $file_perm_icon = $file_info['status'] === 'Permanent' ? '✅' : '⚠️';
            $uri = $file_info['uri'] ?? '';
            $source_uris[] = $uri;
            $files_list .= '<li>'
              . $file_perm_icon . ' '
              . '<span class="media-album-av-tip" title="' . Html::escape($uri) . '">'
              . Html::escape($file_info['filename']) . '</span>'
              . ' (FID: ' . $file_info['fid'] . ', '
              . $file_perm_icon . ' ' . Html::escape($file_info['status'])
              . ', ' . $file_status_icon . ' ' . Html::escape($file_info['size']) . ')'
              . '<br><small class="media-album-av-path">' . Html::escape($uri) . '</small>'
              . '</li>';
          }
          $files_list .= '</ul>';
        }
        else {
          $files_list = '<p><em>' . $this->t('No files') . '</em></p>';
        }

        // Tooltip content: media label, canonical path and source file URIs.
        $tooltip = [
          $this->t('Media: @name', ['@name' => $media_info['media_name']]),
          $this->t('Media path: @path', ['@path' => $media_path]),
        ];
        foreach ($source_uris as $source_uri) {
          $tooltip[] = $this->t('File path: @uri', ['@uri' => $source_uri]);
        }

        $rows[] = [
          'delta' => $media_info['delta'],
          'media_id' => $media_info['media_id'],
          'media_name' => [
            'data' => [
              '#markup' => $status_icon . ' <span class="media-album-av-tip" title="' . implode("\n", $tooltip) . '">'
              . Html::escape($media_info['media_name']) . '</span>',
            ],
          ],
          'media_path' => [
            'data' => [
              '#markup' => '<small class="media-album-av-path">' . Html::escape($media_path) . '</small>',
            ],
          ],
          'media_status' => $media_status_icon . ' ' . $media_info['media_status'],
          'files' => ['data' => ['#markup' => $files_list]],
        ];
      }

      $form["album_$nid"]['table'] = [
        '#type' => 'table',
        '#header' => [
          'delta' => $this->t('Delta'),
          'media_id' => $this->t('Media ID'),
          'media_name' => $this->t('Media Name'),
          'media_path' => $this->t('Media path'),
          'media_status' => $this->t('Status'),
          'files' => $this->t('Files'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('No media found.'),
        '#attributes' => ['class' => ['media-album-av-check-table']],
      ];
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['refresh'] = [
      '#type' => 'submit',
      '#value' => $this->t('Refresh'),
    ];

    return $form;
  }

  /**
   * Submits the repair section of the results (Maintenance tab).
   *
   * Same semantics as MediaAlbumAvRepairForm: references to missing
   * media are always removed; media with missing files only when the
   * corresponding checkbox is ticked. Media entities are kept.
   */
  public function submitRepair(array &$form, FormStateInterface $form_state): void {
    $checker = $this->integrityChecker
      ?? \Drupal::service('media_album_av.integrity_checker');
    $selected = array_values(array_filter(array_map('intval', (array) $form_state->getValue('repair_albums', []))));
    $remove_missing = (bool) $form_state->getValue('repair_remove_missing_files');
    if ($selected === []) {
      $this->messenger()->addWarning($this->t('Select at least one album to repair.'));
      return;
    }
    $stats = $checker->repair($selected, $remove_missing);
    $this->messenger()->addStatus(
      $this->t('Removed @total reference(s) in @albums album(s): @broken broken reference(s), @missing reference(s) to media with missing file(s).', [
        '@total' => $stats['total'],
        '@albums' => $stats['albums'],
        '@broken' => $stats['broken'],
        '@missing' => $stats['missing'],
      ])
    );
    \Drupal::logger('media_album_av')->warning(
      'Repaired album references (Maintenance): total=@total broken=@broken missing=@missing albums=@albums',
      [
        '@total' => $stats['total'],
        '@broken' => $stats['broken'],
        '@missing' => $stats['missing'],
        '@albums' => $stats['albums'],
      ]
    );
    // The displayed report is now stale: drop it and go back to the
    // selection step so a fresh check can be run.
    \Drupal::service('tempstore.private')->get('media_album_av')->delete('check_results');
    $form_state->set('media_album_av_check_results', NULL);
    $form_state->setRebuild(TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $selected = array_filter($form_state->getValue('checks') ?? []);
    if (empty($selected)) {
      // Bouton « Refresh » du rapport : effacer l'ancien rapport et revenir
      // au formulaire de sélection.
      \Drupal::service('tempstore.private')->get('media_album_av')->delete('check_results');
      $form_state->set('media_album_av_check_results', NULL);
      $form_state->setRebuild(TRUE);
      return;
    }

    // Nouveau check : purger tout rapport précédent (et éviter qu'un batch
    // interrompu ne réaffiche des résultats périmés).
    \Drupal::service('tempstore.private')->get('media_album_av')->delete('check_results');
    $form_state->set('media_album_av_check_results', NULL);

    $batch = (new \Drupal\Core\Batch\BatchBuilder())
      ->setTitle($this->t('Checking albums'))
      ->setInitMessage($this->t('Starting checks...'))
      ->setProgressMessage($this->t('Processed @current out of @total.'))
      ->setErrorMessage($this->t('An error occurred.'))
      ->setFinishCallback([$this, 'batchFinished']);
    $batch->addOperation([$this, 'collectAlbumsBatch'], [array_keys($selected)]);
    $batch->addOperation([$this, 'checkAlbumsBatch'], [array_keys($selected)]);
    $batch->addOperation([$this, 'finishCheckBatch'], [array_keys($selected)]);
    $batch_array = $batch->toArray();
    // Stay on the check form so the report is displayed (default batch
    // behavior would return to the previous page, e.g. the dashboard).
    $batch_array['destination'] = \Drupal\Core\Url::fromRoute('media_album_av.check_albums')->toString();
    batch_set($batch_array);
  }

  /**
   * Batch operation: collect album IDs.
   */
  public function collectAlbumsBatch(array $selected, array &$context): void {
    if (empty($context['sandbox'])) {
      $nids = \Drupal::entityQuery('node')
        ->condition('type', 'media_album_av')
        ->accessCheck(FALSE)
        ->execute();
      $context['sandbox']['nids'] = array_values($nids);
      $context['sandbox']['max'] = 1;
      $context['sandbox']['progress'] = 0;
    }
    $context['results']['nids'] = $context['sandbox']['nids'];
    $context['results']['selected'] = $selected;
    $context['sandbox']['progress'] = 1;
    $context['finished'] = 1;
  }

  /**
   * Batch operation: run selected checks album by album.
   *
   * NOTE: $context['sandbox'] is wiped between batch OPERATIONS, so partial
   * results must accumulate in $context['results'] (which persists).
   */
  public function checkAlbumsBatch(array $selected, array &$context): void {
    $nids = $context['results']['nids'] ?? [];
    if (empty($context['sandbox'])) {
      $context['sandbox']['progress'] = 0;
      $context['sandbox']['max'] = count($nids);
    }
    if (!isset($context['results']['albums'])) {
      $context['results']['albums'] = [];
    }

    $limit = 5;
    $start = $context['sandbox']['progress'];
    $end = min($start + $limit, count($nids));
    $slice = array_slice($nids, $start, $limit);

    foreach ($slice as $nid) {
      $album_data = $this->checker->getAlbumDetails((int) $nid, $selected);
      if ($album_data) {
        $context['results']['albums'][$nid] = $album_data;
      }
    }

    $context['sandbox']['progress'] = $end;
    $context['finished'] = $end >= count($nids) ? 1 : $end / max(1, count($nids));
  }

  /**
   * Batch operation: finalize results.
   */
  public function finishCheckBatch(array $selected, array &$context): void {
    $context['results']['selected'] = $selected;
    if (!isset($context['results']['albums'])) {
      $context['results']['albums'] = [];
    }
    $context['finished'] = 1;
  }

  /**
   * Batch finished callback: redisplay the form with results.
   */
  public function batchFinished(bool $success, array $results, array $operations): void {
    if (!$success) {
      \Drupal::messenger()->addError($this->t('Album checks failed.'));
      return;
    }
    // Store results in tempstore so the rebuilt form can display them.
    \Drupal::service('tempstore.private')->get('media_album_av')->set('check_results', $results);
    // Stay on the check form to display the report (do NOT redirect to
    // the dashboard: the batch API redirects to the form route by default
    // when no redirect is set here).
  }

  /**
   * Collects albums with missing storage configuration.
   *
   * @param int[] $nids
   *   Album node IDs to check.
   *
   * @return array
   *   Array of ['nid' => ..., 'title' => ..., 'missing' => [...]] entries.
   */
  protected function collectStorageConfigIssues(array $nids): array {
    $issues = [];
    if (empty($nids)) {
      return $issues;
    }

    /** @var \Drupal\media_album_av\Service\AlbumConfigService $config */
    $config = \Drupal::service('media_album_av.album_config');
    $storage_field = $config->getStorageField();
    $thumbnail_field = $config->getThumbnailStorageField();

    $nodes = \Drupal::entityTypeManager()->getStorage('node')->loadMultiple($nids);
    foreach ($nodes as $node) {
      $missing = [];
      if (!$node->hasField($storage_field) || $node->get($storage_field)->isEmpty()) {
        $missing[] = $storage_field;
      }
      if (!$node->hasField($thumbnail_field) || $node->get($thumbnail_field)->isEmpty()) {
        $missing[] = $thumbnail_field;
      }
      if (!empty($missing)) {
        $issues[] = [
          'nid' => (int) $node->id(),
          'title' => $node->label(),
          'missing' => $missing,
        ];
      }
    }

    return $issues;
  }

}
