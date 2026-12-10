<?php

namespace Drupal\media_album_av_phash\Plugin\Action;

use Drupal\Core\Ajax\MessageCommand;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\media_album_av_common\Plugin\Action\BaseAlbumAction;
use Drupal\media_album_av_phash\Service\PerceptualHashService;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;

/**
 * Highlights visually similar images of an album in the light table.
 *
 * Exposed in the light table actions toolbar ("Highlight similar
 * images"): at least one media must be selected (the toolbar only
 * appears with a selection), the album is taken from the selected
 * items. The action itself never modifies the album: it returns
 * similarity clusters (same representation as the per-media button:
 * a number and a colour per cluster) that the light table JS applies
 * as a coloured frame + badge, so too-close images stand out and the
 * user can decide which one to keep. See
 * PerceptualHashService::highlightNodeSimilarities().
 *
 * @Action(
 *   id = "media_album_av_phash_highlight_similar",
 *   label = @Translation("Highlight similar images"),
 *   type = "media",
 *   category = @Translation("Media Album"),
 *   confirm = TRUE,
 *   configurable = TRUE,
 *   prepare_js_function = "prepareActionData",
 * )
 */
class HighlightSimilarMediaAction extends BaseAlbumAction {

  /**
   * Returns the perceptual hash service of this submodule.
   */
  protected function hashService(): PerceptualHashService {
    return \Drupal::service('media_album_av_phash.hash');
  }

  /**
   * Resolves a configured threshold, defaulting to 10.
   *
   * A missing/empty/non-numeric value (e.g. NULL passed by the calling
   * form when the field was left blank) means the default 10 — never 0,
   * which would only match identical images. An explicit 0 is kept.
   */
  protected function resolveThreshold($value): int {
    if (!is_numeric($value)) {
      return PerceptualHashService::DEFAULT_SIMILARITY_THRESHOLD;
    }
    return max(0, min(64, (int) $value));
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'threshold' => PerceptualHashService::DEFAULT_SIMILARITY_THRESHOLD,
      'compute_missing' => TRUE,
      'album_id' => NULL,
      'scope_term_id' => NULL,
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);

    $count = count($this->mediaEntities);
    $form['info'] = [
      '#markup' => '<div class="messages messages--status">' .
        $this->t('Highlight visually similar images in the album of the @count selected media. Similar images get the same-colour frame and cluster number; the album order is not changed. To clear the highlighting, reload the page.', ['@count' => $count]) .
        '</div>',
    ];

    $form['threshold'] = [
      '#type' => 'number',
      '#title' => $this->t('Similarity threshold (Hamming distance)'),
      '#description' => $this->t('Two images are similar when their 64-bit perceptual fingerprints differ by at most this many bits (0 = identical, 10 = near-duplicates / burst shots).'),
      '#default_value' => $this->resolveThreshold($this->configuration['threshold'] ?? NULL),
      '#min' => 0,
      '#max' => 64,
      '#required' => TRUE,
    ];

