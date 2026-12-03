<?php

declare(strict_types=1);

namespace Drupal\media_album_av\Plugin\RenderElement;

use Drupal\Core\Render\Element\RenderElement;
use Drupal\Core\Form\FormStateInterface;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Provides a render element for media album media reference with access control.
 *
 * @RenderElement("media_album_media_reference_widget")
 */
class MediaAlbumMediaReferenceWidgetElement extends RenderElement {

  /**
   * {@inheritdoc}
   */
  public function getInfo() {
    $class = get_class($this);
    return [
      '#input' => TRUE,
      '#process' => [
        [$class, 'processMediaAlbumMediaReference'],
        [$class, 'processGroup'],
      ],
      '#pre_render' => [
        [$class, 'preRenderMediaAlbumMediaReference'],
      ],
      '#element_validate' => [
        [$class, 'validateMediaAlbumMediaReference'],
      ],
      '#theme_wrappers' => ['form_element'],
      '#theme' => 'media_album_media_reference_widget',
      '#attached' => [
        'library' => ['media_album_av/media_album_media_reference_widget'],
      ],
    ];
  }

  /**
   * Process callback.
   */
  public static function processMediaAlbumMediaReference(&$element, FormStateInterface $form_state, &$complete_form) {
    $element['target_id'] = [
      '#type' => 'entity_autocomplete',
      '#target_type' => $element['#target_type'] ?? 'media',
      '#selection_handler' => $element['#selection_handler'] ?? 'default:media',
      '#selection_settings' => $element['#selection_settings'] ?? [],
      '#size' => $element['#size'] ?? 60,
      '#placeholder' => $element['#placeholder'] ?? '',
      '#default_value' => $element['#default_value']['target_id'] ?? NULL,
      '#required' => $element['#required'] ?? FALSE,
      '#attributes' => [
        'class' => ['media-album-media-target-id'],
        'data-drupal-selector' => 'edit-target-id',
      ],
    ];

    $element['allowed_roles'] = [
      '#type' => 'checkboxes',
      '#options' => array_combine(array_keys(Role::loadMultiple()), array_map(fn($r) => $r->label(), Role::loadMultiple())),
      '#default_value' => $element['#default_value']['allowed_roles'] ?? [],
      '#title' => t('Allowed roles'),
      '#description' => t('Roles allowed to view this media in this album. Leave empty for public access.'),
      '#attributes' => [
        'class' => ['media-album-media-allowed-roles'],
        'data-drupal-selector' => 'edit-allowed-roles',
      ],
    ];

    $element['allowed_users'] = [
      '#type' => 'entity_autocomplete',
      '#target_type' => 'user',
      '#selection_handler' => 'default:user',
      '#default_value' => $element['#default_value']['allowed_users'] ?? [],
      '#title' => t('Allowed users'),
      '#description' => t('Specific users allowed to view this media in this album (in addition to roles).'),
      '#size' => 60,
      '#placeholder' => t('Enter usernames'),
      '#attributes' => [
        'class' => ['media-album-media-allowed-users'],
        'data-drupal-selector' => 'edit-allowed-users',
      ],
      '#multiple' => TRUE,
      '#tags' => TRUE,
    ];

    return $element;
  }

  /**
   * Pre-render callback.
   */
  public static function preRenderMediaAlbumMediaReference($element) {
    // Add wrapper classes.
    $element['#attributes']['class'][] = 'media-album-media-reference-widget-wrapper';
    return $element;
  }

  /**
   * Validation callback.
   */
  public static function validateMediaAlbumMediaReference(&$element, FormStateInterface $form_state, &$complete_form) {
    // Ensure target_id is valid if provided.
    $target_id = $element['target_id']['#value'] ?? NULL;
    if ($target_id && !is_numeric($target_id)) {
      $form_state->setError($element['target_id'], t('Invalid media selected.'));
    }
  }
}