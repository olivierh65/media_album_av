<?php

namespace Drupal\Tests\media_album_av_phash\Unit\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\media_album_av_phash\Service\PerceptualHashService;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests the perceptual hash service helpers.
 *
 * @coversDefaultClass \Drupal\media_album_av_phash\Service\PerceptualHashService
 * @group media_album_av_phash
 */
class PerceptualHashServiceTest extends UnitTestCase {

  /**
   * Builds a service with mocked dependencies.
   */
  protected function createService(): PerceptualHashService {
    return new PerceptualHashService(
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(FileSystemInterface::class),
      $this->createMock(LoggerInterface::class),
    );
  }

  /**
   * @covers ::hammingDistanceHex
   */
  public function testHammingDistanceHex(): void {
    $this->assertSame(0, PerceptualHashService::hammingDistanceHex('0000000000000000', '0000000000000000'));
    $this->assertSame(64, PerceptualHashService::hammingDistanceHex('0000000000000000', 'ffffffffffffffff'));
    $this->assertSame(1, PerceptualHashService::hammingDistanceHex('0000000000000000', '8000000000000000'));
    $this->assertSame(8, PerceptualHashService::hammingDistanceHex('FF00000000000000', '0000000000000000'));
    $this->assertSame(PHP_INT_MAX, PerceptualHashService::hammingDistanceHex('', '0000000000000000'));
    $this->assertSame(PHP_INT_MAX, PerceptualHashService::hammingDistanceHex('zzzz', '0000000000000000'));
  }

  /**
   * @covers ::orderIdsBySimilarity
   */
  public function testOrderIdsBySimilarityChain(): void {
    $service = $this->createService();
    $hashes = [
      1 => '0000000000000000',
      2 => 'ffffffffffffffff',
      3 => '0000000000000001',
      4 => NULL,
    ];
    $ordered = $service->orderIdsBySimilarity($hashes, [1, 2, 3, 4]);
    // Start at 1, nearest is 3 (distance 1), then 2; 4 has no hash: last.
    $this->assertSame([1, 3, 2, 4], $ordered);
  }

  /**
   * @covers ::orderIdsBySimilarity
   */
  public function testOrderIdsBySimilarityStartsAtFirstHashed(): void {
    $service = $this->createService();
    $hashes = [
      1 => NULL,
      2 => 'ffffffffffffffff',
      3 => '0000000000000000',
    ];
    $ordered = $service->orderIdsBySimilarity($hashes, [1, 2, 3]);
    $this->assertSame([2, 3, 1], $ordered);
  }

  /**
   * @covers ::clusterIdsBySimilarity
   */
  public function testClusterIdsBySimilarity(): void {
    $service = $this->createService();
    $hashes = [
      1 => '0000000000000000',
      2 => 'ffffffffffffffff',
      3 => '0000000000000001',
      4 => 'fffffffffffffffe',
      5 => NULL,
      6 => '5555555555555555',
    ];
    $clusters = $service->clusterIdsBySimilarity($hashes, [1, 2, 3, 4, 5, 6], 10);
    // Two pairs (distance 1) numbered by first appearance; 5 has no hash,
    // 6 is unique: neither is clustered.
    $this->assertSame([
      ['number' => 1, 'ids' => [1, 3]],
      ['number' => 2, 'ids' => [2, 4]],
    ], $clusters);
  }

  /**
   * @covers ::clusterIdsBySimilarity
   */
  public function testClusterIdsBySimilarityChainsAndThreshold(): void {
    $service = $this->createService();
    // 1~2 (1 bit), 2~3 (1 bit) but 1~3 (2 bits): threshold 1 still chains
    // them into one cluster; threshold 0 only keeps exact duplicates.
    $hashes = [
      1 => '0000000000000000',
      2 => '8000000000000000',
      3 => 'c000000000000000',
    ];
    $this->assertSame([['number' => 1, 'ids' => [1, 2, 3]]], $service->clusterIdsBySimilarity($hashes, [1, 2, 3], 1));
    $this->assertSame([], $service->clusterIdsBySimilarity($hashes, [1, 2, 3], 0));
  }

  /**
   * @covers ::findSimilarIds
   */
  public function testFindSimilarIds(): void {
    $service = $this->createService();
    $hashes = [
      1 => '0000000000000000',
      2 => 'ffffffffffffffff',
      3 => '0000000000000003',
      4 => '0000000000000001',
      5 => NULL,
    ];
    // Sorted by distance (1 before 2), target excluded, NULL ignored.
    $this->assertSame([4 => 1, 3 => 2], $service->findSimilarIds($hashes, 1, 10));
    $this->assertSame([], $service->findSimilarIds($hashes, 1, 0));
    $this->assertSame([], $service->findSimilarIds($hashes, 5, 10), 'Target without hash yields nothing.');
    $this->assertSame([3 => 62, 4 => 63, 1 => 64], $service->findSimilarIds($hashes, 2, 64));
  }

  /**
   * @covers ::hashLocalFile
   */
  public function testHashLocalFile(): void {
    if (!extension_loaded('gd')) {
      $this->markTestSkipped('GD extension required.');
    }
    $service = $this->createService();
    if (!$service->isAvailable()) {
      $this->markTestSkipped('intervention/imagehash not available.');
    }
    $makeImage = static function (array $rect) {
      $path = tempnam(sys_get_temp_dir(), 'phash_test_') . '.jpg';
      $img = imagecreatetruecolor(320, 240);
      $color = imagecolorallocate($img, 120, 80, 200);
      imagefilledrectangle($img, $rect[0], $rect[1], $rect[2], $rect[3], $color);
      imagejpeg($img, $path, 90);
      imagedestroy($img);
      return $path;
    };
    $a = $makeImage([30, 30, 180, 180]);
    $b = $makeImage([30, 30, 180, 180]);
    // Same colours but a different shape: grayscale gradients differ.
    $c = $makeImage([200, 160, 300, 220]);
    try {
      $hash_a = $service->hashLocalFile($a);
      $hash_b = $service->hashLocalFile($b);
      $hash_c = $service->hashLocalFile($c);
      $this->assertNotNull($hash_a);
      $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $hash_a);
      $this->assertSame($hash_a, $hash_b, 'Same image yields the same hash.');
      $this->assertSame(0, PerceptualHashService::hammingDistanceHex($hash_a, $hash_b));
      $this->assertNotSame($hash_a, $hash_c);
      $this->assertNull($service->hashLocalFile('/nonexistent/path.jpg'));
    }
    finally {
      @unlink($a);
      @unlink($b);
      @unlink($c);
    }
  }

}
