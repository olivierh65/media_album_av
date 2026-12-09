<?php

namespace Drupal\Tests\media_album_av_phash\Unit\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\media\MediaInterface;
use Drupal\media_album_av_phash\Plugin\QueueWorker\PerceptualHashQueueWorker;
use Drupal\media_album_av_phash\Service\PerceptualHashService;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests the perceptual hash queue worker.
 *
 * @coversDefaultClass \Drupal\media_album_av_phash\Plugin\QueueWorker\PerceptualHashQueueWorker
 * @group media_album_av_phash
 */
class PerceptualHashQueueWorkerTest extends UnitTestCase {

  /**
   * Builds a worker with mocked storage and hash service.
   */
  protected function createWorker(?MediaInterface $media, ?PerceptualHashService $hash_service = NULL, ?string $existing_hash = NULL): PerceptualHashQueueWorker {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn($media);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($storage);
    $hash_service ??= $this->createMock(PerceptualHashService::class);
    if ($existing_hash !== NULL) {
      $hash_service->method('getMediaHash')->willReturn($existing_hash);
    }
    return new PerceptualHashQueueWorker([], 'media_album_av_phash_compute', [], $hash_service, $entity_type_manager, $this->createMock(LoggerInterface::class));
  }

  /**
   * A media with the field gets hashed.
   */
  public function testProcessItemHashesMedia(): void {
    $media = $this->createMock(MediaInterface::class);
    $media->method('hasField')->willReturn(TRUE);
    $hash_service = $this->createMock(PerceptualHashService::class);
    $hash_service->expects($this->once())
      ->method('computeAndStore')
      ->with($media, TRUE, FALSE)
      ->willReturn('0123456789abcdef');
    $worker = $this->createWorker($media, $hash_service);
    $worker->processItem(['mid' => 42, 'generate_derivatives' => TRUE, 'only_missing' => TRUE]);
  }

  /**
   * A missing media discards the item without hashing.
   */
  public function testProcessItemMissingMedia(): void {
    $hash_service = $this->createMock(PerceptualHashService::class);
    $hash_service->expects($this->never())->method('computeAndStore');
    $worker = $this->createWorker(NULL, $hash_service);
    $worker->processItem(['mid' => 42]);
  }

  /**
   * An already hashed media is skipped in only-missing mode.
   */
  public function testProcessItemSkipsAlreadyHashed(): void {
    $media = $this->createMock(MediaInterface::class);
    $media->method('hasField')->willReturn(TRUE);
    $hash_service = $this->createMock(PerceptualHashService::class);
    $hash_service->expects($this->never())->method('computeAndStore');
    $worker = $this->createWorker($media, $hash_service, '0123456789abcdef');
    $worker->processItem(['mid' => 42, 'only_missing' => TRUE]);
  }

}
