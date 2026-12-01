# Écosystème Media Album AV - Architecture et Interdépendances

**Date** : 30 novembre 2026  
**Auteur** : Assistant de nettoyage et documentation  
**Version** : 1.0

---

## 📦 Vue d'ensemble de l'écosystème

```
┌─────────────────────────────────────────────────────────────────────────────┐
│                         ECOSYSTÈME MEDIA ALBUM AV                           │
├─────────────────────────────────────────────────────────────────────────────┤
│                                                                             │
│   ┌──────────────────┐     ┌──────────────────┐     ┌──────────────────┐  │
│   │  media_album_av  │────▶│media_album_av_cmmon│◀───│ media_album_s3   │  │
│   │   (COEUR)        │     │   (SERVICES)     │     │   (STOCKAGE S3)  │  │
│   └────────┬─────────┘     └────────┬─────────┘     └────────┬─────────┘  │
│            │                        │                        │            │
│            ▼                        ▼                        ▼            │
│   ┌──────────────────┐     ┌──────────────────┐     ┌──────────────────┐  │
│   │media_album_fancybox│   │media_album_light_table│  │    media_drop    │  │
│   │   (FRONTEND v4/6)  │   │   (BACKOFFICE)    │   │   (UPLOAD/DÉPÔT) │  │
│   └──────────────────┘     └──────────────────┘     └──────────────────┘  │
│                                                                             │
└─────────────────────────────────────────────────────────────────────────────┘
```

---

## 🎯 Rôles de chaque module

### 1. **media_album_av** — Module Cœur (Frontend + Config)

| Aspect | Détail |
|--------|--------|
| **Rôle principal** | Point d'entrée utilisateur : galerie publique, configuration, exports |
| **Type** | Module "feature" avec UI |
| **Fonctionnalités clés** | |
| | • Galerie publique avec Fancybox (v4 ou v6 configurable) |
| | • Création d'albums multi-étapes avec taxonomies |
| | • Export/Import d'albums (packages ZIP + manifest JSON) |
| | • Vérification d'intégrité / Réparation références |
| | • Migration de stockage (local ↔ S3) |
| | • Configuration centralisée (`media_album_av.settings`) |
| **Dépendances** | `media_album_av_common`, `media_album_fancybox`, `media_album_light_table_style`, `media_drop` |

**Routes principales** :
- `/admin/config/media/media-album-av` — Dashboard
- `/admin/config/media/media-album-av/settings` — Configuration
- `/admin/content/media-album/create` — Création album
- `/album-gallery/event/{term_id}` — Galerie publique (Fancybox)

---

### 2. **media_album_av_common** — Services Partagés (Backend)

| Aspect | Détail |
|--------|--------|
| **Rôle principal** | Couche de services réutilisables, sans UI |
| **Type** | Module "library/service" |
| **Services fournis** | |
| | `album_storage_resolver` — Résout schéma/dossier/thumbnails par album |
| | `album_media_manager` — CRUD liaisons album↔media (déduplication, ordre) |
| | `album_grouping_config` / `grouping_fields` — Config groupement hiérarchique |
| | `media_order_service` — Sauvegarde ordre drag-drop + groupement taxo |
| | `directory_service` — Arborescence taxonomie ↔ chemins filesystem |
| | `media_saver` — Création media + fichier + EXIF + taxonomie (unifié) |
| | `album_lookup` — URI fichier → album (pour dérivées) |
| | `exif_field_manager` — Création auto champs EXIF |
| | `media_view_renderer` — Rendu vues media embarquées |
| | `album_grouping_config` — Config groupement par album |
| | `album_storage_resolver` — Schéma stockage par album |
| **Dépendances** | `s3fs`, `media_directories`, `filefield_paths` (optionnel) |
| **Utilisé par** | **Tous les autres modules** de l'écosystème |

---

### 3. **media_album_fancybox** — Galerie Frontend (Fancybox v4/v6)

