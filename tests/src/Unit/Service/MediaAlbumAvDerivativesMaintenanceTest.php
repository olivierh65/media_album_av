<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Unit\Service;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\media_album_av\Service\MediaAlbumAvDerivativesMaintenance;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the image derivatives maintenance service.
 *
 * @group media_album_av
 * @coversDefaultClass \Drupal\media_album_av\Service\MediaAlbumAvDerivativesMaintenance
 */
class MediaAlbumAvDerivativesMaintenanceTest extends UnitTestCase {

  /**
   * Tests the early return when no image style exists.
   *
   * @covers ::regenerateAll
   */
  public function testNoImageStyles(): void {
    $style_storage = $this->createMock(EntityStorageInterface::class);
    $style_storage->method('loadMultiple')->willReturn([]);

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')
      ->with('image_style')
      ->willReturn($style_storage);

    $service = new MediaAlbumAvDerivativesMaintenance($entity_type_manager);
    $stats = $service->regenerateAll();

    $this->assertSame(0, $stats['styles_count']);
    $this->assertSame(0, $stats['albums_scanned']);
    $this->assertSame(0, $stats['derivatives_generated']);
  }

}
