<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Unit\QueueWorker;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileUsage\FileUsageInterface;
use Drupal\media_album_av\Plugin\QueueWorker\AlbumDeletionWorker;
use Drupal\node\NodeInterface;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the AlbumDeletionWorker cross-reference guards (BUG-14 / N1 net).
 *
 * - isMediaUsedByOtherAlbums(): a media referenced by another album must
 *   be skipped, never deleted.
 * - isFileUsedElsewhere(): a file still used outside the media being
 *   deleted must be kept, never deleted.
 * Both default to "used" (conservative) when the lookup fails.
 *
 * @group media_album_av
 * @coversDefaultClass \Drupal\media_album_av\Plugin\QueueWorker\AlbumDeletionWorker
 */
class AlbumDeletionWorkerTest extends UnitTestCase {

  /**
   * Builds the worker with mocked storage.
   *
   * @param array $query_results
   *   Queue of entity-query results (each an array of IDs).
   * @param array $file_usage
   *   file.usage listUsage() return value.
   * @param \Drupal\node\NodeInterface|null $node
   *   Album node returned by storage->load() (NULL for the helper tests).
   * @param \Drupal\Core\Queue\QueueFactory|null $queue_factory
   *   Optional queue factory mock.
   *
   * @return \Drupal\media_album_av\Plugin\QueueWorker\AlbumDeletionWorker
   *   The worker under test.
   */
  protected function buildWorker(array $query_results = [], array $file_usage = [], ?NodeInterface $node = NULL, ?QueueFactory $queue_factory = NULL): AlbumDeletionWorker {
    $queries = $query_results;
    $query = $this->createMock(QueryInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('range')->willReturnSelf();
    $query->method('execute')
      ->willReturnCallback(static function () use (&$queries) {
        return array_shift($queries) ?? [];
      });

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('getQuery')->willReturn($query);
    $storage->method('load')->willReturn($node);

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($storage);

    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $usage = $this->createMock(FileUsageInterface::class);
    $usage->method('listUsage')->willReturn($file_usage);

    $queue_factory = $queue_factory ?? $this->createMock(QueueFactory::class);

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1700000000);

    return new AlbumDeletionWorker(
      [],
      'media_album_av_album_deletion',
      ['provider' => 'media_album_av'],
      $entity_type_manager,
      $logger_factory,
      $this->createMock(TranslationInterface::class),
      $usage,
      $queue_factory,
      $time
    );
  }

  /**
   * Calls a protected method.
   */
  protected function callProtected(object $object, string $method, array $args = []): mixed {
    $reflection = new \ReflectionMethod($object, $method);
    $reflection->setAccessible(TRUE);
    return $reflection->invokeArgs($object, $args);
  }

  /**
   * Media referenced by another album is reported as used.
   *
   * @covers ::isMediaUsedByOtherAlbums
   */
  public function testMediaUsedByOtherAlbum(): void {
    $worker = $this->buildWorker([[5]]);
    $this->assertTrue($this->callProtected($worker, 'isMediaUsedByOtherAlbums', [42, 1]));
  }

  /**
   * Media referenced only by the deleted album is free to delete.
   *
   * @covers ::isMediaUsedByOtherAlbums
   */
  public function testMediaNotUsedElsewhere(): void {
    $worker = $this->buildWorker([[]]);
    $this->assertFalse($this->callProtected($worker, 'isMediaUsedByOtherAlbums', [42, 1]));
  }

  /**
   * File used by another media is reported as used elsewhere.
   *
   * @covers ::isFileUsedElsewhere
   */
  public function testFileUsedElsewhere(): void {
    $worker = $this->buildWorker([], ['file' => ['media' => [99 => 1]]]);
    $file = $this->createMock(File::class);
    $this->assertTrue($this->callProtected($worker, 'isFileUsedElsewhere', [$file, 42]));
  }

  /**
   * File used only by the media being deleted is free to delete.
   *
   * @covers ::isFileUsedElsewhere
   */
  public function testFileOnlyUsedByDeletedMedia(): void {
    $worker = $this->buildWorker([], ['file' => ['media' => [42 => 1]]]);
    $file = $this->createMock(File::class);
    $this->assertFalse($this->callProtected($worker, 'isFileUsedElsewhere', [$file, 42]));
  }

  /**
   * Unused file is free to delete.
   *
   * @covers ::isFileUsedElsewhere
   */
  public function testUnusedFile(): void {
    $worker = $this->buildWorker([], []);
    $file = $this->createMock(File::class);
    $this->assertFalse($this->callProtected($worker, 'isFileUsedElsewhere', [$file, 42]));
  }

  /**
   * A transient failure requeues the item with attempts+1.
   *
   * @covers ::processItem
   */
  public function testProcessItemRequeuesOnFailure(): void {
    $album = $this->createMock(NodeInterface::class);
    $album->method('label')->willReturn('Test album');
    $album->method('id')->willReturn(42);
    $album->method('hasField')->willThrowException(new \Exception('boom'));

    $queue = $this->createMock(QueueInterface::class);
    $queue->expects($this->once())
      ->method('createItem')
      ->with($this->callback(static fn ($data) => (int) ($data['attempts'] ?? 0) === 1));

    $queue_factory = $this->createMock(QueueFactory::class);
    $queue_factory->method('get')
      ->with('media_album_av_album_deletion')
      ->willReturn($queue);

    $worker = $this->buildWorker([], [], $album, $queue_factory);
    $worker->processItem(['nid' => 42, 'delete_media' => TRUE, 'delete_files' => TRUE, 'attempts' => 0]);
  }

  /**
   * After 3 attempts the item is moved to the dead-letter queue (v2-9).
   *
   * @covers ::processItem
   */
  public function testProcessItemMovesToDeadLetter(): void {
    $album = $this->createMock(NodeInterface::class);
    $album->method('label')->willReturn('Test album');
    $album->method('id')->willReturn(42);
    $album->method('hasField')->willThrowException(new \Exception('boom'));

    $failed = $this->createMock(QueueInterface::class);
    $failed->expects($this->once())
      ->method('createItem')
      ->with($this->callback(static function ($data) {
        return (int) ($data['attempts'] ?? 0) === 3
          && array_key_exists('failed_at', $data)
          && ($data['error'] ?? '') === 'boom';
      }));

    $queue_factory = $this->createMock(QueueFactory::class);
    $queue_factory->method('get')
      ->willReturnCallback(static function ($name) use ($failed) {
        return $name === 'media_album_av_album_deletion_failed' ? $failed : NULL;
      });

    $worker = $this->buildWorker([], [], $album, $queue_factory);
    $worker->processItem(['nid' => 42, 'delete_media' => TRUE, 'delete_files' => TRUE, 'attempts' => 2]);
  }

}
