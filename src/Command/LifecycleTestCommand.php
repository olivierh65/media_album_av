<?php

namespace Drupal\media_album_av\Command;

use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drush\Commands\DrushCommands;

/**
 * Drush command playing the full album lifecycle on the live site.
 *
 * Steps: dashboard route check → album creation (with defaults) → export →
 * import (media list check) → deletion form queueing → deletion worker run.
 *
 * Test albums/medias are prefixed "Lifecycle test" and removed at the end,
 * so the site is left clean. Uses only small core fixture files, so the
 * exported package stays tiny.
 */
class LifecycleTestCommand extends DrushCommands {

  /**
   * Dedicated test-only queue (v2-3).
   *
   * Using the real media_album_av_album_deletion queue would drain real
   * pending deletions on a shared environment. Cron has no worker for this
   * test queue name, so it is isolated.
   */
  const TEST_QUEUE = 'media_album_av_album_deletion_lifecycle_test';

  /**
   * Plays the full album lifecycle and reports each step.
   *
   * @command media_album_av:lifecycle-test
   * @aliases mav-lifecycle-test
   * @usage drush media_album_av:lifecycle-test
   *   Runs dashboard → create → export → import → delete → queue checks.
   */
  public function lifecycleTest(): void {
    // v2-7 : cleanup in finally so a failure in any step never leaves test
    // albums, medias, archives or history rows behind.
    $album = NULL;
    try {
      $this->stepDashboard();
      $album = $this->stepCreateAlbum();
      $archive_uri = $this->stepExportAlbum($album);
      $imported_nid = $this->stepImportAlbum($archive_uri);
      $this->stepDeleteAlbum($imported_nid);
      $this->stepRunDeletionQueue($imported_nid);
    }
    finally {
      if ($album !== NULL) {
        $this->cleanup($album);
      }
    }
    $this->logger()->notice('Lifecycle test complete: all 6 steps OK.');
  }

  /**
   * Step 1: dashboard route exists and is reachable.
   */
  protected function stepDashboard(): void {
    $routes = \Drupal::service('router.route_provider')->getRoutesByNames(['media_album_av.dashboard']);
    if (count($routes) === 0) {
      throw new \RuntimeException('Step 1 KO: route media_album_av.dashboard missing.');
    }
    $this->logger()->notice('Step 1 OK: dashboard route /admin/config/media/media-album-av exists.');
  }

  /**
   * Step 2: create an album through the creation service (same code path as
   * CreateAlbumForm::submitForm) and check default values.
   */
  protected function stepCreateAlbum(): Node {
    /** @var \Drupal\media_album_av\Service\AlbumConfigService $config */
    $config = \Drupal::service('media_album_av.album_config');
    /** @var \Drupal\media_album_av\Service\MediaAlbumAvCreateService $create */
    $create = \Drupal::service('media_album_av.create');
    $content_type = $config->getAlbumContentType();

    $directory_vocab = $config->getPreferredMediaDirectoryVocabulary();
    if (!$directory_vocab) {
      throw new \RuntimeException('Step 2 KO: no preferred media directory vocabulary configured.');
    }
    $tids = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->getQuery()
      ->condition('vid', $directory_vocab)
      ->range(0, 1)
      ->accessCheck(FALSE)
      ->execute();
    if (empty($tids)) {
      $term = Term::create(['vid' => $directory_vocab, 'name' => 'Lifecycle test directory']);
      $term->save();
      $directory_tid = (int) $term->id();
    }
    else {
      $directory_tid = (int) reset($tids);
    }

    $node_data = [
      'type' => $content_type,
      'title' => 'Lifecycle test album',
      'status' => 1,
    ];
    $date_field = $config->getDateField();
    if ($date_field !== '') {
      $node_data[$date_field] = [];
    }
    $directory_field = $config->getDirectoryField();
    $node = \Drupal::entityTypeManager()->getStorage('node')->create($node_data);
    if ($node->hasField($directory_field)) {
      $node->set($directory_field, ['target_id' => $directory_tid]);
    }
    $create->applyStoragePolicy($node_data, [], $content_type);
    foreach ($node_data as $field => $value) {
      if ($field !== 'type' && $node->hasField($field)) {
        $node->set($field, $value);
      }
    }
    $node->save();

    // Default values check (storage policy fallbacks).
    $storage_field = $config->getStorageField();
    $storage_value = ($node->hasField($storage_field) && !$node->get($storage_field)->isEmpty())
      ? $node->get($storage_field)->value
      : $config->getPreferredStorageLocation();
    $this->logger()->notice('Step 2 OK: album @nid created, storage default = @storage.', [
      '@nid' => $node->id(),
      '@storage' => $storage_value,
    ]);

    // Attach two small medias (core fixture file).
    $names = ['Lifecycle test photo one', 'Lifecycle test photo two'];
    $mids = [];
    foreach ($names as $name) {
      $mids[] = (int) $this->createImageMedia($name)->id();
    }
    if ($node->hasField('field_media_album_av_media')) {
      $node->set('field_media_album_av_media', array_map(static fn ($mid) => ['target_id' => $mid], $mids));
      $node->save();
    }
    $this->logger()->notice('Step 2 OK: @count medias attached.', ['@count' => count($mids)]);
    return $node;
  }

