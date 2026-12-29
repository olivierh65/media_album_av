<?php

declare(strict_types=1);

namespace Drupal\media_album_av\Traits;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Form\FormStateInterface;

/**
 * Preserves per-album access columns when a browser widget saves the field.
 *
 * Browser widgets (entity browser, Media Directories Browser) only submit the
 * selected media target IDs. Without this trait, saving the album node form
 * would reset the access columns managed from the dashboard / light table.
 *
 * The using widget class must extend WidgetBase so that $this->fieldDefinition
 * is available.
 */
trait AlbumAccessColumnsTrait {

  /**
   * Adds preserved/default access columns to massaged widget values.
   *
   * @param array $values
   *   The values returned by the parent widget's massageFormValues().
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array
   *   The values with the access columns filled in.
   */
  protected function preserveAlbumAccessColumns(array $values, FormStateInterface $form_state): array {
    $preserved = [];
    $form_object = $form_state->getFormObject();
    $entity = ($form_object && method_exists($form_object, 'getEntity')) ? $form_object->getEntity() : NULL;
    $field_name = $this->fieldDefinition->getName();

    if ($entity instanceof FieldableEntityInterface && $entity->hasField($field_name)) {
      foreach ($entity->get($field_name) as $item) {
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
