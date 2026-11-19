<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Unit\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\media_album_av\Service\ConfiguredFieldsService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the ConfiguredFieldsService.
 *
 * Covers the three supported storage formats for category/author fields:
 * - array format (["field_name" => ..., "autocreate" => ...]);
 * - legacy string format;
 * - missing config (defaults).
 *
 * @group media_album_av
 * @coversDefaultClass \Drupal\media_album_av\Service\ConfiguredFieldsService
 */
class ConfiguredFieldsServiceTest extends UnitTestCase {

  /**
   * Builds a service backed by a fake settings config.
   */
  protected function buildService(array $values): ConfiguredFieldsService {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(static fn ($key) => $values[$key] ?? NULL);

    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')
      ->with('media_album_av.settings')
      ->willReturn($config);

    return new ConfiguredFieldsService($factory);
  }

  /**
   * Tests the array storage format.
   *
   * @covers ::getCategoryField
   * @covers ::getCategoryFieldConfig
   * @covers ::getAuthorField
   * @covers ::isCategoryAutocreateEnabled
   */
  public function testArrayFormat(): void {
    $service = $this->buildService([
      'category_fields' => [
        'media_album_av_photo' => [
          'field_name' => 'field_photo_cat',
          'autocreate' => TRUE,
        ],
      ],
      'author_fields' => [
        'media_album_av_photo' => ['field_name' => 'field_photo_author'],
      ],
    ]);

    $this->assertSame('field_photo_cat', $service->getCategoryField('media_album_av_photo'));
    $this->assertSame([
      'field_name' => 'field_photo_cat',
      'autocreate' => TRUE,
    ], $service->getCategoryFieldConfig('media_album_av_photo'));
    $this->assertSame('field_photo_author', $service->getAuthorField('media_album_av_photo'));
    $this->assertTrue($service->isCategoryAutocreateEnabled('media_album_av_photo'));
  }

  /**
   * Tests the legacy string storage format.
   *
   * @covers ::getCategoryField
   * @covers ::getCategoryFieldConfig
   * @covers ::getAuthorField
   * @covers ::isCategoryAutocreateEnabled
   */
  public function testLegacyStringFormat(): void {
    $service = $this->buildService([
      'category_fields' => ['media_album_av_video' => 'field_legacy_cat'],
      'author_fields' => ['media_album_av_video' => 'field_legacy_author'],
    ]);

    $this->assertSame('field_legacy_cat', $service->getCategoryField('media_album_av_video'));
    $this->assertSame([
      'field_name' => 'field_legacy_cat',
      'autocreate' => FALSE,
    ], $service->getCategoryFieldConfig('media_album_av_video'));
    $this->assertSame('field_legacy_author', $service->getAuthorField('media_album_av_video'));
    // Legacy format carries no autocreate flag.
    $this->assertFalse($service->isCategoryAutocreateEnabled('media_album_av_video'));
  }

  /**
   * Tests defaults for the two known media types.
   *
   * @covers ::getCategoryField
   * @covers ::getCategoryFieldConfig
   * @covers ::getAuthorField
   */
  public function testDefaultsForKnownTypes(): void {
    $service = $this->buildService([]);

    $this->assertSame('field_media_album_av_category', $service->getCategoryField('media_album_av_photo'));
    $this->assertSame('field_media_album_av_category', $service->getCategoryField('media_album_av_video'));
    $this->assertSame('field_media_album_av_author', $service->getAuthorField('media_album_av_photo'));
    $this->assertSame('field_media_album_av_author', $service->getAuthorField('media_album_av_video'));
    $this->assertSame([
      'field_name' => 'field_media_album_av_category',
      'autocreate' => FALSE,
    ], $service->getCategoryFieldConfig('media_album_av_photo'));
  }

  /**
   * Tests unknown media types return NULL.
   *
   * @covers ::getCategoryField
   * @covers ::getCategoryFieldConfig
   * @covers ::getAuthorField
   * @covers ::isCategoryAutocreateEnabled
   */
  public function testUnknownMediaType(): void {
    $service = $this->buildService([]);

    $this->assertNull($service->getCategoryField('unknown_bundle'));
    $this->assertNull($service->getCategoryFieldConfig('unknown_bundle'));
    $this->assertNull($service->getAuthorField('unknown_bundle'));
    $this->assertFalse($service->isCategoryAutocreateEnabled('unknown_bundle'));
  }

  /**
   * Tests the array format without explicit autocreate defaults to FALSE.
   *
   * @covers ::isCategoryAutocreateEnabled
   */
  public function testAutocreateDefaultsToFalse(): void {
    $service = $this->buildService([
      'category_fields' => [
        'media_album_av_photo' => ['field_name' => 'field_photo_cat'],
      ],
    ]);

    $this->assertFalse($service->isCategoryAutocreateEnabled('media_album_av_photo'));
  }

}
