<?php

namespace Drupal\media_album_av\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\media_album_av\Service\MediaAlbumAvDerivativesMaintenance;
use Drupal\media_album_av\Service\MediaAlbumAvIntegrityChecker;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Integrity check / repair form.
 */
class MediaAlbumAvRepairForm extends FormBase {

  protected MediaAlbumAvIntegrityChecker $checker;
  protected MediaAlbumAvDerivativesMaintenance $derivativesMaintenance;

  public function __construct(MediaAlbumAvIntegrityChecker $checker, MediaAlbumAvDerivativesMaintenance $derivatives_maintenance) {
    $this->checker = $checker;
    $this->derivativesMaintenance = $derivatives_maintenance;
  }

  /**
   *
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('media_album_av.integrity_checker'),
      $container->get('media_album_av.derivatives_maintenance')
    );
  }

  /**
   *
   */
  public function getFormId() {
    return 'media_album_av_repair_form';
  }

  /**
   *
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $issues = $this->checker->check();

    $form['#attached']['library'][] = 'media_album_av/album_check';

    if (!$issues) {
      $form['status'] = [
        '#markup' => '<p class="media-album-av-summary"><strong>✅ Aucun problème détecté.</strong></p>',
      ];
    }
    else {
      $problem_labels = [
        'broken_reference' => $this->t('Broken reference (media missing)'),
        'no_file' => $this->t('Media without file'),
        'missing_file' => $this->t('Missing file'),
      ];

      $options = [];
      $rows = [];
      $totals = [
        'broken' => 0,
        'no_file' => 0,
        'missing_files' => 0,
      ];

      $date_formatter = \Drupal::service('date.formatter');

      foreach ($issues as $nid => $data) {
        $broken_count = count($data['broken']);
        $no_file_count = count($data['no_file']);
        $missing_count = count($data['missing_files']);

        $totals['broken'] += $broken_count;
        $totals['no_file'] += $no_file_count;
        $totals['missing_files'] += $missing_count;

        $options[$nid] = $this->t('@title (NID @nid) – @broken broken reference(s), @nofile media without file, @missing media with missing file(s)', [
          '@title' => $data['title'],
          '@nid' => $nid,
          '@broken' => $broken_count,
          '@nofile' => $no_file_count,
          '@missing' => $missing_count,
        ]);

        foreach ($data['items'] as $item) {
          $changed = $item['changed'] ? $date_formatter->format($item['changed'], 'short') : $this->t('N/A');
          $file_cell = '';
          if ($item['file_name'] || $item['file_uri']) {
            $tip = $this->t('File path: @uri', ['@uri' => $item['file_uri']]);
            $file_cell = '<span class="media-album-av-tip" title="' . $tip . '">'
              . Html::escape($item['file_name']) . '</span>';
            if ($item['file_size']) {
              $file_cell .= ' <small>(' . Html::escape($item['file_size']) . ')</small>';
            }
            $file_cell .= '<br><small class="media-album-av-path">' . Html::escape($item['file_uri']) . '</small>';
          }

          $media_name = $item['media_name'];
          if ($item['media_path']) {
            $tip = $this->t('Media path: @path', ['@path' => $item['media_path']]);
            $media_name = '<span class="media-album-av-tip" title="' . $tip . '">'
              . Html::escape($item['media_name']) . '</span>';
          }
          else {
            $media_name = Html::escape($item['media_name']);
          }

          $rows[] = [
            'album' => $data['title'],
            'media_id' => $item['media_id'],
            'media_name' => [
              'data' => ['#markup' => $media_name],
            ],
            'media_path' => [
              'data' => ['#markup' => '<small class="media-album-av-path">' . Html::escape($item['media_path'] ?: '-') . '</small>'],
            ],
            'problem' => $problem_labels[$item['problem']] ?? $item['problem'],
            'file' => [
              'data' => ['#markup' => $file_cell ?: '-'],
            ],
            'changed' => $changed,
          ];
        }
      }

      $form['summary'] = [
        '#markup' => '<p class="media-album-av-summary has-issues">'
          . $this->t('@albums album(s) with issues, @broken broken reference(s), @nofile media without file, @missing media with missing file(s).', [
            '@albums' => count($issues),
            '@broken' => $totals['broken'],
            '@nofile' => $totals['no_file'],
            '@missing' => $totals['missing_files'],
          ])
          . '</p>',
      ];

      $form['albums'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Albums to repair'),
        '#options' => $options,
        '#default_value' => array_keys($options),
      ];

      $form['remove_missing_files'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Also remove media whose file is missing'),
        '#default_value' => FALSE,
        '#description' => $this->t('Only references are removed from the album; the media entities themselves are kept. Leave unchecked to only remove broken media references.'),
      ];

      $form['broken_media'] = [
        '#type' => 'details',
        '#title' => $this->t('Detailed list of issues'),
        '#open' => TRUE,
      ];

      $form['broken_media']['table'] = [
        '#type' => 'table',
        '#header' => [
          'album' => $this->t('Album'),
          'media_id' => $this->t('Media ID'),
          'media_name' => $this->t('Media Name'),
          'media_path' => $this->t('Media path'),
          'problem' => $this->t('Problem'),
          'file' => $this->t('File'),
          'changed' => $this->t('Last Modified'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('No issue found.'),
        '#attributes' => ['class' => ['media-album-av-check-table']],
      ];
    }

    $form['derivatives'] = [
      '#type' => 'details',
      '#title' => $this->t('Image derivatives maintenance'),
      '#open' => TRUE,
    ];

    $form['derivatives']['force_regenerate'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Force regenerate existing derivatives'),
      '#default_value' => FALSE,
      '#description' => $this->t('If checked, existing derivatives are flushed before regeneration.'),
    ];

    $form['actions'] = ['#type' => 'actions'];

    if ($issues) {
      $form['actions']['repair'] = [
        '#type' => 'submit',
        '#value' => $this->t('Repair selected albums'),
        '#button_type' => 'primary',
      ];
    }

    $form['actions']['regenerate_derivatives'] = [
      '#type' => 'submit',
      '#value' => $this->t('Generate image derivatives'),
      '#submit' => ['::regenerateDerivativesSubmit'],
      '#limit_validation_errors' => [],
      '#button_type' => $issues ? 'secondary' : 'primary',
    ];

    $form['actions']['cancel'] = [
      '#type' => 'submit',
      '#value' => $this->t('Cancel'),
      '#submit' => ['::cancel'],
    ];

    return $form;
  }

  /**
   *
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $selected = array_filter($form_state->getValue('albums'));
    $remove_missing = (bool) $form_state->getValue('remove_missing_files');
    $stats = $this->checker->repair($selected, $remove_missing);

    $this->messenger()->addStatus(
      $this->t('Removed @total reference(s) in @albums album(s): @broken broken reference(s), @missing reference(s) to media with missing file(s).', [
        '@total' => $stats['total'],
        '@albums' => $stats['albums'],
        '@broken' => $stats['broken'],
        '@missing' => $stats['missing'],
      ])
    );

    \Drupal::logger('media_album_av')->warning(
      'Repaired album references: total=@total broken=@broken missing=@missing albums=@albums',
      [
        '@total' => $stats['total'],
        '@broken' => $stats['broken'],
        '@missing' => $stats['missing'],
        '@albums' => $stats['albums'],
      ]
    );

    $form_state->setRedirect('<current>');
  }

  /**
   * Submit callback for derivatives generation maintenance.
   */
  public function regenerateDerivativesSubmit(array &$form, FormStateInterface $form_state) {
    $force = (bool) $form_state->getValue('force_regenerate');
    $stats = $this->derivativesMaintenance->regenerateAll($force);

    $this->messenger()->addStatus($this->t(
      'Derivatives maintenance done. Albums: @albums, medias: @medias, images: @images, styles: @styles, generated: @generated, errors: @errors.',
      [
        '@albums' => $stats['albums_scanned'],
        '@medias' => $stats['medias_scanned'],
        '@images' => $stats['images_processed'],
        '@styles' => $stats['styles_count'],
        '@generated' => $stats['derivatives_generated'],
        '@errors' => $stats['errors'],
      ]
    ));

    $form_state->setRedirect('<current>');
  }

  /**
   *
   */
  public function cancel(array &$form, FormStateInterface $form_state) {
    $this->messenger()->addWarning($this->t('Repair cancelled.'));
    $form_state->setRedirect('<front>');
  }

}
