<?php

declare(strict_types=1);

namespace Drupal\media_album_av\Plugin\Field\FieldWidget;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\Plugin\Field\FieldWidget\EntityReferenceAutocompleteWidget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\user\Entity\Role;

/**
 * Widget for media_album_media_reference field.
 *
 * Extends the standard entity reference autocomplete widget and adds
 * per-item access control fields (allowed roles / allowed users).
 *
 * @FieldWidget(
 *   id = "media_album_media_reference_widget",
 *   label = @Translation("Media Album Media Reference (with access control)"),
 *   field_types = {
 *     "media_album_media_reference"
 *   },
 *   multiple_values = TRUE
 * )
 */
class MediaAlbumMediaReferenceWidget extends EntityReferenceAutocompleteWidget {

  /**
   * {@inheritdoc}
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state) {
    $element = parent::formElement($items, $delta, $element, $form, $form_state);

    $item = $items[$delta] ?? NULL;
    $default_roles = [];
    $default_users = [];
    $default_visible = TRUE;
    $default_public = FALSE;
    if ($item) {
      $default_roles = method_exists($item, 'getAllowedRoles') ? $item->getAllowedRoles() : [];
      $default_users = method_exists($item, 'getAllowedUsers') ? $item->getAllowedUsers() : [];
      $default_visible = method_exists($item, 'isInAlbumGallery') ? $item->isInAlbumGallery() : TRUE;
      $default_public = method_exists($item, 'isVisuPublic') ? $item->isVisuPublic() : FALSE;
    }

    $roles = Role::loadMultiple();
    unset($roles['anonymous'], $roles['authenticated']);
    $options = [];
    foreach ($roles as $rid => $role) {
      $options[$rid] = $role->label();
    }

    $element['allowed_roles'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Allowed roles'),
      '#description' => $this->t('Roles allowed to view this media in this album. Leave empty for public access.'),
      '#options' => $options,
      '#default_value' => $default_roles,
    ];

    $element['allowed_users'] = [
      '#type' => 'entity_autocomplete',
      '#target_type' => 'user',
      '#selection_handler' => 'default:user',
      '#title' => $this->t('Allowed users'),
      '#description' => $this->t('Specific users allowed to view this media in this album (in addition to roles).'),
      '#default_value' => $default_users ? \Drupal\user\Entity\User::loadMultiple($default_users) : [],
      '#tags' => TRUE,
      '#size' => 60,
      '#placeholder' => $this->t('Enter usernames'),
    ];

    $element['in_album_gallery'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show in this album gallery'),
      '#description' => $this->t('Uncheck to hide this media in this album only. Other albums are unaffected.'),
      '#default_value' => $default_visible ? 1 : 0,
    ];

    $element['visu_public'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Publicly visible'),
      '#description' => $this->t('Expose this media publicly in this album (including anonymous users), regardless of allowed roles/users and standard media view access. Album access is still required.'),
      '#default_value' => $default_public ? 1 : 0,
    ];

    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public function massageFormValues(array $values, array $form, FormStateInterface $form_state) {
    // Si $values est un item unique (a une clé 'target_id' au premier niveau)
    // et non une liste de deltas, l'envelopper dans un tableau.
    if (array_key_exists('target_id', $values) && !isset($values[0])) {
      $values = [0 => $values];
    }
    // Le widget parent EntityReferenceAutocompleteWidget::massageFormValues()
    // fait $value['target_id'] sur chaque valeur, donc chaque entrée doit être
    // un tableau avec clé 'target_id'. On ne lui passe donc pas de chaînes brutes.
    // On extrait d'abord les target_id, on appelle le parent sur des tableaux,
    // puis on réinjecte les sous-éléments personnalisés.
    $parent_values = [];
    $extra_data = [];
    foreach ($values as $delta => $value) {
      if (is_string($value)) {
        // Chaîne brute = ID de média.
        $parent_values[$delta] = ['target_id' => ($value === '' ? NULL : $value)];
        $extra_data[$delta] = [
          'allowed_roles' => [],
          'allowed_users' => [],
          'in_album_gallery' => 1,
          'visu_public' => 0,
        ];
      }
      elseif (is_array($value)) {
        // Normaliser target_id : il peut être un scalaire, un tableau
        // ['target_id' => X] (autocomplétion), ou absent.
        $raw_target = $value['target_id'] ?? NULL;
        if (is_array($raw_target)) {
          $raw_target = $raw_target['target_id'] ?? NULL;
        }
        if (is_array($raw_target)) {
          $raw_target = reset($raw_target) ?: NULL;
        }
        $parent_values[$delta] = [
          'target_id' => $raw_target,
        ];
        $extra_data[$delta] = [
          'allowed_roles' => $value['allowed_roles'] ?? [],
          'allowed_users' => $value['allowed_users'] ?? [],
          'in_album_gallery' => $value['in_album_gallery'] ?? 1,
          'visu_public' => $value['visu_public'] ?? 0,
        ];
      }
      else {
        $parent_values[$delta] = ['target_id' => NULL];
        $extra_data[$delta] = [
          'allowed_roles' => [],
          'allowed_users' => [],
          'in_album_gallery' => 1,
          'visu_public' => 0,
        ];
      }
    }
    unset($value);

    // Le parent ne fait que gérer l'autocréation (target_id = tableau).
    $parent_values = parent::massageFormValues($parent_values, $form, $form_state);

    // Reconstruire les valeurs complètes.
    foreach ($parent_values as $delta => &$value) {
      // Après le parent, $value est un tableau ['target_id' => ...].
      // Normaliser : target_id peut encore être imbriqué (autocréation).
      $target_id = is_array($value) ? ($value['target_id'] ?? NULL) : NULL;
      while (is_array($target_id) && isset($target_id['target_id'])) {
        $target_id = $target_id['target_id'];
      }
      if (is_array($target_id)) {
        $target_id = reset($target_id) ?: NULL;
        if (is_array($target_id) && isset($target_id['target_id'])) {
          $target_id = $target_id['target_id'];
        }
      }
      if ($target_id !== NULL && !is_scalar($target_id) && !($target_id instanceof \Drupal\Core\Entity\EntityInterface)) {
        $target_id = NULL;
      }

      // Normaliser les rôles.
      $roles = $extra_data[$delta]['allowed_roles'] ?? [];
      if (is_array($roles)) {
        $roles = array_values(array_filter($roles, function ($v) {
          return !empty($v) && $v !== 0 && $v !== '0';
        }));
      }
      else {
        $roles = [];
      }

      // Normaliser les utilisateurs.
      $users = $extra_data[$delta]['allowed_users'] ?? [];
      $user_ids = [];
      if (is_array($users)) {
        foreach ($users as $user) {
          if (is_object($user) && method_exists($user, 'id')) {
            $user_ids[] = (int) $user->id();
          }
          elseif (is_numeric($user)) {
            $user_ids[] = (int) $user;
          }
          elseif (is_array($user) && isset($user['target_id'])) {
            $user_ids[] = (int) $user['target_id'];
          }
        }
      }

      $value = [
        'target_id' => $target_id,
        'allowed_roles' => $roles ? json_encode(array_values($roles)) : NULL,
        'allowed_users' => $user_ids ? json_encode(array_values(array_unique($user_ids))) : NULL,
        'in_album_gallery' => !empty($extra_data[$delta]['in_album_gallery']) ? 1 : 0,
        'visu_public' => !empty($extra_data[$delta]['visu_public']) ? 1 : NULL,
      ];
    }
    unset($value);

    return $parent_values;
  }

}