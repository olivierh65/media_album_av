<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;

/**
 * Kernel tests for the album-aware upload destination.
 *
 * Covers: per-album storage fields exist on the album content type, and the
 * AlbumStorageResolver drives the media_drop destination (scheme + album
 * directory) when an album context is provided.
 *
 * @group media_album_av
 */
class AlbumUploadDestinationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'node',
    'media',
    'file',
    'image',
    'taxonomy',
    'text',
    'options',
    'media_album_av_common',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('media');
    $this->installEntitySchema('file');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);

    NodeType::create([
      'type' => 'media_album_av',
      'title' => 'Media Album AV',
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_media_album_av_storage',
      'entity_type' => 'node',
      'type' => 'list_string',
      'cardinality' => 1,
      'settings' => [
        'allowed_values' => [
          'public' => 'Public',
          'private' => 'Private',
          'albumav' => 'Album S3',
        ],
      ],
    ])->save();

    FieldConfig::create([
      'field_name' => 'field_media_album_av_storage',
      'entity_type' => 'node',
      'bundle' => 'media_album_av',
      'label' => 'Storage location',
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_mav_thumbnail_storage',
      'entity_type' => 'node',
      'type' => 'list_string',
      'cardinality' => 1,
      'settings' => [
        'allowed_values' => [
          'local' => 'Local',
          's3' => 'S3',
        ],
      ],
    ])->save();

    FieldConfig::create([
      'field_name' => 'field_mav_thumbnail_storage',
      'entity_type' => 'node',
      'bundle' => 'media_album_av',
      'label' => 'Thumbnail storage',
    ])->save();
  }

  /**
   * Creates an album node with the given storage policy.
   */
  protected function createAlbum(?string $storage, ?string $thumbnail): Node {
    $node = Node::create([
      'type' => 'media_album_av',
      'title' => 'Album',
    ]);
    if ($storage !== NULL) {
      $node->set('field_media_album_av_storage', $storage);
    }
    if ($thumbnail !== NULL) {
      $node->set('field_mav_thumbnail_storage', $thumbnail);
    }
    $node->save();
    return $node;
  }

  /**
   * Tests the resolver honors the per-album fields.
   */
  public function testResolverHonoursAlbumFields(): void {
    $album = $this->createAlbum('public', 's3');

    $policy = \Drupal::service('media_album_av_common.album_storage_resolver')
      ->resolve($album->id());

    $this->assertSame((int) $album->id(), $policy['album_id']);
    $this->assertSame('public', $policy['scheme']);
    $this->assertSame('s3', $policy['thumbnail_storage']);
  }

  /**
   * Tests empty album fields fall back to the global settings.
   */
  public function testResolverFallsBackToGlobal(): void {
    $album = $this->createAlbum(NULL, NULL);

    $policy = \Drupal::service('media_album_av_common.album_storage_resolver')
      ->resolve($album->id());

    $this->assertSame('private', $policy['scheme']);
    $this->assertSame('local', $policy['thumbnail_storage']);
    $this->assertNull($policy['directory_tid']);
  }

}
