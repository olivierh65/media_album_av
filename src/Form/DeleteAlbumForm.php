<?php

namespace Drupal\media_album_av\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\Entity\Node;
use Drupal\media\Entity\Media;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Form for deleting a media album with options to delete associated media and files.
 */
class DeleteAlbumForm extends FormBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected $messenger;

  /**
   * The logger factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $loggerFactory;

  /**
   * The album node being deleted.
   *
   * @var \Drupal\node\Entity\Node|null
   */
  protected $album;

  /**
   * Constructs a DeleteAlbumForm object.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, MessengerInterface $messenger, LoggerChannelFactoryInterface $logger_factory) {
    $this->entityTypeManager = $entity_type_manager;
    $this->messenger = $messenger;
    $this->loggerFactory = $logger_factory;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('messenger'),
      $container->get('logger.factory')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'media_album_av_delete_album_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?Node $node = NULL) {
    $this->album = $node;

    if (!$this->album) {
      $form['error'] = [
        '#markup' => $this->t('Album not found.'),
      ];
      return $form;
    }

    // Get media count and file count for display.
    $media_count = 0;
    $file_count = 0;
    $media_details = [];

    if ($this->album->hasField('field_media_album_av_media') && !$this->album->get('field_media_album_av_media')->isEmpty()) {
      $media_refs = $this->album->get('field_media_album_av_media');
      $media_count = count($media_refs);

      foreach ($media_refs as $delta => $ref) {
        $media = $ref->entity;
        if ($media instanceof Media) {
          $file_count += $this->countMediaFiles($media);
          $media_details[] = [
            'mid' => $media->id(),
            'name' => $media->label(),
            'type' => $media->bundle(),
            'file_count' => $this->countMediaFiles($media),
          ];
        }
      }
    }

    $form['#attached']['library'][] = 'media_album_av/album_check';

    $form['album_info'] = [
      '#type' => 'details',
      '#title' => $this->t('Album Information'),
      '#open' => TRUE,
    ];

    $form['album_info']['title'] = [
      '#markup' => '<p><strong>' . $this->t('Title:') . '</strong> ' . Html::escape($this->album->label()) . '</p>',
    ];

    $form['album_info']['nid'] = [
      '#markup' => '<p><strong>' . $this->t('Node ID:') . '</strong> ' . $this->album->id() . '</p>',
    ];

    $form['album_info']['media_count'] = [
      '#markup' => '<p><strong>' . $this->t('Associated media:') . '</strong> ' . $media_count . '</p>',
    ];

    $form['album_info']['file_count'] = [
      '#markup' => '<p><strong>' . $this->t('Total files in media:') . '</strong> ' . $file_count . '</p>',
    ];

    if (!empty($media_details)) {
      $form['album_info']['media_table'] = [
        '#type' => 'table',
        '#header' => [
          $this->t('Media ID'),
          $this->t('Name'),
          $this->t('Type'),
          $this->t('Files'),
        ],
        '#rows' => array_map(function ($m) {
          return [
            $m['mid'],
            $m['name'],
            $m['type'],
            $m['file_count'],
          ];
        }, $media_details),
        '#empty' => $this->t('No media associated.'),
        '#attributes' => ['class' => ['media-album-av-media-table']],
      ];
    }

    $form['options'] = [
      '#type' => 'details',
      '#title' => $this->t('Deletion Options'),
      '#open' => TRUE,
    ];

    $form['options']['delete_media'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Delete associated media entities'),
      '#default_value' => FALSE,
      '#description' => $this->t('If checked, all media entities referenced by this album will be deleted. If unchecked, only the references will be removed from the album, but media entities will be kept.'),
    ];

    $form['options']['delete_files'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Delete associated files from storage'),
      '#default_value' => FALSE,
      '#description' => $this->t('If checked and "Delete associated media entities" is also checked, the actual files will be deleted from storage. If unchecked, files will remain in the file system but become orphaned.'),
      '#states' => [
        'visible' => [
          ':input[name="delete_media"]' => ['checked' => TRUE],
        ],
      ],
    ];

    $form['confirm'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('I understand this action cannot be undone.'),
      '#required' => TRUE,
    ];

    $form['actions'] = ['#type' => 'actions'];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Delete Album'),
      '#button_type' => 'danger',
      '#attributes' => [
        'class' => ['button--danger'],
      ],
    ];

    $form['actions']['cancel'] = [
      '#type' => 'submit',
      '#value' => $this->t('Cancel'),
      '#submit' => ['::cancel'],
      '#button_type' => 'secondary',
    ];

    return $form;
  }

  /**
   * Count files associated with a media entity.
   */
  protected function countMediaFiles(Media $media): int {
    $count = 0;
    $field_definitions = $media->getFieldDefinitions();
    foreach ($field_definitions as $field_name => $field_definition) {
      if ($field_definition->getType() === 'file' || $field_definition->getType() === 'image') {
        $field = $media->get($field_name);
        if (!$field->isEmpty()) {
          $count += count($field);
        }
      }
    }
    return $count;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $album = $this->album;
    $delete_media = $form_state->getValue('delete_media');
    $delete_files = $form_state->getValue('delete_files');

    $album_title = $album->label();
    $album_nid = $album->id();

    try {
      // Add the album deletion job to the queue for background processing.
      $queue = \Drupal::queue('media_album_av_album_deletion');
      $queue->createItem([
        'nid' => $album_nid,
        'delete_media' => $delete_media,
        'delete_files' => $delete_files,
        // N11 : le compteur de tentatives voyage avec l'item (pas en State
        // global) pour survivre aux suppressions par une autre path.
        'attempts' => 0,
      ]);

      // Unpublish the album so it disappears from active listings and the
      // public gallery immediately, while the queue worker deletes it in the
      // background. The worker still loads the node by ID (status is ignored).
      if ($album->isPublished()) {
        $album->setUnpublished();
        $album->save();

        // Invalidate cache tags so the dashboard listing reflects the
        // change immediately after redirect (no stale cached page).
        \Drupal::service('cache_tags.invalidator')->invalidateTags([
          'node:' . $album_nid,
          'node_list:media_album_av',
        ]);
      }

      // Show a message to the user.
      $this->messenger()->addStatus($this->t('Album "@title" (NID @nid) has been queued for deletion and hidden from listings. The deletion will be processed in the background by cron.', [
        '@title' => $album_title,
        '@nid' => $album_nid,
      ]));

      $this->loggerFactory->get('media_album_av')->notice('Album deletion queued: @title (NID @nid), delete_media: @delete_media, delete_files: @delete_files', [
        '@title' => $album_title,
        '@nid' => $album_nid,
        '@delete_media' => $delete_media ? 'yes' : 'no',
        '@delete_files' => $delete_files ? 'yes' : 'no',
      ]);
    } catch (\Exception $e) {
      $this->messenger()->addError($this->t('Failed to queue album deletion: @error', ['@error' => $e->getMessage()]));
      $this->loggerFactory->get('media_album_av')->error('Failed to queue album deletion: @error', ['@error' => $e->getMessage()]);
    }

    $form_state->setRedirect('media_album_av.dashboard');
  }

  /**
   * Submit callback for cancel button.
   */
  public function cancel(array &$form, FormStateInterface $form_state) {
    $this->messenger()->addWarning($this->t('Deletion cancelled.'));
    $form_state->setRedirect('media_album_av.dashboard');
  }

}