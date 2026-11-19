<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Unit\Service;

use Drupal\Component\DependencyInjection\Container;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\media_album_av\Service\MediaAlbumAvStorageMigration;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests the media storage migration service.
 *
 * @group media_album_av
 * @coversDefaultClass \Drupal\media_album_av\Service\MediaAlbumAvStorageMigration
 */
class MediaAlbumAvStorageMigrationTest extends UnitTestCase {

  /**
   * Builds the service with mocked dependencies.
   *
   * A real StreamWrapperManager is used because getTarget() is static: the
   * URI parsing does not depend on registered wrappers.
   */
  protected function buildService(?StreamWrapperManagerInterface $stream_wrappers = NULL): MediaAlbumAvStorageMigration {
    $stream_wrappers ??= new StreamWrapperManager(new Container());

    return new MediaAlbumAvStorageMigration(
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(FileSystemInterface::class),
      $stream_wrappers,
      $this->createMock(LoggerInterface::class),
    );
  }

  /**
   * Invokes the protected buildTargetUri() method.
   */
  protected function buildTargetUri(MediaAlbumAvStorageMigration $service, string $old_uri, string $scheme): ?string {
    $reflection = new \ReflectionMethod($service, 'buildTargetUri');
    $reflection->setAccessible(TRUE);
    return $reflection->invoke($service, $old_uri, $scheme);
  }

  /**
   * Tests the target URI keeps the directory tree and swaps the scheme.
   *
   * @covers ::buildTargetUri
   */
  public function testBuildTargetUri(): void {
    $service = $this->buildService();

    $this->assertSame('public://Albums/2024/foo.jpg', $this->buildTargetUri($service, 'private://Albums/2024/foo.jpg', 'public'));
    $this->assertSame('albumav://leading.jpg', $this->buildTargetUri($service, 'private:///leading.jpg', 'albumav'));
    $this->assertNull($this->buildTargetUri($service, 'private://', 'public'));
  }

  /**
   * Tests that a URI without a valid scheme yields NULL.
   *
   * @covers ::buildTargetUri
   */
  public function testBuildTargetUriInvalidTarget(): void {
    $service = $this->buildService();

    $this->assertNull($this->buildTargetUri($service, 'foo.jpg', 'public'));
  }

  /**
   * Tests an unsupported target scheme is rejected before any DB access.
   *
   * @covers ::migrateAlbums
   */
  public function testMigrateAlbumsRejectsInvalidScheme(): void {
    $stats = $this->buildService()->migrateAlbums([], 'ftp');

    $this->assertSame(1, $stats['errors']);
    $this->assertSame(0, $stats['albums']);
    $this->assertSame(0, $stats['medias']);
  }

}
