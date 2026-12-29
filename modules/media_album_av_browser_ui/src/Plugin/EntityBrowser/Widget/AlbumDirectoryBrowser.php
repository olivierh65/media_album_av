<?php

namespace Drupal\media_album_av_browser_ui\Plugin\EntityBrowser\Widget;

use Drupal\media_directories_ui\Plugin\EntityBrowser\Widget\DirectoryBrowser;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Extends DirectoryBrowser to pass album context to media add forms.
 *
 * @EntityBrowserWidget(
 *   id = "album_directory_browser",
 *   label = @Translation("Album Directory Browser"),
 *   provider = "media_album_av_browser_ui",
 *   description = @Translation("Directory browser with album context for pre-filling media fields."),
 *   auto_select = TRUE
 * )
 */
class AlbumDirectoryBrowser extends DirectoryBrowser {

  /**
   * The current route match.
   *
   * @var \Drupal\Core\Routing\RouteMatchInterface
   */
  protected $routeMatch;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('event_dispatcher'),
      $container->get('entity_type.manager'),
      $container->get('plugin.manager.entity_browser.widget_validation'),
      $container->get('current_user'),
      $container->get('current_route_match'),
      $container->get('module_handler'),
      $container->get('config.factory'),
      $container->get('theme.manager')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, $event_dispatcher, $entity_type_manager, $validation_manager, $current_user, RouteMatchInterface $route_match, $module_handler, $config_factory, $theme_manager) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $event_dispatcher, $entity_type_manager, $validation_manager, $current_user, $route_match, $module_handler, $config_factory, $theme_manager);
    $this->routeMatch = $route_match;
  }

  /**
   * {@inheritdoc}
   */
  public function getForm(array &$original_form, FormStateInterface $form_state, array $additional_widget_parameters) {
    // Resolve album context: explicit widget parameters first (set by our
    // hook_form_alter when it runs in time), then widget_context passed by
    // the entity browser element, then fallback to original_path query
    // (?original_path=/node/123/edit) passed by the modal display.
    $album_id = $additional_widget_parameters['album_id'] ?? NULL;
    $album_directory_tid = $additional_widget_parameters['album_directory_tid'] ?? NULL;

    // Standard entity browser element API: #widget_context is persisted in
    // the selection storage and survives AJAX requests. Used by the
    // light-table "add existing media" form, where the current URL has no
    // album node (so original_path cannot resolve it).
    $widget_context = $form_state->get(['entity_browser', 'widget_context']);
    if (is_array($widget_context)) {
      if ($album_id === NULL && !empty($widget_context['album_id'])) {
        $album_id = (int) $widget_context['album_id'];
      }
      if ($album_directory_tid === NULL && !empty($widget_context['album_directory_tid'])) {
        $album_directory_tid = (int) $widget_context['album_directory_tid'];
      }
    }

    if ($album_id === NULL) {
      $album_id = $this->resolveAlbumIdFromRequest();
    }

    if ($album_id !== NULL && $album_directory_tid === NULL) {
      $album_directory_tid = $this->resolveAlbumDirectoryTid((int) $album_id);
    }

    // If album directory is provided and no active_directory in form_state,
    // use it as the initial directory.
    if ($album_directory_tid && !$form_state->has('active_directory')) {
      $form_state->set('active_directory', $album_directory_tid);
    }

    // Call parent getForm which builds the browser UI and drupalSettings.
    // Must be called FIRST: parent overwrites drupalSettings.media_directories.
    $form = parent::getForm($original_form, $form_state, $additional_widget_parameters);

    // Now patch the settings built by the parent.
    if ($album_id) {
      $form['#attached']['library'][] = 'media_album_av_browser_ui/media-browser-album-context';
      $form['#attached']['drupalSettings']['media_album_av'] = [
        'album_id' => (int) $album_id,
      ];
      if (isset($form['#attached']['drupalSettings']['media_directories']['url']['media.add'])) {
        $base_url = $form['#attached']['drupalSettings']['media_directories']['url']['media.add'];
        $separator = strpos($base_url, '?') !== FALSE ? '&' : '?';
        $form['#attached']['drupalSettings']['media_directories']['url']['media.add'] = $base_url . $separator . 'album_id=' . (int) $album_id;
      }
    }

    return $form;
  }

  /**
   * Resolves the album node id from the modal original_path query parameter.
   *
   * The entity browser modal display appends ?original_path=/node/123/edit
   * to the browser URL. This runs inside getForm(), i.e. BEFORE any
   * hook_form_alter, so it does not depend on hook execution order.
   *
   * @return int|null
   *   The album node id, or NULL when it cannot be resolved.
   */
  protected function resolveAlbumIdFromRequest(): ?int {
    try {
      $request = \Drupal::request();
    }
    catch (\Exception $e) {
      return NULL;
    }
    $original_path = $request->query->get('original_path');
    if (!is_string($original_path) || $original_path === '') {
      return NULL;
    }
    // Expected forms: /node/123/edit, /node/123, /node/add/media_album_av...
    if (preg_match('#/node/(\d+)#', $original_path, $matches)) {
      $nid = (int) $matches[1];
      return $nid > 0 ? $nid : NULL;
    }
    return NULL;
  }

  /**
   * Resolves the album directory term id for the browser initial directory.
   *
   * @param int $album_id
   *   The album node id.
   *
   * @return int|null
   *   The directory term id, or NULL.
   */
  protected function resolveAlbumDirectoryTid(int $album_id): ?int {
    try {
      $node = $this->entityTypeManager->getStorage('node')->load($album_id);
    }
    catch (\Exception $e) {
      return NULL;
    }
    if (!$node instanceof \Drupal\node\NodeInterface) {
      return NULL;
    }
    if ($node->hasField('field_media_album_av_directory') && !$node->get('field_media_album_av_directory')->isEmpty()) {
      $tid = (int) $node->get('field_media_album_av_directory')->target_id;
      return $tid > 0 ? $tid : NULL;
    }
    return NULL;
  }

}