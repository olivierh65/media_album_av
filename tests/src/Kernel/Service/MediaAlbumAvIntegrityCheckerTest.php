<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Kernel\Service;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media_album_av\Service\MediaAlbumAvFileInspector;
use Drupal\media_album_av\Service\MediaAlbumAvIntegrityChecker;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\s3fs\S3fsServiceInterface;

/**
 * Kernel tests for the album integrity checker.
 *
 * Covers the "Check / Repair references" feature: broken media references
 * must be detected and removable, and safe albums must stay untouched.
 *
 * @group media_album_av
 * @coversDefaultClass \Drupal\media_album_av\Service\MediaAlbumAvIntegrityChecker
 */
class MediaAlbumAvIntegrityCheckerTest extends KernelTestBase {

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
  ];

  /**
   * The checker under test.
   *
   * @var \Drupal\media_album_av\Service\MediaAlbumAvIntegrityChecker
   */
  protected MediaAlbumAvIntegrityChecker $checker;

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
      'name' => 'Media Album AV',
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_media_album_av_media',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => 'media'],
    ])->save();

    FieldConfig::create([
      'field_name' => 'field_media_album_av_media',
      'entity_type' => 'node',
      'bundle' => 'media_album_av',
      'label' => 'Media',
    ])->save();

    $this->checker = new MediaAlbumAvIntegrityChecker(
      new MediaAlbumAvFileInspector(
        \Drupal::entityTypeManager(),
        \Drupal::service('stream_wrapper_manager'),
        \Drupal::configFactory(),
        \Drupal::service('logger.factory'),
        $this->createMock(S3fsServiceInterface::class),
      )
    );
  }

  /**
   * Creates an album node referencing the given media ids.
   */
  protected function createAlbum(array $target_ids, string $title = 'Album'): Node {
    $node = Node::create([
      'type' => 'media_album_av',
      'title' => $title,
    ]);
    $values = [];
    foreach ($target_ids as $target_id) {
      $values[] = ['target_id' => $target_id];
    }
    $node->set('field_media_album_av_media', $values);
    $node->save();
    return $node;
  }

  /**
   * Tests broken references are detected.
   *
   * @covers ::check
   */
  public function testCheckDetectsBrokenReferences(): void {
    $node = $this->createAlbum([999999, 888888], 'Broken album');

    $issues = $this->checker->check();

    $this->assertArrayHasKey($node->id(), $issues);
    $issue = $issues[$node->id()];
    $this->assertSame(['999999', '888888'], $issue['broken']);
    $this->assertCount(2, $issue['items']);
    $this->assertSame('broken_reference', $issue['items'][0]['problem']);
    $this->assertSame('999999', $issue['items'][0]['media_id']);
  }

  /**
   * Tests a clean album produces no issue.
   *
   * @covers ::check
   */
  public function testCheckIgnoresEmptyAlbum(): void {
    $this->createAlbum([], 'Empty album');

    $this->assertSame([], $this->checker->check());
  }

  /**
   * Tests repair removes broken references.
   *
   * @covers ::repair
   */
  public function testRepairRemovesBrokenReferences(): void {
    $node = $this->createAlbum([999999, 888888]);

    $stats = $this->checker->repair([$node->id()]);

    $this->assertSame([
      'albums' => 1,
      'broken' => 2,
      'missing' => 0,
      'total' => 2,
    ], $stats);

    $reloaded = Node::load($node->id());
    $this->assertTrue($reloaded->get('field_media_album_av_media')->isEmpty());
    // Nothing left to report.
    $this->assertSame([], $this->checker->check());
  }

  /**
   * Tests repair restricted to a subset of albums.
   *
   * @covers ::repair
   */
  public function testRepairHonoursNidFilter(): void {
    $first = $this->createAlbum([111111], 'First');
    $second = $this->createAlbum([222222], 'Second');

    $stats = $this->checker->repair([$first->id()]);

    $this->assertSame(1, $stats['albums']);
    $this->assertTrue(Node::load($first->id())->get('field_media_album_av_media')->isEmpty());
    // The second album is untouched.
    $this->assertFalse(Node::load($second->id())->get('field_media_album_av_media')->isEmpty());
  }

}
