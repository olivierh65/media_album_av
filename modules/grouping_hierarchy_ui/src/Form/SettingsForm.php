<?php

declare(strict_types=1);

namespace Drupal\grouping_hierarchy_ui\Form;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Formulaire de configuration: nombre de niveaux et mapping niveau -> champ.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * Maximum absolu de niveaux (limite de sécurité côté UI/JS).
   */
  public const ABSOLUTE_MAX_LEVELS = 10;

  public function __construct(
    protected EntityFieldManagerInterface $entityFieldManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_field.manager'),
      $container->get('entity_type.bundle.info')
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['grouping_hierarchy_ui.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'grouping_hierarchy_ui_settings';
  }

  /**
   * Liste les champs de référence (taxonomy) candidats pour les niveaux.
   *
   * On parcourt toutes les entités + bundles et on récupère les champs
   * de type entity_reference dont le target type est taxonomy_term.
   */
  protected function getTaxonomyFieldOptions(): array {
    $options = ['' => $this->t('- Select field -')];
    try {
      $fieldMap = $this->entityFieldManager->getFieldMap();
      foreach ($fieldMap as $entityTypeId => $fields) {
        foreach ($fields as $fieldName => $info) {
          if (($info['type'] ?? '') !== 'entity_reference') {
            continue;
          }
          $defs = $this->entityFieldManager->getFieldDefinitions($entityTypeId, $info['bundles'][0] ?? '');
          $def = $defs[$fieldName] ?? NULL;
          if (!$def) {
            continue;
          }
          $settings = $def->getSetting('target_type');
          if ($settings !== 'taxonomy_term') {
            continue;
          }
          $options[$fieldName] = $fieldName . ' (' . $entityTypeId . ')';
        }
      }
    } catch (\Throwable $e) {
      // Sans erreur fatale: on garde au moins l'option vide.
    }
    $options = array_unique($options);
    ksort($options);
    return $options;
  }

  /**
   * Liste tous les vocabulaires de taxonomie.
   */
  protected function getVocabularyOptions(): array {
    $options = [];
    try {
      $bundles = $this->bundleInfo->getBundleInfo('taxonomy_term');
      foreach ($bundles as $vid => $info) {
        $options[$vid] = $info['label'] ?: $vid;
      }
    } catch (\Throwable $e) {
    }
    return $options;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('grouping_hierarchy_ui.settings');
    $maxLevels = (int) $config->get('max_levels') ?: 5;
    $storedFields = $config->get('level_fields') ?? [];
    $storedByLevel = [];
    foreach ($storedFields as $row) {
      $storedByLevel[(int) $row['level']] = $row;
    }

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Configurez le nombre maximum de niveaux et, pour chaque niveau, le champ de taxonomie associé ainsi que le(s) vocabulaire(s) considérés.') . '</p>',
    ];

    $form['max_levels'] = [
      '#type' => 'number',
      '#title' => $this->t('Nombre maximum de niveaux'),
      '#min' => 1,
      '#max' => self::ABSOLUTE_MAX_LEVELS,
      '#default_value' => $maxLevels,
      '#required' => TRUE,
      '#description' => $this->t('Cible recommandée: 5. La limite absolue est @max.', ['@max' => self::ABSOLUTE_MAX_LEVELS]),
    ];

    $fieldOptions = $this->getTaxonomyFieldOptions();
    $vocabOptions = $this->getVocabularyOptions();

    $form['levels'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Mapping niveau -> champ / vocabulaires'),
      '#tree' => TRUE,
    ];

    $levelsCount = max($maxLevels, count($storedByLevel));
    for ($i = 1; $i <= $levelsCount; $i++) {
      $row = $storedByLevel[$i] ?? ['field_id' => '', 'vocabularies' => []];
      $form['levels'][$i] = [
        '#type' => 'details',
        '#title' => $this->t('Level @n', ['@n' => $i]),
        '#open' => $i <= 2,
      ];
      $form['levels'][$i]['level'] = [
        '#type' => 'value',
        '#value' => $i,
      ];
      $form['levels'][$i]['field_id'] = [
        '#type' => 'select',
        '#title' => $this->t('Champ de taxonomie'),
        '#options' => $fieldOptions,
        '#default_value' => $row['field_id'] ?? '',
        '#empty_option' => $this->t('- Select field -'),
      ];
      $form['levels'][$i]['vocabularies'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Vocabulaires associés'),
        '#options' => $vocabOptions ?: ['' => $this->t('(aucun)')],
        '#default_value' => $row['vocabularies'] ?? [],
        '#description' => $this->t('Cochez un ou plusieurs vocabulaires. Les termes de tous les vocabulaires cochés seront fusionnés et ordonnés.'),
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $config = $this->config('grouping_hierarchy_ui.settings');
    $maxLevels = (int) $form_state->getValue('max_levels');
    $maxLevels = max(1, min(self::ABSOLUTE_MAX_LEVELS, $maxLevels));
    $config->set('max_levels', $maxLevels);

    $levels = $form_state->getValue('levels') ?? [];
    $clean = [];
    foreach ($levels as $row) {
      $level = (int) ($row['level'] ?? 0);
      if ($level < 1 || $level > $maxLevels) {
        // On tronque proprement au-delà du max configuré.
        continue;
      }
      $fieldId = (string) ($row['field_id'] ?? '');
      if ($fieldId === '') {
        // On conserve les niveaux vides (pour préserver l'index Level N).
        $clean[] = [
          'level' => $level,
          'field_id' => '',
          'vocabularies' => [],
        ];
        continue;
      }
      $vids = $row['vocabularies'] ?? [];
      $vids = array_values(array_filter((array) $vids, function ($v) {
        return $v !== 0 && $v !== '' && $v !== NULL;
      }));
      $clean[] = [
        'level' => $level,
        'field_id' => $fieldId,
        'vocabularies' => $vids,
      ];
    }
    // Tri par niveau ascendant pour la lisibilité de la config exportée.
    usort($clean, fn($a, $b) => $a['level'] <=> $b['level']);
    $config->set('level_fields', $clean);
    $config->save();

    $this->messenger()->addStatus($this->t('Configuration enregistrée.'));
    parent::submitForm($form, $form_state);
  }

}
