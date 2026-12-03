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
    if ($item) {
      $default_roles = method_exists($item, 'getAllowedRoles') ? $item->getAllowedRoles() : [];
      $default_users = method_exists($item, 'getAllowedUsers') ? $item->getAllowedUsers() : [];
      $default_visible = method_exists($item, 'isInAlbumGallery') ? $item->isInAlbumGallery() : TRUE;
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

    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public function massageFormValues(array $values, array $form, FormStateInterface $form_state) {
    $values = parent::massageFormValues($values, $form, $form_state);
    foreach ($values as $delta => &$value) {
      if (!is_array($value)) {
        continue;
      }
      // Normalize roles: checkboxes return 0 for unchecked.
      $roles = $value['allowed_roles'] ?? [];
      if (is_array($roles)) {
        $roles = array_values(array_filter($roles, function ($v) {
          return !empty($v) && $v !== 0 && $v !== '0';
        }));
      }
      else {
        $roles = [];
      }
      // Normalize users: entity_autocomplete tags return entities or IDs.
      $users = $value['allowed_users'] ?? [];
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
      $value['allowed_roles'] = $roles ? json_encode(array_values($roles)) : NULL;
      $value['allowed_users'] = $user_ids ? json_encode(array_values(array_unique($user_ids))) : NULL;
      // Gallery visibility: checkbox unchecked => 0 (hidden in this album).
      $value['in_album_gallery'] = empty($value['in_album_gallery']) ? 0 : 1;
    }
    return $values;
  }

}
