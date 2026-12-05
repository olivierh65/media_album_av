<?php

declare(strict_types=1);

namespace Drupal\grouping_hierarchy_ui\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\grouping_hierarchy_ui\Service\ModalHelper;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Tableau de bord d'ordonnancement.
 *
 * Affiche un résumé des niveaux configurés et un bouton d'ouverture de la
 * modale d'ordonnancement. La modale est ouverte en AJAX via Drupal.ajax
 * (lien use-ajax + dialog).
 */
class DashboardController extends ControllerBase {

  public function __construct(
    protected ModalHelper $modalHelper,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('grouping_hierarchy_ui.modal_helper')
    );
  }

  /**
   * Page principale.
   */
  public function overview() {
    $data = $this->modalHelper->buildHierarchyData();

    $rows = [];
    foreach ($data['levels'] as $levelDef) {
      $terms = $levelDef['terms'] ?? [];
      $termLabels = [];
      $previewCount = 4;
      foreach ($terms as $t) {
        $termLabels[] = $t['label'];
        if (count($termLabels) >= $previewCount) {
          break;
        }
      }
      $extra = count($terms) > $previewCount ? ' (+' . (count($terms) - $previewCount) . ')' : '';

      $rows[] = [
        ['data' => ['#markup' => '<strong>Level ' . $levelDef['level'] . '</strong>']],
        $levelDef['field_id'],
        implode(', ', $levelDef['vocabularies']),
        count($terms),
        implode(', ', $termLabels) . $extra,
      ];
    }

    $table = [
      '#type' => 'table',
      '#header' => [
        $this->t('Level'),
        $this->t('Champ'),
        $this->t('Vocabulaires'),
        $this->t('Nb termes'),
        $this->t('Aperçu'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('Aucun niveau configuré. Rendez-vous sur la page <a href=":url">Paramètres</a>.', [
        ':url' => Url::fromRoute('grouping_hierarchy_ui.settings')->toString(),
      ]),
      '#sticky' => TRUE,
    ];

    $modalUrl = Url::fromRoute('grouping_hierarchy_ui.modal');
    $modalLink = [
      '#type' => 'link',
      '#title' => $this->t('Ouvrir la modale d\'ordonnancement'),
      '#url' => $modalUrl,
      '#attributes' => [
        'class' => ['button', 'button--primary', 'use-ajax'],
        'data-dialog-type' => 'modal',
        'data-dialog-options' => json_encode([
          'title' => (string) $this->t('Ordonner les niveaux et les termes'),
          'width' => '90%',
          'height' => '85%',
          'drupalAutoButtons' => FALSE,
        ]),
      ],
    ];

    $settingsLink = [
      '#type' => 'link',
      '#title' => $this->t('Configurer les niveaux'),
      '#url' => Url::fromRoute('grouping_hierarchy_ui.settings'),
      '#attributes' => ['class' => ['button']],
    ];

    return [
      '#attached' => [
        'library' => ['grouping_hierarchy_ui/grouping_hierarchy_ui.dashboard'],
      ],
      'header' => [
        '#prefix' => '<div class="grouping-dashboard-actions">',
        'open' => $modalLink,
        'cfg' => $settingsLink,
        '#suffix' => '</div>',
      ],
      'table' => $table,
      '#cache' => ['tags' => ['config:grouping_hierarchy_ui.settings']],
    ];
  }

}