| Aspect | Détail |
|--------|--------|
| **Rôle principal** | Affichage galerie publique (lightbox) |
| **Type** | Module "display/plugin" |
| **Fonctionnalités** | |
| | • Plugin Views Style `media_album_fancybox_gallery` |
| | • Support **Fancybox v4** (legacy) et **v6** (moderne) configurable |
| | • Pré-chargement configurable (0-20 médias) |
| | • Thumbnails Fancybox (modern/classic/scrollable) |
| | • Slider/Slideshow/Zoom natifs |
| | • Carousel custom (navigation, préchargement) |
| | • Sécurité HMAC sur URLs média |
| **Dépendances** | `media_album_av_common` (services), `media_album_av` (config) |
| **Librairies** | `fancybox_v4` (4.0.31) / `fancybox_v6` (6.1.15) depuis CDN jsDelivr |
| **Plugin Views** | `media_album_fancybox_gallery` (extends `StylePluginBase`) |

**Configuration** (dans View) :
- `fancybox.version` : `4` ou `6`
- `fancybox.preload` : 0-20 (défaut 3)

---

### 4. **media_album_light_table_style** — Backoffice Drag & Drop

| Aspect | Détail |
|--------|--------|
| **Rôle principal** | Interface d'administration : grille drag-drop, groupage, actions groupées |
| **Type** | Module "style plugin + UI" |
| **Fonctionnalités** | |
| | • Plugin Views Style `media_album_light_table` (grid responsive) |
| | • Drag & drop (SortableJS) + réorganisation persistée |
| | • Groupage hiérarchique (taxonomie, champs node/media) |
| | • Barre d'actions globale/par groupe (8 plugins Action) |
| | • Popup "More..." détails média (AJAX) |
| | • Preview zoom/modal natif |
| | • Mapping zones (thumbnail, name, details, preview) |
| | • Sélecteurs CSS personnalisables |
| **Plugins Action** | AddToAlbum, MoveMediaToAlbum, BulkEdit, Sort, Delete, MoveToDirectory, ExtractExif, AddMediaToNode |
| **Dépendances** | `media_album_av_common` (services), `media_album_light_table_style` (lib JS/CSS) |
| **Librairies** | `media-light-table` (JS: manage-image, button, filters, more-info, edit-modal, selection) |

**Plugin Views** : `media_album_light_table` (extend `StylePluginBase` + `MediaTrait`)

---

### 5. **media_drop** — Gestion Dépôts & Uploads

| Aspect | Détail |
|--------|--------|
| **Rôle principal** | Interface d'upload utilisateur (dépôts publics/privés) + gestion admin |
| **Type** | Module "feature complet" |
| **Fonctionnalités** | |
| | • Dépôts (depots) : token public, types média, répertoire taxonomie |
| | • Upload Dropzone.js (chunked, prévisualisation, doublons) |
| | • Sous-dossiers utilisateur + taxonomie Media Directories |
| | • Gallery utilisateur (vos médias) + suppression |
| | • Notifications email batch (rôles + emails) |
| | • Mappage MIME → Type média Drupal |
| | • Nettoyage médias orphelins / recréation répertoires |
| | • Vue `media_drop_manage` (style `media_album_light_table`) |
| **Contrôleurs** | `UploadController` (uploadPage, ajaxUpload, chunk, folders, media, delete) |
| | `DepotController` (CRUD dépôts), `ManageMediaController` (vue panoptique) |
| **Dépendances** | `media_album_av_common`, `media_album_light_table_style`, `media_album_av` |

**Entités** : `media_drop_depots` (config), `media_drop_mime_mapping`, `media_drop_uploads` (tracking)

---

### 6. **media_album_s3** — Stockage S3 Privé (Stream Wrapper)

