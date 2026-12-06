<?php

namespace Drupal\media_album_av\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\media_album_av\Service\MediaAlbumAvChecker;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Form to check and display media album references.
 */
class MediaAlbumAvCheckForm extends FormBase {

  /**
   * The media album checker service.
   */
  protected MediaAlbumAvChecker $checker;

  public function __construct(MediaAlbumAvChecker $checker) {
    $this->checker = $checker;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('media_album_av.checker')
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
    $albums = $this->checker->getAlbumsDetails();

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
    ];
    $anomalies = [];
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
          if ($file_info['exists']) {
            continue;
          }
          $totals['missing_files']++;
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
      }
    }

    $has_issues = $totals['missing_media'] || $totals['no_file'] || $totals['missing_files'];
    $summary = '<p class="media-album-av-summary' . ($has_issues ? ' has-issues' : '') . '">'
      . $this->t('@albums albums, @media media, @broken broken media references, @nofile media without files, @missing missing files.', [
        '@albums' => count($albums),
        '@media' => $totals['media'],
        '@broken' => $totals['missing_media'],
        '@nofile' => $totals['no_file'],
        '@missing' => $totals['missing_files'],
      ])
      . '</p>';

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
      '#markup' => '<p>' . $this->t('Anomalies are grouped in the section below. The full list of media album references is available further down; hover a name to see its full path.') . '</p>' . $summary,
    ];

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
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $form_state->setRebuild(TRUE);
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