    $form['compute_missing'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Compute missing fingerprints'),
      '#description' => $this->t('Compute (and store) the perceptual fingerprint of medias that have none yet, from their medium derivative.'),
      '#default_value' => !empty($this->configuration['compute_missing']),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    parent::submitConfigurationForm($form, $form_state);
    $this->configuration['threshold'] = $this->resolveThreshold($form_state->getValue('threshold'));
    $this->configuration['compute_missing'] = (bool) $form_state->getValue('compute_missing', TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function executeMultiple(array $data) {
    $album_id = (int) ($this->configuration['album_id'] ?? $data['album_id'] ?? 0);
    if ($album_id < 0) {
      $album_id = 0;
    }
    if (!$album_id) {
      // Fallback: album carried by the selected items (light table).
      $items = $data['selected_items'] ?? $this->configuration['selected_items'] ?? [];
      foreach ((array) $items as $item) {
        if (is_array($item) && !empty($item['nid']) && (int) $item['nid'] > 0) {
          $album_id = (int) $item['nid'];
          break;
        }
      }
    }
    if (!$album_id && !empty($data['entities'])) {
      foreach ((array) $data['entities'] as $entity) {
        $album_id = $entity instanceof MediaInterface ? $this->detectAlbumFromMedia((int) $entity->id()) : NULL;
        if ($album_id) {
          break;
        }
      }
    }

    $threshold = $this->resolveThreshold($this->configuration['threshold'] ?? NULL);
    $compute_missing = (bool) ($this->configuration['compute_missing'] ?? TRUE);
    \Drupal::logger('media_album_av_phash')->debug('HighlightSimilar executeMultiple: album=@album scope=@scope threshold=@threshold compute_missing=@compute entities=@entities', [
      '@album' => $album_id ?: 0,
      '@scope' => $album_id ? 'album' : 'library',
      '@threshold' => $threshold,
      '@compute' => $compute_missing ? '1' : '0',
      '@entities' => isset($data['entities']) && is_array($data['entities']) ? count($data['entities']) : 0,
    ]);

    if (!$album_id) {
      // No album context (e.g. media_drop deposits not yet sent to an
      // album): fall back to library-wide clustering from stored
      // fingerprints. Missing fingerprints are reported, not computed
      // synchronously for the whole library (batch/queue fill them).
      $scope_term_id = (int) ($this->configuration['scope_term_id'] ?? 0);
      $summary = $this->hashService()->clusterLibrarySimilarities($threshold, $scope_term_id > 0 ? $scope_term_id : NULL);
      \Drupal::logger('media_album_av_phash')->debug('HighlightSimilar library result: clusters=@clusters grouped=@grouped with_hash=@with total=@total missing=@missing', [
        '@clusters' => count($summary['clusters']),
        '@grouped' => $summary['grouped'],
        '@with' => $summary['with_hash'],
        '@total' => $summary['total'],
        '@missing' => $summary['missing'],
      ]);
      $clusters = array_map(static fn(array $cluster): array => [
        'number' => (int) $cluster['number'],
        'media_ids' => array_map('intval', $cluster['ids']),
      ], $summary['clusters']);
      $message = $this->t('@msg', ['@msg' => $summary['message']]);
      if ($summary['missing'] > 0) {
        $message .= ' (' . $this->t('@with_hash of @total image medias have a fingerprint.', [
          '@with_hash' => $summary['with_hash'],
          '@total' => $summary['total'],
        ]) . ')';
      }
      return [
        'status' => 'success',
        'response' => [new MessageCommand($message, NULL, ['type' => 'status'])],
        'phash_album_id' => 0,
        'phash_clusters' => $clusters,
        'phash_message' => (string) $message,
      ];
    }

    $album = $this->entityTypeManager->getStorage('node')->load($album_id);
    if (!$album instanceof NodeInterface || $album->bundle() !== 'media_album_av') {
      return [
        'status' => 'error',
        'response' => [new MessageCommand($this->t('Album not found.'), NULL, ['type' => 'error'])],
        'phash_album_id' => $album_id,
        'phash_clusters' => [],
      ];
    }

    $summary = $this->hashService()->highlightNodeSimilarities($album, $threshold, $compute_missing);
    \Drupal::logger('media_album_av_phash')->debug('HighlightSimilar album result: album=@album clusters=@clusters grouped=@grouped computed=@computed missing=@missing', [
      '@album' => $album_id,
      '@clusters' => count($summary['clusters'] ?? []),
      '@grouped' => $summary['grouped'] ?? 0,
      '@computed' => $summary['computed'] ?? 0,
      '@missing' => $summary['missing'] ?? 0,
    ]);
    if (!$summary['success']) {
      return [
        'status' => 'error',
        'response' => [new MessageCommand($this->t('Could not highlight similar images: @msg', ['@msg' => $summary['message']]), NULL, ['type' => 'error'])],
        'phash_album_id' => $album_id,
        'phash_clusters' => [],
      ];
    }

    $clusters = array_map(static fn(array $cluster): array => [
      'number' => (int) $cluster['number'],
      'media_ids' => array_map('intval', $cluster['ids']),
    ], $summary['clusters']);

    $details = [];
    if ($summary['computed'] > 0) {
      $details[] = $this->t('@count fingerprint(s) computed', ['@count' => $summary['computed']]);
    }
    if ($summary['missing'] > 0) {
      $details[] = $this->t('@count without fingerprint', ['@count' => $summary['missing']]);
    }
    $message = $this->t('@msg', ['@msg' => $summary['message']]);
    if ($details) {
      $message .= ' (' . implode(', ', $details) . ').';
    }

    return [
      'status' => 'success',
      'response' => [new MessageCommand($message, NULL, ['type' => 'status'])],
      // Consumed by ActionConfigForm to hand the clusters to the light
      // table JS (SettingsCommand + InvokeCommand, same pattern as
      // moved_ids / reordered_ids).
      'phash_album_id' => $album_id,
      'phash_clusters' => $clusters,
      'phash_message' => (string) $message,
    ];
  }

  /**
   * {@inheritdoc}
   *
   * Single-entity path (VBO / programmatic): highlights the images
   * similar to this media inside its album, when determinable.
   */
  public function execute($entity = NULL) {
    if (!$entity instanceof MediaInterface) {
      return NULL;
    }
    $album_id = (int) ($this->configuration['album_id'] ?? 0);
    if (!$album_id) {
      $album_id = $this->detectAlbumFromMedia((int) $entity->id());
    }
    if (!$album_id) {
      return NULL;
    }
    $album = $this->entityTypeManager->getStorage('node')->load($album_id);
    if (!$album instanceof NodeInterface) {
      return NULL;
    }
    $threshold = $this->resolveThreshold($this->configuration['threshold'] ?? NULL);
    $compute_missing = (bool) ($this->configuration['compute_missing'] ?? TRUE);
    $summary = $this->hashService()->findSimilarInNode($album, (int) $entity->id(), $threshold, $compute_missing);
    return $summary['clusters'] ?? [];
  }

  /**
   * Detects the (single) album containing the given media.
   *
   * @param int $media_id
   *   The media id.
   *
   * @return int|null
   *   The album nid when exactly one album contains the media.
   */
  protected function detectAlbumFromMedia(int $media_id): ?int {
    try {
      $nids = $this->entityTypeManager->getStorage('node')->getQuery()
        ->condition('type', 'media_album_av')
        ->condition('field_media_album_av_media', $media_id)
        ->accessCheck(FALSE)
        ->execute();
      if (count($nids) === 1) {
        return (int) reset($nids);
      }
    }
    catch (\Throwable $e) {
      // Ignore: no unambiguous album.
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function access($object, ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    return $account && $account->hasPermission('administer media') ? TRUE : FALSE;
  }

}