| Aspect | Détail |
|--------|--------|
| **Rôle principal** | Stockage S3 privé pour `albumav://` + proxy sécurisé + vignettes |
| **Type** | Module "storage/backend" |
| **Composants** | |
| | **AlbumsStream** — `albumav://` sur S3, mode privé forcé, URLs via proxy |
| | **FileProxyController** — `/media/secure/{fid}` (accès média+node, Range/206 vidéo) |
| | **ImageStyleProxyController** — Dérivés image styles via `ThumbnailStorage` |
| | **AlbumMediaAccess** — Accès : média visible OU node conteneur visible (cache tags) |
| | **ThumbnailStorage** — Mode LOCAL (`private://albumav_thumbnails/`) ou S3 (`albumav://thumbnails/`) |
| | **AlbumVideoThumbnail** — Génération vignettes vidéo FFmpeg + stockage config |
| **Hooks s3fs** | `s3fs_upload_params_alter`, `s3fs_copy_params_alter`, `s3fs_command_params_alter` (normalise clés + retire ACL public) |
| **Hooks core** | `file_download` (vignettes locales), `image_style_flush` (nettoyage dérivées relocalisées), `media_thumbnails_media_thumbnail_info_alter` (remplace plugin vidéo) |
| **Scripts migration** | `move_albumav_keys_out_of_segment.php` (legacy `albumav/` segment), `relocate_media_thumbnails.php` (vignettes → storage config) |
| **Routes** | `/media/secure/{fid}`, `/media/secure/style/{style}/{fid}` (accès custom) |
| **Dépendances** | `s3fs`, `media_album_av_common` (services), `media_album_av` (settings) |

**Schéma URI** : `albumav://[key_prefix/]ArborescenceTaxonomie/fichier.ext`
- `key_prefix` configurable via `$settings['media_album_s3.key_prefix']` (ex: `public/dev10_pc`)

---

## 🔗 Matrice d'interdépendances

| Module | media_album_av | media_album_av_common | media_album_fancybox | media_album_light_table_style | media_drop | media_album_s3 |
|--------|:--------------:|:---------------------:|:--------------------:|:-----------------------------:|:----------:|:--------------:|
| **media_album_av** | — | **requis** (services) | **requis** (galerie) | **requis** (backoffice) | **requis** (upload) | **requis** (stockage) |
| **media_album_av_common** | — | — | optionnel | optionnel | optionnel | optionnel |
| **media_album_fancybox** | utilise config | utilise services | — | — | — | — |
| **media_album_light_table_style** | utilise config | **requis** (services) | — | — | utilise style | utilise ThumbnailStorage |
| **media_drop** | utilise config | **requis** (services) | — | **requis** (style vue) | — | utilise ThumbnailStorage, AlbumStorageResolver |
| **media_album_s3** | utilise config/settings | **requis** (services) | — | utilise ThumbnailStorage | utilise resolver | — |

**Légende** : **requis** = dépendance dure (module requis activé) | **utilise** = dépendance souple (service si dispo)

---

## 🗂️ Configuration partagée (`media_album_av.settings`)

| Clé | Description | Modules concernés |
|-----|-------------|-------------------|
| `prefered_thumbnail_storage` | `local` \| `s3` | `media_album_s3`, `media_album_light_table_style` |
| `prefered_media_directory` | Vocabulaire taxonomie répertoires | `media_drop`, `media_album_s3`, `media_album_av_common` |
| `author_fields` | Mapping bundle media → champ auteur | `media_album_av` (sync auteurs) |
| `node_authors_field` | Champ node pour auteurs concaténés | `media_album_av` |
| `grouping_config_field` | Champ node config groupement (JSON) | `media_album_av_common`, `media_album_light_table_style` |
| `export_retention_hours` | Rétention exports (défaut 24h) | `media_album_av` |
| `browser_initial_directory` | `root` \| `album` (navigateur médias) | `media_album_av` |

---

## 📊 Flux de données principaux

### Upload → Stockage → Affichage

