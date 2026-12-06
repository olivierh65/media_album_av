<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;

/**
 * Verifies every album has its storage location fields filled.
 *
 * Albums created before the storage fields existed (or via a path that
 * skipped CreateAlbumForm) end up with empty storage_location /
 * thumbnail_storage values, which breaks derivative generation routing.
 *
 * @group media_album_av
 */
class AlbumStorageFieldsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'user',
    'field',
    'text',
    'options',
    'media_album_av',
    'media_album_av_common',
  ];

  /**
   * Lists albums missing storage configuration.
   *
   * @return array
   *   Array of ['nid' => ..., 'title' => ..., 'missing' => [...]] entries.
   */
  public static function findAlbumsWithMissingStorage(): array {
    $missing = [];
    $nids = \Drupal::entityQuery('node')
      ->condition('type', 'media_album_av')
      ->condition('status', 1)
      ->accessCheck(FALSE)
      ->execute();
    if (empty($nids)) {
      return $missing;
    }

    /** @var \Drupal\media_album_av\Service\AlbumConfigService $config */
    $config = \Drupal::service('media_album_av.album_config');
    $storage_field = $config->getStorageField();
    $thumbnail_field = $config->getThumbnailStorageField();

    $nodes = Node::loadMultiple($nids);
    foreach ($nodes as $node) {
      $empty = [];
      if (!$node->hasField($storage_field) || $node->get($storage_field)->isEmpty()) {
        $empty[] = $storage_field;
      }
      if (!$node->hasField($thumbnail_field) || $node->get($thumbnail_field)->isEmpty()) {
        $empty[] = $thumbnail_field;
      }
      if (!empty($empty)) {
        $missing[] = [
          'nid' => (int) $node->id(),
          'title' => $node->label(),
          'missing' => $empty,
        ];
      }
    }

    return $missing;
  }

  /**
   * Fails when any album misses its storage configuration.
   */
  public function testAllAlbumsHaveStorageConfigured(): void {
    $missing = self::findAlbumsWithMissingStorage();
    $details = array_map(static fn (array $row) => sprintf(
      'nid=%d "%s" missing: %s',
      $row['nid'],
      $row['title'],
      implode(', ', $row['missing'])
    ), $missing);

    $this->assertSame(
      [],
      $missing,
      "Albums with empty storage fields (likely created before the fields existed or outside CreateAlbumForm):\n" . implode("\n", $details)
    );
  }

}
