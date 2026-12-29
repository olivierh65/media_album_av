<?php

declare(strict_types=1);

namespace Drupal\media_album_av_browser_vue\Plugin\Field\FieldWidget;

use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\media_album_av\Traits\AlbumAccessColumnsTrait;
use Drupal\media_directories_browser\Plugin\Field\FieldWidget\MediaDirectoriesBrowserWidget;

/**
 * Media Directories Browser (Vue.js) widget for album media references.
 *
 * Extends the contrib widget so it applies to the custom
 * media_album_media_reference field type, and preserves the per-album access
 * columns on save (the contrib widget only submits target IDs).
 */
#[FieldWidget(
  id: 'media_album_media_browser_vue',
  label: new TranslatableMarkup('Media Album Media Browser (Vue.js)'),
  description: new TranslatableMarkup('Opens the Media Directories Browser modal. Access rights are managed from the dashboard.'),
  field_types: ['media_album_media_reference'],
  multiple_values: TRUE,
)]
class MediaAlbumMediaBrowserVueWidget extends MediaDirectoriesBrowserWidget {

  use AlbumAccessColumnsTrait;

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
