<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Unit\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\media_album_av\Form\MediaAlbumAvSettingsForm;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the taxonomy field default helper (BUG-1 regression net).
 *
 * BUG-1 corrupted config keys through PHP operator precedence:
 * $config->get(...) . '|' . $media_type_id ?? $fallback . '|' . ...
 * evaluated as (... . ...) ?? (...), producing '|media_type_id' when the
 * config value was NULL. defaultTaxonomyField() resolves the fallback
 * explicitly; this test locks that behavior.
 *
 * @group media_album_av
 * @coversDefaultClass \Drupal\media_album_av\Form\MediaAlbumAvSettingsForm
 */
class MediaAlbumAvSettingsFormTest extends UnitTestCase {

  /**
   * Builds the form with a fake settings config.
   *
   * @param array $values
   *   media_album_av.settings values.
   *
   * @return \Drupal\media_album_av\Form\MediaAlbumAvSettingsForm
   *   The form under test.
   */
  protected function buildForm(array $values): MediaAlbumAvSettingsForm {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(static fn ($key) => $values[$key] ?? NULL);

    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')
      ->with('media_album_av.settings')
      ->willReturn($config);
    $factory->method('getEditable')
      ->willReturn($config);

    $form = new MediaAlbumAvSettingsForm(
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(EntityFieldManagerInterface::class)
    );

    $property = new \ReflectionProperty(\Drupal\Core\Form\ConfigFormBase::class, 'configFactory');
    $property->setAccessible(TRUE);
    $property->setValue($form, $factory);

    $container = new ContainerBuilder();
    $translation = $this->createMock(TranslationInterface::class);
    $translation->method('translate')
      ->willReturnCallback(static fn ($string, array $args = []) => $string);
    $container->set('string_translation', $translation);
    \Drupal::setContainer($container);

    return $form;
  }

  /**
   * Calls the private defaultTaxonomyField() helper.
   */
  protected function callHelper(MediaAlbumAvSettingsForm $form, string $group, string $media_type_id, string $default_field): string {
    $method = new \ReflectionMethod(MediaAlbumAvSettingsForm::class, 'defaultTaxonomyField');
    $method->setAccessible(TRUE);
    return $method->invoke($form, $group, $media_type_id, $default_field);
  }

  /**
   * Configured value wins, suffixed with the media type ID.
   *
   * @covers ::defaultTaxonomyField
   */
  public function testConfiguredValue(): void {
    $form = $this->buildForm(['author_fields.photo.field_name' => 'field_author']);
    $this->assertSame('field_author|photo', $this->callHelper($form, 'author_fields', 'photo', 'field_default'));
  }

  /**
   * NULL config falls back to the default (BUG-1: used to yield '|photo').
   *
   * @covers ::defaultTaxonomyField
   */
  public function testNullConfigFallsBack(): void {
    $form = $this->buildForm([]);
    $this->assertSame('field_default|photo', $this->callHelper($form, 'author_fields', 'photo', 'field_default'));
  }

  /**
   * Empty default yields an empty string, never a bare '|photo' key.
   *
   * @covers ::defaultTaxonomyField
   */
  public function testEmptyDefaultYieldsEmpty(): void {
    $form = $this->buildForm([]);
    $this->assertSame('', $this->callHelper($form, 'author_fields', 'photo', ''));
  }

}
