<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Unit\Service;

use Drupal\Component\DependencyInjection\Container;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\Url;
use Drupal\media\MediaInterface;
use Drupal\media_album_av\Service\MediaAlbumAvFileInspector;
use Drupal\media_album_s3\Service\RemoteFileStatusService;
use Drupal\s3fs\S3fsServiceInterface;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests the MediaAlbumAvFileInspector.
 *
 * @group media_album_av
 * @coversDefaultClass \Drupal\media_album_av\Service\MediaAlbumAvFileInspector
 */
class MediaAlbumAvFileInspectorTest extends UnitTestCase {

  /**
   * The service under test.
   *
   * @var \Drupal\media_album_av\Service\MediaAlbumAvFileInspector
   */
  protected MediaAlbumAvFileInspector $inspector;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $stream_wrapper_manager = $this->createMock(StreamWrapperManagerInterface::class);
    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $s3fs_service = $this->createMock(S3fsServiceInterface::class);

    $stream_wrapper_manager->method('getViaUri')->willReturn(NULL);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $config_factory->method('get')->willReturn($this->createMock(Config::class));

    $this->inspector = new MediaAlbumAvFileInspector(
      $entity_type_manager,
      $stream_wrapper_manager,
      $config_factory,
      $logger_factory,
      $s3fs_service,
    );

    $container = new Container();
    $container->set('stream_wrapper_manager', $stream_wrapper_manager);
    \Drupal::setContainer($container);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::setContainer(new Container());
    parent::tearDown();
  }

  /**
   * Tests byte formatting across units.
   *
   * @param int $bytes
   *   Raw byte count.
   * @param string $expected
   *   Expected human readable value.
   *
   * @dataProvider formatBytesProvider
   * @covers ::formatBytes
   */
  public function testFormatBytes(int $bytes, string $expected): void {
    $this->assertSame($expected, $this->inspector->formatBytes($bytes));
  }

  /**
   * Data provider for testFormatBytes().
   */
  public function formatBytesProvider(): array {
    return [
      'zero' => [0, '0 B'],
      'one byte' => [1, '1 B'],
      'sub kilobyte' => [1023, '1023 B'],
      'one kilobyte' => [1024, '1 KB'],
      'one and a half kilobyte' => [1536, '1.5 KB'],
      'one megabyte' => [1048576, '1 MB'],
      'one gigabyte' => [1073741824, '1 GB'],
      'negative clamped to zero' => [-5, '0 B'],
    ];
  }

  /**
   * Tests the media path fallback when toUrl() works.
   *
   * @covers ::getMediaPath
   */
  public function testGetMediaPath(): void {
    $url = $this->createMock(Url::class);
    $url->method('toString')->willReturn('/media/7');

    $media = $this->createMock(MediaInterface::class);
    $media->method('toUrl')->willReturn($url);

    $this->assertSame('/media/7', $this->inspector->getMediaPath($media));
  }

  /**
   * Tests the media path fallback when toUrl() throws.
   *
   * @covers ::getMediaPath
   */
  public function testGetMediaPathFallbackOnException(): void {
    $media = $this->createMock(MediaInterface::class);
    $media->method('toUrl')->willThrowException(new \RuntimeException('boom'));
    $media->method('id')->willReturn('7');

    $this->assertSame('media/7', $this->inspector->getMediaPath($media));
  }

  /**
   * Tests real (non-S3) file status detection.
   *
   * @covers ::getFileStatus
   * @covers ::isS3Uri
   */
  public function testGetFileStatusForLocalFile(): void {
    $path = tempnam(sys_get_temp_dir(), 'albumav_test_');
    file_put_contents($path, 'hello');

    try {
      $status = $this->inspector->getFileStatus($path);
      $this->assertTrue($status['exists']);
      $this->assertSame(5, $status['size']);
    }
    finally {
      // Only remove the temp file we just created in the system temp dir.
      if (str_starts_with($path, sys_get_temp_dir())) {
        unlink($path);
      }
    }
  }

  /**
   * Tests a missing local file is reported as absent with size 0.
   *
   * @covers ::getFileStatus
   */
  public function testGetFileStatusForMissingFile(): void {
    $status = $this->inspector->getFileStatus('/tmp/albumav_definitely_missing_file_xyz');

    $this->assertFalse($status['exists']);
    $this->assertSame(0, $status['size']);
  }

  /**
   * Builds an inspector delegating to a mocked RemoteFileStatusService.
   */
  protected function buildInspectorWithRemoteStatus(RemoteFileStatusService $remote_status): MediaAlbumAvFileInspector {
    $stream_wrapper_manager = $this->createMock(StreamWrapperManagerInterface::class);
    $stream_wrapper_manager->method('getViaUri')->willReturn(NULL);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));

    return new MediaAlbumAvFileInspector(
      $this->createMock(EntityTypeManagerInterface::class),
      $stream_wrapper_manager,
      $this->createMock(ConfigFactoryInterface::class),
      $logger_factory,
      $this->createMock(S3fsServiceInterface::class),
      $remote_status,
    );
  }

  /**
   * Tests getFileStatus() delegates to the remote status service.
   *
   * @covers ::getFileStatus
   */
  public function testGetFileStatusDelegatesToRemoteService(): void {
    $remote_status = $this->createMock(RemoteFileStatusService::class);
    $remote_status->method('getStatus')->willReturn([
      'exists' => TRUE,
      'size' => 42,
      'is_directory' => FALSE,
      'known' => TRUE,
    ]);

    $inspector = $this->buildInspectorWithRemoteStatus($remote_status);
    $status = $inspector->getFileStatus('albumav://Albums/video.mp4');

    $this->assertTrue($status['exists']);
    $this->assertSame(42, $status['size']);
  }

  /**
   * Tests an unknown remote status falls back to the stream wrapper.
   *
   * @covers ::getFileStatus
   */
  public function testGetFileStatusUnknownFallsBack(): void {
    $remote_status = $this->createMock(RemoteFileStatusService::class);
    $remote_status->method('getStatus')->willReturn([
      'exists' => NULL,
      'size' => 0,
      'is_directory' => FALSE,
      'known' => FALSE,
    ]);
    $remote_status->method('isS3Uri')->willReturn(FALSE);

    $inspector = $this->buildInspectorWithRemoteStatus($remote_status);
    $status = $inspector->getFileStatus('albumav://Albums/missing.mp4');

    $this->assertFalse($status['exists']);
    $this->assertSame(0, $status['size']);
  }

}
