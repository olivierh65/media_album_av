<?php

namespace Drupal\media_album_av_phash\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\media_album_av_phash\Service\PerceptualHashService;
use Drush\Commands\DrushCommands;

/**
 * Drush command enqueuing perceptual hash computations.
 *
 * Items queued here are processed by the media_album_av_phash_compute
 * queue worker, either during cron or immediately with
 * `drush queue:run media_album_av_phash_compute`.
 */
class PerceptualHashComputeCommand extends DrushCommands {

  /**
   * The queue id filled by this command.
   */
  const QUEUE_ID = 'media_album_av_phash_compute';

  /**
   * The perceptual hash service.
   *
   * @var \Drupal\media_album_av_phash\Service\PerceptualHashService
   */
  protected $hashService;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The queue factory.
   *
   * @var \Drupal\Core\Queue\QueueFactory
   */
  protected $queueFactory;

  /**
   * Constructs a PerceptualHashComputeCommand.
   */
  public function __construct(PerceptualHashService $hash_service, EntityTypeManagerInterface $entity_type_manager, QueueFactory $queue_factory) {
    parent::__construct();
    $this->hashService = $hash_service;
    $this->entityTypeManager = $entity_type_manager;
    $this->queueFactory = $queue_factory;
  }

  /**
   * Queue perceptual hash computation for image medias.
   *
   * Only enqueues work: run `drush queue:run media_album_av_phash_compute`
   * (or wait for cron) to process the items.
   *
   * @param array $options
   *   Command options:
   *   - bundle: restrict to a single image media bundle (default: all).
   *   - only-missing: only queue medias without fingerprint (default: true).
   *   - generate-derivatives: generate medium derivative when missing
   *     during processing (default: true).
   *   - limit: maximum number of medias to queue (0 = no limit).
   *
   * @command media_album_av:phash-compute
   * @aliases mav-phash-compute, media_album_av_phash:compute
   * @usage drush media_album_av:phash-compute
   *   Queue hash computation for every image media without a fingerprint.
   * @usage drush media_album_av:phash-compute --bundle=media_album_av_photo --limit=100
   *   Queue at most 100 medias of a single bundle.
   * @usage drush media_album_av:phash-compute --only-missing=0
   *   Recompute every fingerprint (queue all image medias).
   * @usage drush media_album_av:phash-compute --generate-derivatives=0
   *   Only hash medias whose medium derivative already exists.
   */
  public function compute(
    array $options = [
      'bundle' => '',
      'only-missing' => TRUE,
      'generate-derivatives' => TRUE,
      'limit' => 0,
    ],
  ) {
    if (!$this->hashService->isAvailable()) {
      $this->logger()->error(
        'intervention/imagehash is not available. Run: composer require intervention/imagehash'
      );
      return self::EXIT_FAILURE;
    }
    $only_missing = $this->optionAsBool($options['only-missing'] ?? TRUE);
    $generate = $this->optionAsBool($options['generate-derivatives'] ?? TRUE);
    $limit = (int) ($options['limit'] ?? 0);
    $bundle = (string) ($options['bundle'] ?? '');
    $bundles = $bundle !== '' ? [$bundle] : $this->hashService->imageBundles();
    if ($bundles === []) {
      $this->logger()->error('No image media bundle found.');
      return self::EXIT_FAILURE;
    }

    $query = $this->entityTypeManager->getStorage('media')->getQuery()
      ->accessCheck(FALSE)
      ->condition('bundle', $bundles, 'IN')
      ->sort('mid');
    if ($limit > 0) {
      $query->range(0, $limit);
    }
    $ids = array_values($query->execute());

    $queue = $this->queueFactory->get(self::QUEUE_ID, TRUE);
    $queued = 0;
    $storage = $this->entityTypeManager->getStorage('media');
    foreach (array_chunk($ids, 100) as $chunk) {
      $medias = $storage->loadMultiple($chunk);
      foreach ($medias as $mid => $media) {
        if ($only_missing && $this->hashService->getMediaHash($media) !== NULL) {
          continue;
        }
        $queue->createItem([
          'mid' => (int) $mid,
          'generate_derivatives' => $generate,
          'only_missing' => $only_missing,
        ]);
        $queued++;
      }
    }

    $this->io()->success(sprintf('Queued %d perceptual hash computation(s) in queue %s.', $queued, self::QUEUE_ID));
    $this->io()->text('Process them with: drush queue:run ' . self::QUEUE_ID . '  (or let cron run).');
    return self::EXIT_SUCCESS;
  }

  /**
   * Normalizes a Drush boolean-ish option value.
   */
  protected function optionAsBool($value): bool {
    if (is_bool($value)) {
      return $value;
    }
    if (is_int($value)) {
      return $value !== 0;
    }
    return filter_var((string) $value, FILTER_VALIDATE_BOOLEAN);
  }

}