```
┌─────────────┐     ┌──────────────────┐     ┌────────────────────┐
│  media_drop │────▶│  AlbumStorage    │────▶│  albumav:// (S3)   │
│  (Upload)   │     │  Resolver        │     │  (media_album_s3)  │
└─────────────┘     └────────┬─────────┘     └────────┬───────────┘
                             │                        │
                             ▼                        ▼
                    ┌──────────────────┐     ┌────────────────────┐
                    │  AlbumMedia      │     │  ThumbnailStorage  │
                    │  Manager         │     │  (local/S3)        │
                    └────────┬─────────┘     └────────┬───────────┘
                             │                        │
                             ▼                        ▼
                    ┌──────────────────┐     ┌────────────────────┐
                    │ media_album_av   │◀───▶│ media_album_       │
                    │ (galerie Fancybox│     │ light_table_style  │
                    │  ou Light Table) │     │  (backoffice)      │
                    └──────────────────┘     └────────────────────┘
```

### Sécurité (Accès fichiers)

```
Requête /media/secure/{fid}
         │
         ▼
┌────────────────────────┐
│ FileProxyController::  │
│ access()               │
└───────────┬────────────┘
            │
            ▼
┌────────────────────────┐
│ AlbumMediaAccess::     │
│ fileAccess()           │
└───────────┬────────────┘
            │
      ┌─────┴─────┐
      ▼           ▼
   Média visible?  Node conteneur visible?
      │               │
      └───────┬───────┘
              ▼
         ACCÈS AUTORISÉ
         (cache tags: file, media, node)
```

---

## 🛠️ Commandes Drush utiles

| Commande | Description |
|----------|-------------|
| `drush php:script web/modules/custom/media_album_s3/scripts/move_albumav_keys_out_of_segment.php --apply` | Migration clés S3 legacy → nouveau layout |
| `drush php:script web/modules/custom/media_album_s3/scripts/relocate_media_thumbnails.php --apply` | Relocalisation vignettes selon config |
| `drush php:script web/modules/custom/media_album_s3/scripts/relocate_media_thumbnails.php --apply --cleanup-orphans` | + nettoyage orphelins |
| `drush ev '\Drupal::service("media_album_av_common.album_storage_resolver")->resolve(123);'` | Test résolution stockage album |
| `drush config:get media_album_av.settings` | Voir config globale |

---

## 📝 Fichiers de configuration clés

| Module | Fichiers YAML importants |
|--------|-------------------------|
| `media_album_av` | `config/install/media_album_av.settings.yml`, `config/optional/views.view.media_album_av.yml` |
| `media_album_av_common` | `config/install/media_album_av.settings.yml` (migré), `config/optional/views.view.media_album_av_editor.yml` |
| `media_album_fancybox` | `config/optional/views.view.media_album_av.yml` (style fancybox) |
| `media_album_light_table_style` | `config/optional/views.view.media_drop_manage.yml`, `views.view.media_album_av_editor.yml` |
| `media_drop` | `config/optional/views.view.media_drop_manage.yml`, `media_drop.settings.yml` |
| `media_album_s3` | `media_album_s3.settings.yml` (migré), `settings.php` → `$settings['media_album_s3.key_prefix']` |

---

## 🎯 Points d'attention pour la production

1. **Ordre d'activation** : `media_album_av_common` → `media_album_s3` → `media_album_av` → `media_album_fancybox` / `media_album_light_table_style` → `media_drop`
2. **S3fs** doit être configuré **avant** activation de `media_album_s3` (bucket, root_folder, credentials)
3. **Media Directories** requis pour taxonomie répertoires (utilisé par `media_drop`, `media_album_s3`, `media_album_av_common`)
4. **Clé S3** : `$settings['media_album_s3.key_prefix']` dans `settings.php` (ex: `public/dev10_pc`)
5. **Permissions** : `bypass albumav secure access` pour admins seulement
5. **Cron** : `media_album_av_cron()` purge exports expirés (config `export_retention_hours`)

---

**Document généré le** : 30 novembre 2026  
**Emplacement** : `/var/www/html/dev10/web/modules/custom/media_album_av/ARCHITECTURE_ECOSYSTEM.md`