<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Unit\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\media_album_av\Service\AlbumConfigService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the AlbumConfigService.
 *
 * The service is a thin, side-effect free wrapper around
 * media_album_av.settings. Each getter must:
 * - return the configured value when set;
 * - fall back to a documented default when missing/empty.
 *
 * @group media_album_av
 * @coversDefaultClass \Drupal\media_album_av\Service\AlbumConfigService
 */
class AlbumConfigServiceTest extends UnitTestCase {

  /**
   * Builds a service backed by a fake settings config.
   *
   * @param array $values
   *   Key => value map returned by the config object.
   *
   * @return \Drupal\media_album_av\Service\AlbumConfigService
   *   The service under test.
   */
  protected function buildService(array $values): AlbumConfigService {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(static fn ($key) => $values[$key] ?? NULL);

    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')
      ->with('media_album_av.settings')
      ->willReturn($config);

    return new AlbumConfigService($factory);
  }

  /**
   * Tests defaults when the config is empty.
   *
   * @covers ::getAlbumContentType
   * @covers ::getEventVocabulary
   * @covers ::getPreferredMediaDirectoryVocabulary
   * @covers ::getDateField
   * @covers ::getEventField
   * @covers ::getCaptionField
   * @covers ::getDirectoryField
   */
  public function testDefaults(): void {
    $service = $this->buildService([]);

    $this->assertSame('media_album_av', $service->getAlbumContentType());
    $this->assertNull($service->getEventVocabulary());
    $this->assertNull($service->getPreferredMediaDirectoryVocabulary());
    $this->assertSame('field_media_album_av_date', $service->getDateField());
    $this->assertSame('field_media_album_av_event', $service->getEventField());
    $this->assertSame('field_media_album_av_description', $service->getCaptionField());
    $this->assertSame('field_media_album_av_directory', $service->getDirectoryField());
  }

  /**
   * Tests configured values take precedence over defaults.
   *
   * @covers ::getAlbumContentType
   * @covers ::getEventVocabulary
   * @covers ::getPreferredMediaDirectoryVocabulary
   * @covers ::getDateField
   * @covers ::getEventField
   * @covers ::getCaptionField
   * @covers ::getDirectoryField
   */
  public function testConfiguredValues(): void {
    $service = $this->buildService([
      'album_content_type' => 'custom_album',
      'event_vocabulary' => 'custom_events',
      'prefered_media_directory' => 'folders',
      'date_field' => 'field_custom_date',
      'event_field' => 'field_custom_event',
      'caption_field' => 'field_custom_caption',
      'prefered_media_directory_field' => 'field_custom_dir',
    ]);

    $this->assertSame('custom_album', $service->getAlbumContentType());
    $this->assertSame('custom_events', $service->getEventVocabulary());
    $this->assertSame('folders', $service->getPreferredMediaDirectoryVocabulary());
    $this->assertSame('field_custom_date', $service->getDateField());
    $this->assertSame('field_custom_event', $service->getEventField());
    $this->assertSame('field_custom_caption', $service->getCaptionField());
    $this->assertSame('field_custom_dir', $service->getDirectoryField());
  }

  /**
   * Tests empty optional values are normalised to NULL.
   *
   * @covers ::getEventVocabulary
   * @covers ::getPreferredMediaDirectoryVocabulary
   */
  public function testEmptyOptionalValuesBecomeNull(): void {
    $service = $this->buildService([
      'event_vocabulary' => '',
      'prefered_media_directory' => '',
    ]);

    $this->assertNull($service->getEventVocabulary());
    $this->assertNull($service->getPreferredMediaDirectoryVocabulary());
  }

  /**
   * Tests that a NULL config value falls back to the documented default.
   *
   * @covers ::getAlbumContentType
   * @covers ::getDateField
   */
  public function testNullValuesFallBackToDefaults(): void {
    $service = $this->buildService([
      'album_content_type' => NULL,
      'date_field' => NULL,
    ]);

    $this->assertSame('media_album_av', $service->getAlbumContentType());
    $this->assertSame('field_media_album_av_date', $service->getDateField());
  }

}
