<?php

namespace Drupal\media_album_av\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Dashboard listing all Media Album AV tools with statistics.
 */
class MediaAlbumAvDashboardController extends ControllerBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Constructs a MediaAlbumAvDashboardController object.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager) {
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager')
    );
  }

  /**
   * Builds the dashboard page with album statistics.
   *
   * @return array
   *   A render array.
   */
  public function overview(): array {
    $stats = $this->getAlbumStatistics();

    // Rapport du dernier batch terminé (régénération de dérivés,
    // migration de stockage) : consommé une seule fois, puis effacé.
    $batch_report = $this->consumeBatchReport();

    // Render the album table.
    $album_table_render = [
      '#theme' => 'media_album_av_dashboard_table',
      '#albums' => $stats['albums'],
      // Cache tag so that deleting/unpublishing an album is reflected
      // immediately after a redirect, without stale cached rows.
      '#cache' => ['tags' => ['node_list:media_album_av']],
    ];
    $renderer = \Drupal::service('renderer');
    $album_table = $renderer->renderRoot($album_table_render);

    $build = [
      '#theme' => 'media_album_av_dashboard',
      '#stats' => $stats,
      '#batch_report' => $batch_report,
      '#actions' => $this->getActionLinks(),
      '#album_table' => $album_table,
      '#cache' => ['tags' => ['node_list:media_album_av']],
    ];
    if ($batch_report !== NULL) {
      // Le rapport est propre à cet utilisateur et consommé une fois :
      // ne jamais servir cette page depuis un cache.
      $build['#cache']['max-age'] = 0;
    }

    // Add CSS/JS libraries.
    $build['#attached']['library'][] = 'media_album_av/dashboard';

    return $build;
}

  /**
   * Récupère (et efface) le rapport du dernier batch terminé.
   *
   * Déposé en tempstore privé par les callbacks de fin de batch
   * (régénération des dérivés, migration de stockage) qui redirigent
   * ensuite vers ce dashboard.
   *
   * @return array|null
   *   Le rapport, ou NULL si aucun batch ne vient de se terminer.
   */
  protected function consumeBatchReport(): ?array {
    try {
      $tempstore = \Drupal::service('tempstore.private')->get('media_album_av');
      $report = $tempstore->get('dashboard_batch_report');
      if (is_array($report)) {
        $tempstore->delete('dashboard_batch_report');
        return $report;
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('media_album_av')->warning('Could not read batch report for dashboard: @error', ['@error' => $e->getMessage()]);
    }
    return NULL;
  }

  /**
   * Get album statistics.
   *
   * @return array
   *   Array with statistics.
   */
  protected function getAlbumStatistics(): array {
    $storage = $this->entityTypeManager->getStorage('node');

    // Total albums
    $total_albums = $storage->getQuery()
      ->condition('type', 'media_album_av')
      ->condition('status', 1)
      ->accessCheck(FALSE)
      ->count()
      ->execute();

    // Albums with media count
    $albums = $storage->getQuery()
      ->condition('type', 'media_album_av')
      ->condition('status', 1)
      ->accessCheck(FALSE)
      ->execute();

    $total_media = 0;
    $album_details = [];
    $account = $this->currentUser();

    foreach ($albums as $nid) {
      $album = $storage->load($nid);
      if (!$album) continue;

      // Count media in album (field_media_album_av_media)
      $media_count = 0;
      if ($album->hasField('field_media_album_av_media') && !$album->get('field_media_album_av_media')->isEmpty()) {
        $media_count = count($album->get('field_media_album_av_media'));
      }

      $total_media += $media_count;

      // Get event and category if available
      $event = '';
      $category = '';
      $event_term = NULL;
      $cat_term = NULL;

      if ($album->hasField('field_media_album_av_event') && !$album->get('field_media_album_av_event')->isEmpty()) {
        $event_term = $album->get('field_media_album_av_event')->entity;
        $event = $event_term ? $event_term->label() : '';
      }
      if ($album->hasField('field_media_album_av_category') && !$album->get('field_media_album_av_category')->isEmpty()) {
        $cat_term = $album->get('field_media_album_av_category')->entity;
        $category = $cat_term ? $cat_term->label() : '';
      }

      $album_details[] = [
        'nid' => $nid,
        'title' => $album->label(),
        'media_count' => $media_count,
        'event' => $event,
        'category' => $category,
        'created' => $album->getCreatedTime(),
        'url' => $this->albumAccessUrl($account, $album->toUrl('canonical', ['absolute' => TRUE])),
        'edit_url' => $this->albumActionUrl($account, 'view.media_album_av_editor.media_album_av_editor', [], ['album_title_filter' => $nid]),
        'view_url' => $event_term ? $this->albumActionUrl($account, 'media_album_fancybox.menu_open', ['term_id' => $event_term->id()]) : '',
        'delete_url' => $this->albumActionUrl($account, 'media_album_av.delete_album', ['node' => $nid]),
        // Le sous-module grouping_hierarchy_ui est optionnel : ne générer
        // l'URL que s'il est activé, sinon RouteNotFoundException. Le template
        // masque le bouton quand l'URL est vide.
        'hierarchy_url' => $this->moduleHandler()->moduleExists('grouping_hierarchy_ui') ? $this->albumActionUrl($account, 'grouping_hierarchy_ui.album_modal', ['node' => $nid]) : '',
        'videos_url' => $this->albumActionUrl($account, 'media_album_av.videos', [], ['album' => $nid]),
        'regenerate_derivatives_url' => $this->albumActionUrl($account, 'media_album_av.regenerate_derivatives', [], ['album' => $nid]),
      ];
    }

    // Sort by creation date (newest first)
    usort($album_details, fn($a, $b) => $b['created'] <=> $a['created']);

    return [
      'total_albums' => $total_albums,
      'total_media' => $total_media,
      'albums' => $album_details,
    ];
  }

  /**
   * Get action links for the sidebar.
   *
   * @return array
   *   Array of action links.
   */
  protected function getActionLinks(): array {
    $actions = [
      'settings' => [
        'route' => 'media_album_av.settings',
        'title' => $this->t('Settings'),
        'description' => $this->t('Configure storage, thumbnails, media types and directories.'),
        'icon' => 'settings',
      ],
      'create_album' => [
        'route' => 'media_album_av.create_album',
        'title' => $this->t('Create Album'),
        'description' => $this->t('Create a new media album.'),
        'icon' => 'plus',
      ],
      'repair' => [
        'route' => 'media_album_av.repair_references',
        'title' => $this->t('Repair'),
        'description' => $this->t('Check and repair broken media references.'),
        'icon' => 'wrench',
      ],
      'check' => [
        'route' => 'media_album_av.check_albums',
        'title' => $this->t('Check References'),
        'description' => $this->t('Check media album references and file status.'),
        'icon' => 'check',
      ],
      'migrate' => [
        'route' => 'media_album_av.migrate_storage',
        'title' => $this->t('Migrate Storage'),
        'description' => $this->t('Migrate album media files to another storage scheme.'),
        'icon' => 'arrows',
      ],
      'export' => [
        'route' => 'media_album_av.export_import',
        'title' => $this->t('Export / Import'),
        'description' => $this->t('Export or import an album package.'),
        'icon' => 'download',
      ],
      'gallery' => [
        'route' => 'media_album_fancybox.menu_open',
        'route_parameters' => ['term_id' => 'all'],
        'title' => $this->t('All Albums (Frontend)'),
        'description' => $this->t('View all albums in the public gallery.'),
        'icon' => 'eye',
        // La galerie elle-même reste publique (le contenu est filtré par fichier),
        // mais l'entrée de menu n'est affichée qu'aux gestionnaires d'albums.
        'permission' => 'manage_media_albums',
      ],
      'editor' => [
        'route' => 'view.media_album_av_editor.media_album_av_editor',
        'title' => $this->t('Gérer les albums'),
        'description' => $this->t('Manage albums with the light-table editor (drag & drop, bulk actions).'),
        'icon' => 'table',
      ],
      'videos' => [
        'route' => 'media_album_av.videos',
        'title' => $this->t('Vidéos'),
        'description' => $this->t('Diagnostiquer et corriger les vidéos (faststart, ré-encodage).'),
        'icon' => 'video',
      ],
      'regenerate_derivatives' => [
        'route' => 'media_album_av.regenerate_derivatives',
        'title' => $this->t('Regenerate Derivatives'),
        'description' => $this->t('Regenerate image style derivatives for all album media.'),
        'icon' => 'refresh',
      ],
    ];

    // Le sous-module media_album_av_phash est optionnel : n'ajouter les
    // actions d'empreintes perceptuelles que s'il est activé (sinon les
    // routes n'existent pas et l'URL tomberait sur '#').
    if ($this->moduleHandler()->moduleExists('media_album_av_phash')) {
      $actions['perceptual_hash'] = [
        'route' => 'media_album_av_phash.batch',
        'title' => $this->t('Empreintes perceptuelles'),
        'description' => $this->t('Calculer les empreintes perceptuelles (pHash) des images pour le tri visuel.'),
        'icon' => 'fingerprint',
      ];
      $actions['perceptual_reorder'] = [
        'route' => 'media_album_av_phash.reorder',
        'title' => $this->t('Réordonner par similarité'),
        'description' => $this->t('Réordonner un album par similarité visuelle (chaîne plus-proche-voisin).'),
        'icon' => 'fingerprint',
      ];
    }

    $links = [];
    $account = $this->currentUser();
    foreach ($actions as $key => $action) {
      // Droits explicites sur l'action (ex. galerie réservée aux gestionnaires).
      if (!empty($action['permission']) && !$account->hasPermission($action['permission'])) {
        continue;
      }
      try {
        $params = $action['route_parameters'] ?? [];
        $url = Url::fromRoute($action['route'], $params);
        // L'accès à la route lui-même (ex. _permission du routeur) s'applique aussi.
        if (!$url->access($account)) {
          continue;
        }
        $links[$key] = [
          'url' => $url->toString(),
          'title' => $action['title'],
          'description' => $action['description'],
          'icon' => $action['icon'],
        ];
      }
      catch (\Exception $e) {
        $links[$key] = [
          'url' => '#',
          'title' => $action['title'],
          'description' => $action['description'],
          'icon' => $action['icon'],
        ];
      }
    }

    return $links;
  }

  /**
   * Renvoie l'URL (chaîne) d'un Url objet si l'utilisateur y a accès, '' sinon.
   */
  protected function albumAccessUrl(AccountInterface $account, Url $url): string {
    return $url->access($account) ? $url->toString() : '';
  }

  /**
   * Construit l'URL absolue d'une route d'action d'album, ou '' si l'accès
   * est refusé (évite d'afficher des boutons menant à du 403).
   */
  protected function albumActionUrl(AccountInterface $account, string $route, array $route_parameters = [], array $query = []): string {
    try {
      $url = Url::fromRoute($route, $route_parameters, ['absolute' => TRUE, 'query' => $query]);
      if ($url->access($account)) {
        return $url->toString();
      }
    }
    catch (\Exception) {
      // Route inexistante : pas de lien.
    }
    return '';
  }

}
