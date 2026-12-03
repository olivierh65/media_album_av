<?php

declare(strict_types=1);

namespace Drupal\media_album_av\Plugin\Field\FieldWidget;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Widget for media_album_media_reference field.
 *
 * @FieldWidget(
 *   id = "media_album_media_reference_widget",
 *   label = @Translation("Media Album Media Reference Widget"),
 *   field_types = {
 *     "media_album_media_reference"
 *   },
 *   multiple_values = TRUE
 * )
 */
class MediaAlbumMediaReferenceWidget extends WidgetBase {

  /**
   * {@inheritdoc}
   */
  public static function defaultSettings() {
    return [
      'match_operator' => 'CONTAINS',
      'size' => 60,
      'placeholder' => '',
      'match_limit' => 10,
    ] + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state) {
    $element = parent::settingsForm($form, $form_state);

    $element['match_operator'] = [
      '#type' => 'select',
      '#title' => $this->t('Match operator'),
      '#options' => [
        'CONTAINS' => $this->t('Contains'),
        'STARTS_WITH' => $this->t('Starts with'),
      ],
      '#default_value' => $this->getSetting('match_operator'),
    ];

    $element['size'] = [
      '#type' => 'number',
      '#title' => $this->t('Size of text field'),
      '#default_value' => $this->getSetting('size'),
      '#min' => 1,
    ];

    $element['placeholder'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Placeholder'),
      '#default_value' => $this->getSetting('placeholder'),
    ];

    $element['match_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Match limit'),
      '#default_value' => $this->getSetting('match_limit'),
      '#min' => 1,
    ];

    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary() {
    $summary = [];
    $summary[] = $this->t('Match operator: @operator', ['@operator' => $this->getSetting('match_operator')]);
    $summary[] = $this->t('Size: @size', ['@size' => $this->getSetting('size')]);
    return $summary;
  }

  /**
   * {@inheritdoc}
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state) {
    $value = isset($items[$delta]) ? $items[$delta] : NULL;

    $element += [
      '#type' => 'media_album_media_reference_widget',
      '#target_type' => $this->fieldDefinition->getSetting('target_type') ?? 'media',
      '#selection_handler' => $this->fieldDefinition->getSetting('handler') ?? 'default:media',
      '#selection_settings' => $this->fieldDefinition->getSetting('handler_settings') ?? [],
      '#default_value' => $value ? $value->getValue() : NULL,
      '#field_name' => $this->fieldDefinition->getName(),
      '#delta' => $delta,
    ];

    return ['media_album_media_reference' => $element];
  }

  /**
   * {@inheritdoc}
   */
  public function massageFormValues(array $values, array $form, FormStateInterface $form_state) {
    foreach ($values as $delta => $value) {
      if (isset($value['media_album_media_reference'])) {
        $widget_value = $value['media_album_media_reference'];
        $values[$delta] = [
          'target_id' => $widget_value['target_id'] ?? NULL,
          'allowed_roles' => $widget_value['allowed_roles'] ?? [],
          'allowed_users' => $widget_value['allowed_users'] ?? [],
        ];
      }
    }
    return $values;
  }
}