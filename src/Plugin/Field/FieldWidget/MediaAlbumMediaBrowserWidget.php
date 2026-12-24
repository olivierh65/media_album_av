<?php

declare(strict_types=1);

namespace Drupal\media_album_av\Plugin\Field\FieldWidget;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\entity_browser\Plugin\Field\FieldWidget\EntityReferenceBrowserWidget;

/**
 * Entity browser widget for media_album_media_reference field.
 *
 * Behaves exactly like the standard "entity_browser_entity_reference"
 * widget (media browser modal) but supports the custom
 * media_album_media_reference field type. The per-album access columns
 * (allowed_roles / allowed_users / in_album_gallery) are managed from the
 * dashboard (light table), so they are NOT exposed here. Existing values
 * are preserved on save: items already linked keep their access columns,
 * new items default to public (NULL / visible).
 *
 * @FieldWidget(
 *   id = "media_album_media_browser",
 *   label = @Translation("Media Album Media Browser"),
 *   description = @Translation("Media browser without access control fields. Access rights are managed from the dashboard."),
 *   field_types = {
 *     "media_album_media_reference"
 *   },
 *   multiple_values = TRUE
 * )
 */
class MediaAlbumMediaBrowserWidget extends EntityReferenceBrowserWidget {

  /**
   * {@inheritdoc}
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state) {
    $element = parent::formElement($items, $delta, $element, $form, $form_state);
    // Keep the "Media" details collapsed by default on the album edit form.
    if (($element['#type'] ?? NULL) === 'details') {
      $element['#open'] = FALSE;
    }
    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public function massageFormValues(array $values, array $form, FormStateInterface $form_state) {
    // Parent returns [['target_id' => $mid], ...] from the hidden target_id.
    $values = parent::massageFormValues($values, $form, $form_state);

    // Preserve existing per-link access columns so saving the node form
    // never wipes rights managed from the dashboard. New links default to
    // public (NULL) / visible (1).
    $preserved = [];
    $form_object = $form_state->getFormObject();
    $entity = ($form_object && method_exists($form_object, 'getEntity')) ? $form_object->getEntity() : NULL;
    if ($entity && $entity->hasField($this->fieldDefinition->getName())) {
      foreach ($entity->get($this->fieldDefinition->getName()) as $item) {
        $mid = (int) ($item->target_id ?? 0);
        if ($mid > 0 && !isset($preserved[$mid])) {
          $preserved[$mid] = [
            'allowed_roles' => $item->get('allowed_roles')->getValue(),
            'allowed_users' => $item->get('allowed_users')->getValue(),
            'in_album_gallery' => $item->get('in_album_gallery')->getValue(),
            'visu_public' => $item->get('visu_public')->getValue(),
          ];
        }
      }
    }

    foreach ($values as &$value) {
      $mid = (int) ($value['target_id'] ?? 0);
      if ($mid > 0 && isset($preserved[$mid])) {
        $value['allowed_roles'] = $preserved[$mid]['allowed_roles'];
        $value['allowed_users'] = $preserved[$mid]['allowed_users'];
        $value['in_album_gallery'] = $preserved[$mid]['in_album_gallery'];
        $value['visu_public'] = $preserved[$mid]['visu_public'];
      }
      else {
        $value['allowed_roles'] = NULL;
        $value['allowed_users'] = NULL;
        $value['in_album_gallery'] = 1;
        $value['visu_public'] = NULL;
      }
    }
    unset($value);

    return $values;
  }

}