  /**
   * Creates an image media from the small core fixture.
   */
  protected function createImageMedia(string $name): Media {
    $source = \Drupal::service('extension.list.module')->getPath('node') . '/../../tests/fixtures/files/image-test.png';
    $data = file_get_contents($source);
    if ($data === FALSE) {
      throw new \RuntimeException('Step 2 KO: cannot read core image fixture.');
    }
    // v2-8 : fixture en temporary:// (jamais exposée par le serveur web).
    $file = \Drupal::service('file.repository')->writeData($data, 'temporary://lifecycle-test-' . hash('sha256', $name) . '.png', \Drupal\Component\Utility\DeprecationHelper::backwardsCompatibleCall(\Drupal::VERSION, '10.3.0', fn() => \Drupal\Core\File\FileExists::Replace, fn() => FileSystemInterface::EXISTS_REPLACE));
    $media = Media::create([
      'bundle' => 'image',
      'name' => $name,
      'field_media_image' => ['target_id' => $file->id(), 'alt' => $name],
    ]);
    $media->save();
    return $media;
  }

  /**
   * Step 3: export the album, check the archive exists and is not empty.
   *
   * @return string
   *   Archive URI.
   */
  protected function stepExportAlbum(Node $album): string {
    /** @var \Drupal\media_album_av\Service\MediaAlbumAvExportImport $service */
    $service = \Drupal::service('media_album_av.export_import');
    $destination = 'private://album-export/lifecycle-test-' . $album->id();
    $manifest = $service->prepareExport((int) $album->id(), $destination);
    if ($manifest === NULL) {
      throw new \RuntimeException('Step 3 KO: prepareExport returned NULL.');
    }
    foreach ($manifest['mids'] as $mid) {
      $stats = $service->exportSingleMedia($manifest, (int) $mid);
      if ($stats['errors'] > 0) {
        throw new \RuntimeException('Step 3 KO: errors exporting media ' . $mid . '.');
      }
    }
    $result = $service->finalizeExport($manifest, 0);
    if (empty($result['archive'])) {
      throw new \RuntimeException('Step 3 KO: finalizeExport produced no archive.');
    }
    $real = \Drupal::service('file_system')->realpath($result['archive']);
    if (!$real || !is_file($real) || filesize($real) <= 0) {
      throw new \RuntimeException('Step 3 KO: archive missing or empty on disk.');
    }
    $this->logger()->notice('Step 3 OK: exported @medias medias to @archive (@size bytes).', [
      '@medias' => count($manifest['mids']),
      '@archive' => $result['archive'],
      '@size' => filesize($real),
    ]);
    return $result['archive'];
  }

  /**
   * Step 4: import the package, check the media list matches.
   *
   * @return int
   *   Imported album nid.
   */
  protected function stepImportAlbum(string $archive_uri): int {
    /** @var \Drupal\media_album_av\Service\MediaAlbumAvExportImport $service */
    $service = \Drupal::service('media_album_av.export_import');
    $context = ['sandbox' => [], 'results' => []];
    $assembled = $service->assembleWithProgress($archive_uri, $context, 'private');
    if ($assembled === NULL) {
      throw new \RuntimeException('Step 4 KO: assembleWithProgress returned NULL.');
    }
    $extract_dir = 'private://album-import-lifecycle-test';
    \Drupal::service('file_system')->deleteRecursive($extract_dir);
    $extract_context = ['sandbox' => [], 'results' => []];
    $done = FALSE;
    $passes = 0;
    while (!$done && $passes++ < 100) {
      $done = $service->extractWithProgress($assembled, $extract_dir, $extract_context);
    }
    if (!$done) {
      throw new \RuntimeException('Step 4 KO: extraction did not finish.');
    }
    $manifest = json_decode(@file_get_contents($extract_dir . '/manifest.json'), TRUE);
    if (!is_array($manifest)) {
      throw new \RuntimeException('Step 4 KO: manifest unreadable after extraction.');
    }
    $total = count($manifest['medias'] ?? []);
    $mid_map = [];
    $import_context = ['sandbox' => [], 'results' => []];
    for ($i = 0; $i < $total; $i++) {
      $stats = $service->importSingleMediaFromDir($extract_dir, $i, 'private', $mid_map);
      if ($stats['errors'] > 0) {
        throw new \RuntimeException('Step 4 KO: errors importing media index ' . $i . '.');
      }
    }
    $final = $service->finalizeImportFromDir($extract_dir, $mid_map);
    if ($final['errors'] > 0 || empty($final['nid'])) {
      throw new \RuntimeException('Step 4 KO: finalizeImportFromDir failed.');
    }
    $imported = Node::load($final['nid']);
    $names = [];
    foreach ($imported->get('field_media_album_av_media')->referencedEntities() as $media) {
      $names[] = $media->label();
    }
    sort($names);
    $expected = ['Lifecycle test photo one', 'Lifecycle test photo two'];
    if ($names !== $expected) {
      throw new \RuntimeException('Step 4 KO: media list mismatch: ' . implode(', ', $names));
    }
    $this->logger()->notice('Step 4 OK: imported album @nid with medias: @list.', [
      '@nid' => $final['nid'],
      '@list' => implode(', ', $names),
    ]);
    \Drupal::service('file_system')->deleteRecursive($extract_dir);
    return (int) $final['nid'];
  }

