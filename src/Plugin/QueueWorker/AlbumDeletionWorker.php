<?php

namespace Drupal\media_album_av\Plugin\QueueWorker;

use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\RequeueException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\node\Entity\Node;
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
   */
  public function __construct(array $configuration, $plugin_id, array $plugin_definition, EntityTypeManagerInterface $entity_type_manager, LoggerChannelFactoryInterface $logger_factory, TranslationInterface $string_translation) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->entityTypeManager = $entity_type_manager;
    $this->loggerFactory = $logger_factory;
    $this->stringTranslation = $string_translation;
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
      $container->get('string_translation')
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

    $album = Node::load($nid);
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
          try {
            if ($delete_files) {
              // Delete files associated with media.
              $file_ids = $this->getMediaFileIds($media);
              foreach ($file_ids as $fid) {
                try {
                  $file = File::load($fid);
                  if ($file) {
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
      // Requeue the item for retry.
      throw new RequeueException();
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