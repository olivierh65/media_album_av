<?php

declare(strict_types=1);

namespace Drupal\media_album_av_browser_ui\Plugin\Field\FieldWidget;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\entity_browser\Plugin\Field\FieldWidget\EntityReferenceBrowserWidget;
use Drupal\media_album_av\Traits\AlbumAccessColumnsTrait;

/**
 * Entity browser widget for the media_album_media_reference field.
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

  use AlbumAccessColumnsTrait;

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
    return $this->preserveAlbumAccessColumns($values, $form_state);
  }

}
