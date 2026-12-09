<?php

namespace Drupal\media_album_av_phash\Plugin\views\sort;

use Drupal\views\Attribute\ViewsSort;
use Drupal\views\Plugin\views\sort\SortPluginBase;

/**
 * Sorts medias by their perceptual hash fingerprint.
 *
 * Fixed-length hex fingerprints: ascending order is also numeric order,
 * so visually similar images (near-duplicates, bursts) end up next to
 * each other, speeding up culling in the light table. Registered on the
 * phash field via media_album_av_phash_views_data_alter().
 */
#[ViewsSort("media_album_av_phash")]
class PerceptualHashSort extends SortPluginBase {

  /**
   * {@inheritdoc}
   */
  public function query() {
    // Only meaningful on media-based views (e.g. the light table view).
    if ($this->view->storage->get('base_table') !== 'media_field_data') {
      return;
    }
    $this->ensureMyTable();
    $order = strtoupper((string) ($this->options['order'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
    $this->query->addOrderBy($this->tableAlias, $this->realField, $order);
  }

  /**
   * {@inheritdoc}
   */
  public function adminSummary() {
    return $this->t('Perceptual hash (@order)', ['@order' => $this->options['order']]);
  }

  /**
   * {@inheritdoc}
   */
  protected function defineOptions() {
    $options = parent::defineOptions();
    $options['order']['default'] = 'ASC';
    return $options;
  }

}
