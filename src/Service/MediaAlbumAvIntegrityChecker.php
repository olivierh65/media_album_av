<?php

namespace Drupal\media_album_av\Service;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\node\Entity\Node;

/**
 * Detects broken album references and missing media files.
 *
 * File existence is delegated to MediaAlbumAvFileInspector so the integrity
 * check uses the same S3-aware verification as the "Check References" page
 * (s3fs' metadata cache cannot be trusted).
 */
class MediaAlbumAvIntegrityChecker {

  use StringTranslationTrait;

  /**
   * The file inspector.
   */
  protected MediaAlbumAvFileInspector $fileInspector;

  /**
   * Constructs the integrity checker.
   */
  public function __construct(MediaAlbumAvFileInspector $file_inspector) {
    $this->fileInspector = $file_inspector;
  }

  /**
   * Vérifie les albums et retourne les problèmes.
   *
   * For each album, the result contains:
   * - title/nid: album label and id;
   * - broken: media ids that no longer exist;
   * - no_file: media without any source file;
   * - missing_files: media whose source file is absent from storage;
   * - items: flat list of problem rows ready for display.
   */
  public function check(): array {
    $issues = [];

    $nids = \Drupal::entityQuery('node')
      ->condition('type', 'media_album_av')
      ->accessCheck(FALSE)
      ->execute();

    $media_storage = \Drupal::entityTypeManager()->getStorage('media');

    foreach ($nids as $nid) {
      $node = Node::load($nid);
      if (!$node || !$node->hasField('field_media_album_av_media')) {
        continue;
      }

      $broken = [];
      $no_file = [];
      $missing_files = [];
      $items = [];

      foreach ($node->get('field_media_album_av_media') as $field_item) {
        $media_id = $field_item->target_id;
        $media = $media_storage->load($media_id);

        if (!$media) {
          $broken[$media_id] = $media_id;
          $items[] = [
            'media_id' => $media_id,
            'media_name' => $this->t('Unknown (ID: @id)', ['@id' => $media_id]),
            'media_path' => '',
            'problem' => 'broken_reference',
            'file_name' => '',
            'file_uri' => '',
            'file_size' => '',
            'changed' => NULL,
          ];
          continue;
        }

        $media_path = $this->fileInspector->getMediaPath($media);
        $files = $this->fileInspector->getSourceFiles($media);

        if (!$files) {
          $no_file[$media_id] = [
            'media_id' => $media_id,
            'media_name' => $media->label(),
            'media_path' => $media_path,
            'changed' => $media->getChangedTime(),
          ];
          $items[] = [
            'media_id' => $media_id,
            'media_name' => $media->label(),
            'media_path' => $media_path,
            'problem' => 'no_file',
            'file_name' => '',
            'file_uri' => '',
            'file_size' => '',
            'changed' => $media->getChangedTime(),
          ];
          continue;
        }

        foreach ($files as $file) {
          if ($file['exists']) {
            continue;
          }
          $missing_files[$media_id]['media_id'] = $media_id;
          $missing_files[$media_id]['media_name'] = $media->label();
          $missing_files[$media_id]['media_path'] = $media_path;
          $missing_files[$media_id]['changed'] = $media->getChangedTime();
          $missing_files[$media_id]['files'][] = $file;

          $items[] = [
            'media_id' => $media_id,
            'media_name' => $media->label(),
            'media_path' => $media_path,
            'problem' => 'missing_file',
            'file_name' => $file['filename'],
            'file_uri' => $file['uri'],
            'file_size' => $file['size'],
            'changed' => $media->getChangedTime(),
          ];
        }
      }

      if ($items) {
        $issues[$nid] = [
          'title' => $node->label(),
          'nid' => $nid,
          'broken' => array_values($broken),
          'no_file' => array_values($no_file),
          'missing_files' => array_values($missing_files),
          'items' => $items,
        ];
      }
    }

    return $issues;
  }

  /**
   * Répare les références cassées.
   *
   * @param array $nids
   *   Album ids to repair (all when empty).
   * @param bool $remove_missing_files
   *   Also remove references to media whose file is missing or absent.
   *
   * @return array
   *   Counters: albums, broken, missing, total.
   */
  public function repair(array $nids = [], bool $remove_missing_files = FALSE): array {
    $stats = [
      'albums' => 0,
      'broken' => 0,
      'missing' => 0,
      'total' => 0,
    ];

    $issues = $this->check();

    foreach ($issues as $nid => $data) {
      if ($nids && !in_array($nid, $nids)) {
        continue;
      }

      // Always drop references to non-existent media entities.
      $remove_broken = array_flip($data['broken']);
      // Optionally drop media whose source file is gone/missing.
      $remove_missing = [];
      if ($remove_missing_files) {
        foreach ($data['no_file'] as $info) {
          $remove_missing[$info['media_id']] = TRUE;
        }
        foreach ($data['missing_files'] as $info) {
          $remove_missing[$info['media_id']] = TRUE;
        }
      }

      if (!$remove_broken && !$remove_missing) {
        continue;
      }

      $node = Node::load($nid);
      if (!$node) {
        continue;
      }

      $clean = [];
      $removed_broken = 0;
      $removed_missing = 0;
      foreach ($node->get('field_media_album_av_media') as $field_item) {
        $media_id = $field_item->target_id;
        if (isset($remove_broken[$media_id])) {
          $removed_broken++;
          continue;
        }
        if (isset($remove_missing[$media_id])) {
          $removed_missing++;
          continue;
        }
        $clean[] = $field_item->getValue();
      }

      $removed = $removed_broken + $removed_missing;
      if ($removed === 0) {
        continue;
      }

      $node->set('field_media_album_av_media', $clean);
      $node->save();

      $stats['albums']++;
      $stats['broken'] += $removed_broken;
      $stats['missing'] += $removed_missing;
      $stats['total'] += $removed;
    }

    return $stats;
  }

}
