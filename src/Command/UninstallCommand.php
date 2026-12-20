<?php

namespace Drupal\media_album_av\Command;

use Consolidation\AnnotatedCommand\CommandData;
use Drupal\node\Entity\NodeType;
use Drupal\media\Entity\MediaType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for media_album_av.
 */
class UninstallCommand extends DrushCommands {

  /**
   * Forcefully uninstall media_album_av and delete all created content.
   *
   * @command media_album_av:uninstall
   * @aliases mav-uninstall
   * @usage drush media_album_av:uninstall --force-delete
   *   Uninstall the module and delete all albums, media types, and vocabularies.
   * @usage drush media_album_av:uninstall
   *   Uninstall the module but preserve all content (default behavior).
   *
   * @param array $options
   *   Command options.
   *
   * @option force-delete
   *   Delete all content (albums, media types, vocabularies) before uninstalling.
   * @option yes
   *   Skip confirmation prompt.
   */
  public function uninstall(array $options = ['force-delete' => FALSE, 'yes' => FALSE]): void {
    $force_delete = $options['force-delete'] ?? FALSE;
    $skip_confirmation = $options['yes'] ?? FALSE;

    if ($force_delete) {
      if (!$skip_confirmation) {
        if (!$this->io()->confirm('This will PERMANENTLY DELETE all media_album_av content (albums, media types, vocabularies). Are you sure?')) {
          $this->logger()->warning('Uninstall cancelled by user.');
          return;
        }
      }

      $this->deleteAllContent();
      $this->logger()->notice('All media_album_av content has been deleted.');
    }
    else {
      $this->logger()->notice('Uninstalling media_album_av with content preservation (default). Use --force-delete to delete content.');
    }

    // The actual module uninstall is handled by Drush after this command.
    // We just prepare the data deletion here if requested.
  }

  /**
   * Delete all media_album_av created content.
   */
  protected function deleteAllContent(): void {
    // Delete all album nodes first.
    $this->deleteAlbumNodes();

    // Delete the content type.
    $this->deleteContentType();

    // Delete media types.
    $this->deleteMediaTypes();

    // Delete vocabularies.
    $this->deleteVocabularies();
  }

  /**
   * Delete all media_album_av album nodes.
   */
  protected function deleteAlbumNodes(): void {
    $entity_type_manager = \Drupal::entityTypeManager();
    $node_storage = $entity_type_manager->getStorage('node');

    $nids = $node_storage->getQuery()
      ->condition('type', 'media_album_av')
      ->accessCheck(FALSE)
      ->execute();

    if (!empty($nids)) {
      $nodes = $node_storage->loadMultiple($nids);
      $node_storage->delete($nodes);
      $this->logger()->notice('Deleted @count media_album_av nodes.', ['@count' => count($nodes)]);
    }
  }

  /**
   * Delete the media_album_av content type.
   */
  protected function deleteContentType(): void {
    $content_type = NodeType::load('media_album_av');
    if ($content_type) {
      $content_type->delete();
      $this->logger()->notice('Deleted media_album_av content type.');
    }
  }

  /**
   * Delete media types created by media_album_av.
   */
  protected function deleteMediaTypes(): void {
    $media_types = ['media_album_av_photo', 'media_album_av_video'];
    foreach ($media_types as $media_type_id) {
      $media_type = MediaType::load($media_type_id);
      if ($media_type) {
        $media_type->delete();
        $this->logger()->notice('Deleted media type: @type', ['@type' => $media_type_id]);
      }
    }
  }

  /**
   * Delete vocabularies created by media_album_av.
   */
  protected function deleteVocabularies(): void {
    $vocabularies = [
      'media_album_av_authors',
      'media_album_av_moment',
      'media_album_av_event',
      'media_album_av_event_group',
      'media_album_av_folders',
    ];

    foreach ($vocabularies as $vocab_id) {
      $vocab = Vocabulary::load($vocab_id);
      if ($vocab) {
        $vocab->delete();
        $this->logger()->notice('Deleted vocabulary: @vocab', ['@vocab' => $vocab_id]);
      }
    }
  }

}