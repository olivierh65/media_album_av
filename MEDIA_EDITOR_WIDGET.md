# Media Album Editor Widget (Removed)

> **Note:** The `MediaAlbumEditorWidget` (plugin ID `media_album_av_media_editor`) has been removed as of the cleanup for production. It was an experimental inline editor that duplicated functionality already provided by Drupal core's Entity Browser and Media Library.

## Current Media Editing Approach

Media items within albums are now managed through:

1. **Entity Browser** (`media_directories_modal`) – configured in the album form display for the field `field_media_album_av_media`. This provides a modal media browser with directory navigation and upload capabilities.
2. **Media Library** – standard Drupal media management interface.
3. **Album Directory Browser Widget** (`AlbumDirectoryBrowser`) – a custom Entity Browser widget that opens the media browser on the album's directory and passes the album context for automatic file placement and field pre-filling.

## Configuration

The album node type `media_album_av` uses the following widget for its media reference field:

```yaml
# config/optional/core.entity_form_display.node.media_album_av.default.yml
field_media_album_av_media:
  type: entity_browser_entity_reference
  weight: 8
  region: content
  settings:
    entity_browser: media_directories_modal
    field_widget_display: rendered_entity
    field_widget_edit: true
    field_widget_remove: true
    field_widget_replace: false
    open: false
```

## Adding Media to an Album

1. Edit the album node.
2. Click **"Add media"** in the `field_media_album_av_media` field.
3. The Entity Browser modal opens, pre-filtered to the album's directory (if configured).
4. Upload or select media. The album context (`album_id`) is passed via AJAX so that:
   - Files are stored on the album's storage scheme and directory.
   - The media's `directory` and `field_media_album_av_event` fields are pre-filled from the album.

## Reordering Media

The order of media in an album is determined by the **delta** of the entity reference field. You can reorder by dragging the rows in the field widget (provided by `entity_browser_entity_reference`).

## Inline Editing of Media Fields

To edit media attributes (title, description, tags, categories), use the **"Full Edit"** link in the Entity Browser or navigate to the media entity's own edit form. There is no inline editor within the album form.

## Related Documentation

- [Architecture](Architecture.txt) – Data model overview.
- [Reference API](REFERENCE_API.md) – Complete list of controllers, forms, services, and plugins.
- [Entity Browser documentation](https://www.drupal.org/docs/8/modules/entity-browser)

## Migration from the Old Widget

If you had custom code referencing the `media_album_av_media_editor` widget, update it to use `entity_browser_entity_reference` with the `media_directories_modal` browser. The widget ID `media_album_av_media_editor` no longer exists.