<?php

namespace Drupal\media_album_av_phash\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\media_album_av_phash\Service\PerceptualHashService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Computes perceptual hashes queued by the Drush command.
 *
 * Item data: ['mid' => int, 'generate_derivatives' => bool,
 * 'only_missing' => bool]. Processing is idempotent: a media that
 * already has a fingerprint is skipped when only_missing is set.
 */
#[QueueWorker(
  id: 'media_album_av_phash_compute',
  title: new TranslatableMarkup('Perceptual hash computation'),
  cron: ['time' => 60]
)]
class PerceptualHashQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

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
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * Constructs a PerceptualHashQueueWorker.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, PerceptualHashService $hash_service, EntityTypeManagerInterface $entity_type_manager, LoggerInterface $logger) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->hashService = $hash_service;
    $this->entityTypeManager = $entity_type_manager;
    $this->logger = $logger;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('media_album_av_phash.hash'),
      $container->get('entity_type.manager'),
      $container->get('logger.channel.media_album_av_phash')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data) {
    $mid = (int) ($data['mid'] ?? 0);
    if ($mid === 0) {
      return;
    }
    $generate = (bool) ($data['generate_derivatives'] ?? TRUE);
    $only_missing = (bool) ($data['only_missing'] ?? TRUE);
    $media = $this->entityTypeManager->getStorage('media')->load($mid);
    if (!$media) {
      $this->logger->warning('Perceptual hash queue: media @mid not found, item discarded.', ['@mid' => $mid]);
      return;
    }
    if (!$media->hasField(PerceptualHashService::FIELD_NAME)) {
      return;
    }
    if ($only_missing && $this->hashService->getMediaHash($media) !== NULL) {
      return;
    }
    // computeAndStore() logs per-media failures itself; a NULL result
    // (e.g. derivative unavailable) consumes the item without retrying.
    $this->hashService->computeAndStore($media, $generate, FALSE);
  }

}
