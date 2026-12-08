<?php

namespace Drupal\media_album_av\Plugin\QueueWorker;

use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Drupal\media\Entity\Media;
use Drupal\file\Entity\File;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;

/**
 * Queue worker for processing album deletion in background.
 *
 * @QueueWorker(
 *   id = "media_album_av_album_deletion",
 *   title = @Translation("Media Album AV Album Deletion"),
 *   cron = {"time" = 300}
 * )
 */
class AlbumDeletionWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  use StringTranslationTrait;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The logger factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $loggerFactory;

  /**
   * The file usage service.
   *
   * @var \Drupal\file\FileUsage\FileUsageInterface
   */
  protected $fileUsage;

  /**
   * The queue factory (dead-letter + requeue).
   *
   * @var \Drupal\Core\Queue\QueueFactory
   */
  protected $queueFactory;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * Constructs a AlbumDeletionWorker object.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param array $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger factory.
   * @param \Drupal\Core\StringTranslation\TranslationInterface $string_translation
   *   The string translation service.
   * @param \Drupal\file\FileUsage\FileUsageInterface $file_usage
   *   The file usage service.
   * @param \Drupal\Core\Queue\QueueFactory $queue_factory
   *   The queue factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(array $configuration, $plugin_id, array $plugin_definition, EntityTypeManagerInterface $entity_type_manager, LoggerChannelFactoryInterface $logger_factory, TranslationInterface $string_translation, FileUsageInterface $file_usage, QueueFactory $queue_factory, TimeInterface $time) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->entityTypeManager = $entity_type_manager;
    $this->loggerFactory = $logger_factory;
    $this->stringTranslation = $string_translation;
    $this->fileUsage = $file_usage;
    $this->queueFactory = $queue_factory;
    $this->time = $time;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('logger.factory'),
      $container->get('string_translation'),
      $container->get('file.usage'),
      $container->get('queue'),
      $container->get('datetime.time')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data) {
    $nid = $data['nid'] ?? NULL;
    $delete_media = $data['delete_media'] ?? FALSE;
    $delete_files = $data['delete_files'] ?? FALSE;

    if (!$nid) {
      $this->loggerFactory->get('media_album_av')->error('Album deletion queued without NID.');
      return;
    }

    $album = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$album) {
      $this->loggerFactory->get('media_album_av')->warning('Album @nid not found, skipping deletion.', ['@nid' => $nid]);
      return;
    }

    $album_title = $album->label();
    $album_nid = $album->id();

    $stats = [
      'media_deleted' => 0,
      'files_deleted' => 0,
      'errors' => [],
    ];

    try {
      // Get media references before deleting the album.
      $media_to_delete = [];
      if ($album->hasField('field_media_album_av_media') && !$album->get('field_media_album_av_media')->isEmpty()) {
        foreach ($album->get('field_media_album_av_media') as $ref) {
          $media = $ref->entity;
          if ($media instanceof Media) {
            $media_to_delete[] = $media;
          }
        }
      }

      // Delete media entities and files if requested.
      if ($delete_media && !empty($media_to_delete)) {
        foreach ($media_to_delete as $media) {
          // BUG-14 : ne jamais détruire un média partagé avec un autre album.
          if ($this->isMediaUsedByOtherAlbums((int) $media->id(), (int) $album_nid)) {
            $stats['media_skipped'] = ($stats['media_skipped'] ?? 0) + 1;
            $this->loggerFactory->get('media_album_av')->notice('Skipped deletion of media @mid: still referenced by another album.', [
              '@mid' => $media->id(),
            ]);
            continue;
          }
          try {
            if ($delete_files) {
              // Delete files associated with media.
              $file_ids = $this->getMediaFileIds($media);
              foreach ($file_ids as $fid) {
                try {
                  $file = File::load($fid);
                  if ($file) {
                    // N1 : ne jamais détruire un fichier encore utilisé
                    // ailleurs (média d'un autre album, autre entité).
                    if ($this->isFileUsedElsewhere($file, (int) $media->id())) {
                      $stats['files_skipped'] = ($stats['files_skipped'] ?? 0) + 1;
                      $this->loggerFactory->get('media_album_av')->notice('Skipped deletion of file @fid: still in use elsewhere.', [
                        '@fid' => $fid,
                      ]);
                      continue;
                    }
                    $file->delete();
                    $stats['files_deleted']++;
                  }
                } catch (\Exception $e) {
                  $stats['errors'][] = $this->t('Failed to delete file @fid: @error', ['@fid' => $fid, '@error' => $e->getMessage()]);
                }
              }
            }

            $media->delete();
            $stats['media_deleted']++;
          } catch (\Exception $e) {
            $stats['errors'][] = $this->t('Failed to delete media @mid: @error', ['@mid' => $media->id(), '@error' => $e->getMessage()]);
          }
        }
      }

      // Delete the album node.
      $album->delete();

      // Log result.
      if (!empty($stats['errors'])) {
        $this->loggerFactory->get('media_album_av')->warning('Album deletion with errors: @title (NID @nid), media: @media, files: @files, errors: @errors', [
          '@title' => $album_title,
          '@nid' => $album_nid,
          '@media' => $stats['media_deleted'],
          '@files' => $stats['files_deleted'],
          '@errors' => implode('; ', $stats['errors']),
        ]);
      } else {
        $this->loggerFactory->get('media_album_av')->notice('Album deleted: @title (NID @nid), media: @media, files: @files', [
          '@title' => $album_title,
          '@nid' => $album_nid,
          '@media' => $stats['media_deleted'],
          '@files' => $stats['files_deleted'],
        ]);
      }
    } catch (\Exception $e) {
      $this->loggerFactory->get('media_album_av')->error('Album deletion failed for @title (NID @nid): @error', [
        '@title' => $album_title,
        '@nid' => $album_nid,
        '@error' => $e->getMessage(),
      ]);
      // BUG-15/N11 : borner les tentatives pour éviter une boucle infinie.
      // Le compteur voyage dans $data (pas en State) : requeue explicite
      // avec attempts+1. v2-9 : après 3 tentatives, l'item est déplacé vers
      // une queue dead-letter dédiée (suivi opérateur) au lieu d'être droppé.
      $attempts = (int) ($data['attempts'] ?? 0) + 1;
      $data['attempts'] = $attempts;
      if ($attempts >= 3) {
        $data['failed_at'] = $this->time->getRequestTime();
        $data['error'] = $e->getMessage();
        $this->queueFactory->get('media_album_av_album_deletion_failed')->createItem($data);
        $this->loggerFactory->get('media_album_av')->error('Album deletion moved to dead-letter after @attempts attempts for @title (NID @nid).', [
          '@attempts' => $attempts,
          '@title' => $album_title,
          '@nid' => $album_nid,
        ]);
        return;
      }
      $this->queueFactory->get('media_album_av_album_deletion')->createItem($data);
    }
  }

  /**
   * Checks whether a media is still referenced by another album node.
   *
   * @param int $mid
   *   Media ID.
   * @param int $exclude_nid
   *   Album being deleted (excluded from the search).
   *
   * @return bool
   *   TRUE when another album references the media (or when the check fails:
   *   conservative default prevents data loss).
   */
  protected function isMediaUsedByOtherAlbums(int $mid, int $exclude_nid): bool {
    try {
      $nids = $this->entityTypeManager->getStorage('node')->getQuery()
        ->accessCheck(FALSE)
        ->condition('type', 'media_album_av')
        ->condition('field_media_album_av_media', $mid)
        ->condition('nid', $exclude_nid, '<>')
        ->range(0, 1)
        ->execute();
      return !empty($nids);
    }
    catch (\Exception $e) {
      $this->loggerFactory->get('media_album_av')->error('Cross-album reference check failed for media @mid: @error', [
        '@mid' => $mid,
        '@error' => $e->getMessage(),
      ]);
      return TRUE;
    }
  }

  /**
   * Checks whether a file entity is still used outside the media being deleted.
   *
   * N1 : file.usage tracks every reference (media entities, nodes, ...).
   * A file shared with another album's media must survive this deletion.
   * Conservative default: when the usage lookup fails, the file is kept.
   *
   * @param \Drupal\file\Entity\File $file
   *   File entity candidate for deletion.
   * @param int $exclude_mid
   *   Media being deleted (its own usage entry is ignored).
   *
   * @return bool
   *   TRUE when the file is used elsewhere (or the check failed: keep it).
   */
  protected function isFileUsedElsewhere(File $file, int $exclude_mid): bool {
    try {
      $usage = $this->fileUsage->listUsage($file);
      foreach ($usage as $module => $types) {
        foreach ($types as $type => $ids) {
          foreach (array_keys($ids) as $id) {
            // Ignore the media currently being deleted.
            if ($module === 'file' && $type === 'media' && (int) $id === $exclude_mid) {
              continue;
            }
            return TRUE;
          }
        }
      }
      return FALSE;
    }
    catch (\Exception $e) {
      $this->loggerFactory->get('media_album_av')->error('File usage check failed for file @fid: @error', [
        '@fid' => $file->id(),
        '@error' => $e->getMessage(),
      ]);
      return TRUE;
    }
  }

  /**
   * Get file IDs from a media entity.
   */
  protected function getMediaFileIds(Media $media): array {
    $file_ids = [];
    $field_definitions = $media->getFieldDefinitions();
    foreach ($field_definitions as $field_name => $field_definition) {
      if ($field_definition->getType() === 'file' || $field_definition->getType() === 'image') {
        $field = $media->get($field_name);
        if (!$field->isEmpty()) {
          foreach ($field as $item) {
            if ($item->target_id) {
              $file_ids[] = $item->target_id;
            }
          }
        }
      }
    }
    return $file_ids;
  }

}