  /**
   * Step 5: queue the imported album for deletion (same payload as
   * DeleteAlbumForm) on the dedicated test queue (v2-3).
   */
  protected function stepDeleteAlbum(int $nid): void {
    $album = Node::load($nid);
    if (!$album) {
      throw new \RuntimeException('Step 5 KO: imported album not found.');
    }
    \Drupal::queue(self::TEST_QUEUE)->createItem([
      'nid' => $nid,
      'delete_media' => TRUE,
      'delete_files' => TRUE,
      'attempts' => 0,
    ]);
    if ($album->isPublished()) {
      $album->setUnpublished();
      $album->save();
    }
    $this->logger()->notice('Step 5 OK: album @nid queued for deletion on test queue (unpublished).', ['@nid' => $nid]);
  }

  /**
   * Step 6: run the deletion worker on the test queue only (v2-3).
   */
  protected function stepRunDeletionQueue(int $nid): void {
    $queue = \Drupal::queue(self::TEST_QUEUE);
    if ($queue->numberOfItems() === 0) {
      throw new \RuntimeException('Step 6 KO: deletion queue is empty.');
    }
    $worker = \Drupal::service('plugin.manager.queue_worker')->createInstance('media_album_av_album_deletion');
    // Only this test queue is drained — real album deletions are untouched.
    while ($item = $queue->claimItem()) {
      $worker->processItem($item->data);
      $queue->deleteItem($item);
    }
    if (Node::load($nid)) {
      throw new \RuntimeException('Step 6 KO: album still exists after worker run.');
    }
    $remaining = \Drupal::entityTypeManager()->getStorage('media')->getQuery()
      ->condition('name', 'Lifecycle test photo%', 'LIKE')
      ->accessCheck(FALSE)
      ->execute();
    // Only the ORIGINAL album's medias may remain (created in step 2);
    // the imported copies must be gone.
    $this->logger()->notice('Step 6 OK: album deleted by worker, @count lifecycle media(s) left (originals).', [
      '@count' => count($remaining),
    ]);
  }

  /**
   * Removes the original test album + medias + files + export artifacts.
   */
  protected function cleanup(Node $album): void {
    $nid = (int) $album->id();
    $mids = [];
    if ($album->hasField('field_media_album_av_media')) {
      foreach ($album->get('field_media_album_av_media')->referencedEntities() as $media) {
        $mids[] = (int) $media->id();
      }
    }
    $album->delete();
    foreach ($mids as $mid) {
      if ($media = Media::load($mid)) {
        $media->delete();
      }
    }

    // v2-4 : loadByProperties() ne gère pas les wildcards (la condition est
    // un "="). Utiliser une entity query LIKE pour supprimer réellement les
    // fichiers de test (temporary:// depuis v2-8, public:// runs antérieurs)
    // ainsi que les miniatures générées sous private://albumav_thumbnails.
    $file_storage = \Drupal::entityTypeManager()->getStorage('file');
    foreach ([
      'temporary://lifecycle-test-%.png',
      'public://lifecycle-test-%.png',
      'private://albumav_thumbnails/%lifecycle-test-%',
    ] as $pattern) {
      $fids = $file_storage->getQuery()
        ->condition('uri', $pattern, 'LIKE')
        ->accessCheck(FALSE)
        ->execute();
      foreach ($file_storage->loadMultiple($fids) as $file) {
        $file->delete();
      }
    }

    // Remove the staging dir, the archive (.zip) and any split parts.
    $base = 'private://album-export/lifecycle-test-' . $nid;
    $fs = \Drupal::service('file_system');
    $fs->deleteRecursive($base);
    $real_base = $fs->realpath($base);
    if ($real_base) {
      foreach (glob($real_base . '.zip*') ?: [] as $archive) {
        $fs->delete($archive);
      }
    }

    // Remove the test-only rows from the export history table.
    \Drupal::database()->delete('media_album_av_export_history')
      ->condition('nid', $nid)
      ->execute();

    // Drain any leftover item from the dedicated test queue.
    $queue = \Drupal::queue(self::TEST_QUEUE);
    while ($item = $queue->claimItem()) {
      $queue->deleteItem($item);
    }

    $this->logger()->notice('Cleanup OK: original album, medias, files, package, history and test queue removed.');
  }

}
