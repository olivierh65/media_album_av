<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Unit\Controller;

use Drupal\media_album_av\Controller\DownloadSafetyTrait;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the DownloadSafetyTrait::isSafeFileTarget() path confinement.
 *
 * Extracted from AlbumFileDownloadController/AlbumImageStyleDownloadController
 * (SEC-14/15, P2 refactor). isUnderSchemeRoot() needs the file_system service
 * and is covered by the lifecycle functional test.
 *
 * @group media_album_av
 * @coversDefaultClass \Drupal\media_album_av\Controller\DownloadSafetyTrait
 */
class DownloadSafetyTraitTest extends UnitTestCase {

  /**
   * Returns the class using the trait.
   */
  protected function traitClass(): string {
    return get_class(new class {
      use DownloadSafetyTrait;
    });
  }

  /**
   * Safe relative targets are accepted.
   *
   * @dataProvider safeTargetProvider
   *
   * @covers ::isSafeFileTarget
   */
  public function testSafeTargets(string $target): void {
    $class = $this->traitClass();
    $this->assertTrue($class::isSafeFileTarget($target));
  }

  /**
   * Traversal / wrapper / absolute targets are rejected.
   *
   * @dataProvider unsafeTargetProvider
   *
   * @covers ::isSafeFileTarget
   */
  public function testUnsafeTargets(string $target): void {
    $class = $this->traitClass();
    $this->assertFalse($class::isSafeFileTarget($target));
  }

  /**
   * Data provider: legitimate relative paths.
   */
  public static function safeTargetProvider(): array {
    return [
      'nested' => ['album-files/photo.jpg'],
      'flat' => ['photo.jpg'],
      'deep' => ['a/b/c.png'],
      'dot in name' => ['a/..hidden/file.jpg'],
    ];
  }

  /**
   * Data provider: hostile paths.
   */
  public static function unsafeTargetProvider(): array {
    return [
      'empty' => [''],
      'absolute unix' => ['/etc/passwd'],
      'absolute windows' => ['\\windows\\system32\\config'],
      'parent traversal' => ['../settings.php'],
      'nested traversal' => ['album/../../settings.php'],
      'stream wrapper' => ['private://settings.php'],
      'drive letter' => ['C:/windows'],
      'null byte' => ["a\0b"],
    ];
  }

}
