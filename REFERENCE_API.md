# Référence API — écosystème Media Album AV

**Dernière mise à jour** : 24 décembre 2026
**Module principal** : `web/modules/custom/media_album_av` (Drupal 10, PHP 8.4)

> Ce document décrit l'API PHP publique actuelle du module `media_album_av`, puis les API utiles des modules associés. Il remplace la précédente version du 30 novembre 2026, qui contenait des classes supprimées, des signatures obsolètes et des services non déclarés.
>
> Pour les règles de visibilité publique, utiliser aussi `media_album_av_common/ALBUM_PUBLIQUE.md`. Pour les parcours d'administration et d'utilisation, utiliser `media_album_av/GUIDE_UTILISATEUR_ADMIN.md`.

## Périmètre et conventions

- **Inventaire du module principal** : 40 fichiers PHP dans `media_album_av/src/` (39 classes + 1 trait), hors tests et hors sous-module `modules/media_album_av_phash`.
- Les signatures ci-dessous sont les méthodes **publiques** telles qu'elles sont déclarées dans le code. Les méthodes `protected`/`private` ne font pas partie de l'API publique.
- Les descriptions `{@inheritdoc}` du code sont remplacées par le rôle réel de la méthode lorsqu'il est utile.
- Les modules associés sont documentés de manière ciblée : services, contrôleurs, formulaires, plugins et points d'extension structurants.
- Les services du module principal sont dans `media_album_av.services.yml`, les routes dans `media_album_av.routing.yml`, les permissions dans `media_album_av.permissions.yml`.

---

## 1. Services du module `media_album_av`

### `media_album_av.album_config` — `AlbumConfigService`

Fichier : `src/Service/AlbumConfigService.php`
Source centralisée de la configuration `media_album_av.settings`.

- `static isAllowedStorageScheme(?string $scheme): bool` — Vérifie si un scheme de stockage est autorisé pour les fichiers album.
- `__construct(ConfigFactoryInterface $config_factory)`
- `getAlbumContentType(): string` — Type de contenu album configuré (défaut `media_album_av`).
- `getEventVocabulary(): ?string` — Vocabulaire Événement configuré.
- `getEventGroupVocabulary(): ?string` — Vocabulaire Event Group configuré.
- `getEventGroupField(): string` — Nom du champ Event Group.
- `getDefaultGroupingHierarchy(): array` — Hiérarchie de groupement par défaut des nouveaux albums.
- `getPreferredMediaDirectoryVocabulary(): ?string` — Vocabulaire préféré des répertoires média.
- `getDateField(): string`, `getEventField(): string`, `getCaptionField(): string`, `getMediaCaptionField(): string`, `getDirectoryField(): string`
- `getStorageField(): string`, `getThumbnailStorageField(): string` — Champs de politique de stockage par album.
- `getPreferredStorageLocation(): string`, `getPreferredThumbnailStorage(): string` — Valeurs globales par défaut.
- `getPreferredImageStyle(): string`, `getPreferredThumbnailStyle(): string`, `getPreferredLightTableStyle(): string` — Styles d'image par défaut.

### `media_album_av.configured_fields` — `ConfiguredFieldsService`

Fichier : `src/Service/ConfiguredFieldsService.php`

- `__construct(ConfigFactoryInterface $config_factory)`
- `getMomentField(string $media_type_id): ?string`
- `getMomentFieldConfig(string $media_type_id): ?array` — Configuration complète du champ Moment (nom, autocreate).
- `getAuthorField(string $media_type_id): ?string`
- `isMomentAutocreateEnabled(string $media_type_id): bool`

### `media_album_av.create` — `MediaAlbumAvCreateService`

Fichier : `src/Service/MediaAlbumAvCreateService.php`
Encapsule les valeurs de création d'album, les options de stockage et leur application au nœud.

- `__construct(AlbumConfigService $album_config, EntityFieldManagerInterface $entity_field_manager)`
- Getters de configuration : `getAlbumContentType()`, `getEventVocabulary()`, `getPreferredMediaDirectoryVocabulary()`, `getDateField()`, `getEventField()`, `getCaptionField()`, `getDirectoryField()`, `getStorageField()`, `getThumbnailStorageField()`, `getPreferredStorageLocation()`, `getPreferredThumbnailStorage()`
- `getStorageLocationOptions(): array`, `getThumbnailStorageOptions(): array`
- `applyStoragePolicy(array &$node_data, array $values, string $content_type): void` — Applique la politique de stockage aux données du nœud, comme `CreateAlbumForm::submitForm()`.
- `applyStorageToNode(NodeInterface $node, array $storage_values, bool $save = TRUE): void` — Applique la politique à un nœud album existant.

### `media_album_av.secure_token` — `SecureTokenService`

Fichier : `src/Service/SecureTokenService.php`
Génération et validation des jetons HMAC des téléchargements de fichiers.

- `__construct(PrivateKey $private_key, ConfigFactoryInterface $config_factory, KeyValueExpirableFactoryInterface $key_value_expirable_factory, LockBackendInterface $lock)`
- `getTokenTtl(): int`
- `generateToken(string $render_id, AccountInterface $account, ?string $file = NULL): string`
- `validateToken(Request $request, AccountInterface $account, ?string $file = NULL): bool`
- `static deriveKey(?string $private_key, ?string $hash_salt): string`
- `static calculateHmacStatic(string $data): string`
- `static generateTokenStatic(string $render_id, AccountInterface $account, ?string $file = NULL): string`

> Le trait `HmacValidatorTrait` n'existe plus dans le module ; les responsabilités HMAC sont portées par ce service et les contrôleurs de téléchargement.

### `media_album_av.file_inspector` — `MediaAlbumAvFileInspector`

Fichier : `src/Service/MediaAlbumAvFileInspector.php`
Inspection des fichiers sources et dérivés, y compris l'existence réelle sur S3.

- `__construct(EntityTypeManagerInterface $entity_type_manager, StreamWrapperManagerInterface $stream_wrapper_manager, ConfigFactoryInterface $config_factory, LoggerChannelFactoryInterface $logger_factory, S3fsServiceInterface $s3fs_service, ?RemoteFileStatusService $remote_file_status = NULL)`
- `getMediaPath(MediaInterface $media): string`
- `getSourceFiles(MediaInterface $media): array` — Fichiers sources et statut réel.
- `getFileStatus(string $uri): array`
- `isS3Uri(string $uri): bool`
- `getS3Key(string $uri): ?string`
- `formatBytes(int $bytes): string`

### `media_album_av.integrity_checker` — `MediaAlbumAvIntegrityChecker`

Fichier : `src/Service/MediaAlbumAvIntegrityChecker.php`

- `__construct(MediaAlbumAvFileInspector $file_inspector)`
- `check(): array` — Détecte références cassées et fichiers manquants.
- `repair(array $nids = [], bool $remove_missing_files = FALSE): array` — Répare les incohérences et retourne un tableau de résultat ; les paramètres incluent désormais la suppression optionnelle des références à des fichiers manquants.

### `media_album_av.checker` — `MediaAlbumAvChecker`

Fichier : `src/Service/MediaAlbumAvChecker.php`

- `__construct(EntityTypeManagerInterface $entityTypeManager, FileSystemInterface $fileSystem, MediaAlbumAvFileInspector $file_inspector)`
- `getAlbumsDetails(): array` — Tous les albums et leurs références média.
- `getAlbumDetails(int $nid, array $selected = ['references', 'files', 'storage_config']): ?array` — Détails d'un album avec sections optionnelles.

### `media_album_av.derivative_generator` — `DerivativeGenerator`

Fichier : `src/Service/DerivativeGenerator.php`

- `__construct(ImageFactory $image_factory, FileSystemInterface $file_system, StreamWrapperManagerInterface $stream_wrapper_manager, LoggerChannelFactoryInterface $logger_factory, ?RemoteFileStatusService $remote_file_status = NULL)`
- `generate(ImageStyleInterface $style, string $source_uri, string $derivative_uri): bool`
- `generateFromLocal(ImageStyleInterface $style, string $local_path, string $derivative_uri): bool`
- `waitForFile(string $uri): void`

### `media_album_av.derivatives_maintenance` — `MediaAlbumAvDerivativesMaintenance`

Fichier : `src/Service/MediaAlbumAvDerivativesMaintenance.php`

- `__construct(EntityTypeManagerInterface $entity_type_manager, ?DerivativeGenerator $derivative_generator = NULL)`
- `regenerateAll(bool $force_regenerate = FALSE): array`

### `media_album_av.video_thumbnail_generator` — `VideoThumbnailGenerator`

Fichier : `src/Service/VideoThumbnailGenerator.php`

- `__construct(DerivativePlacementService $derivative_placement, FileSystemInterface $file_system, LoggerInterface $logger, ConfigFactoryInterface $config_factory, ?RemoteFileStatusService $remote_file_status = NULL)`
- `generateThumbnail(string $source_uri, ?int $album_id = NULL, int $time_offset = 1, ?int $width = NULL): ?File`

### `media_album_av.storage_migration` — `MediaAlbumAvStorageMigration`

Fichier : `src/Service/MediaAlbumAvStorageMigration.php`

- `__construct(EntityTypeManagerInterface $entity_type_manager, FileSystemInterface $file_system, StreamWrapperManagerInterface $stream_wrapper_manager, LoggerInterface $logger, ?RemoteFileStatusService $remote_file_status = NULL)`
- `collectMediaIds(array $nids): array`
- `migrateSingleMedia(int $mid, string $target_scheme, bool $regenerate_derivatives = TRUE): array`
- `migrateAlbums(array $nids, string $target_scheme, bool $regenerate_derivatives = TRUE): array`

### `media_album_av.export_import` — `MediaAlbumAvExportImport`

Fichier : `src/Service/MediaAlbumAvExportImport.php`
Export/import par lots, archives découpées et reprise d'upload.

- `static resolveStagingScheme(?string $scheme): string`
- `static stagingBaseUri(?string $scheme = NULL): string`
- `static isStagingUri(string $uri): bool` — Valide qu'un URI est bien sur un scheme de staging autorisé.
- `__construct(EntityTypeManagerInterface $entity_type_manager, FileSystemInterface $file_system, LoggerInterface $logger, ?RemoteFileStatusService $remote_file_status = NULL)`
- `prepareExport(int $nid, string $destination): ?array`
- `exportSingleMedia(array &$manifest, int $mid): array`
- `finalizeExport(array $manifest, int $part_size = 0): array`
- `recordExport(int $nid, string $destination, array $archives): void`
- `purgePreviousAlbumExports(int $nid, string $except_destination): int`
- `deleteExportPackage(array $entry): void`
- `purgeExpiredExports(int $max_age): array`
- `createArchive(string $directory): ?string`
- `splitArchive(string $archive_uri, int $part_size): array`
- `combineWithProgress(string $archive_uri, array $parts, array &$context): ?string`
- `assembleWithProgress(string|array $source, array &$context, ?string $staging_scheme = NULL): ?string`
- `preparePartsForCombine(array $part_uris, ?string $staging_scheme = NULL): ?array`
- `extractWithProgress(string $archive_uri, string $destination, array &$context): bool`
- `importSingleMediaFromDir(string $extract_dir, int $index, string $target_scheme, array &$mid_map): array`
- `finalizeImportFromDir(string $extract_dir, array $mid_map, ?array $storage_values = NULL): array`

---

## 2. Contrôleurs et trait

### `AlbumFileDownloadController`

Fichier : `src/Controller/AlbumFileDownloadController.php`

- `download(Request $request, $scheme = 'private'): Response` — Téléchargement sécurisé d'un fichier privé après validation du jeton et des droits.

> Les méthodes historiques `buildUri()` et `fileIsReferencedByAlbum()` n'existent plus dans ce contrôleur.

### `AlbumImageStyleDownloadController`

Fichier : `src/Controller/AlbumImageStyleDownloadController.php`

- `deliver(Request $request, $scheme, ImageStyleInterface $image_style, string $required_derivative_scheme): Response`

### `DownloadSafetyTrait`

Fichier : `src/Controller/DownloadSafetyTrait.php` — Confinement des chemins cibles des téléchargements.

- `static isSafeFileTarget(string $target): bool`
- `static isUnderSchemeRoot(string $realpath, string $scheme): bool`
- `static relocateThumbnailDerivativeTarget(string $target): ?string`

### `ExportDownloadController`

Fichier : `src/Controller/ExportDownloadController.php`

- `download(Request $request): BinaryFileResponse`
- `probe(Request $request): JsonResponse` — Taille/entête d'une archive pour l'interface de progression.
- `done(Request $request): JsonResponse` — Marque le téléchargement comme terminé et supprime l'auto-téléchargement.

### `ExportUploadController`

Fichier : `src/Controller/ExportUploadController.php`

- `status(Request $request): JsonResponse` — État d'un upload pour reprise.
- `upload(Request $request): JsonResponse` — Reçoit un chunk d'archive (POST JSON, contenu base64).
- `importProgress(Request $request): JsonResponse` — Progression de l'assemblage/extraction d'un import.

### `FileProxyController`

Fichier : `src/Controller/FileProxyController.php` — Proxy sécurisé des fichiers `albumav://` sur S3.

- `__construct(EntityTypeManagerInterface $entity_type_manager, AlbumMediaAccess $album_access, ?PresignedUrlGenerator $presigned_url_generator = NULL, ?RemoteFileStatusService $remote_file_status = NULL)`
- `static create(ContainerInterface $container)`
- `access($fid, AccountInterface $account): AccessResultInterface`
- `serve($fid, Request $request)`
- `sample($fid, $max_bytes, Request $request)` — Sert un échantillon borné d'un fichier.

### `ImageStyleProxyController`

Fichier : `src/Controller/ImageStyleProxyController.php` — Sert les dérivés de styles d'image.

- `__construct(EntityTypeManagerInterface $entity_type_manager, AlbumMediaAccess $album_access, DerivativePlacementService $derivative_placement, FileSystemInterface $file_system, LockBackendInterface $lock, MimeTypeGuesserInterface $mime_type_guesser, DerivativeGenerator $derivative_generator, ?RemoteFileStatusService $remote_file_status = NULL)`
- `static create(ContainerInterface $container)`
- `access($image_style, $fid, AccountInterface $account): AccessResultInterface`
- `serve($image_style, $fid, Request $request)`

### `MediaAlbumAvDashboardController`

Fichier : `src/Controller/MediaAlbumAvDashboardController.php`

- `__construct(EntityTypeManagerInterface $entity_type_manager)`
- `static create(ContainerInterface $container)`
- `overview(): array` — Page tableau de bord et statistiques des albums.

### `TaxonomyManagerController`

Fichier : `src/Controller/TaxonomyManagerController.php`

- `__construct(EntityTypeManagerInterface $entity_type_manager, AlbumConfigService $album_config, DirectoryService $directory_service)`
- `static create(ContainerInterface $container)`
- `modal($vocabulary_id)` — Page modale de gestion de taxonomie.
- `getTreeJson($vocabulary_id)` — Arbre JSON pour jsTree.
- `modalContent($vocabulary_id)` — Contenu HTML chargé en AJAX.

---

## 3. Formulaires

### `CreateAlbumForm`

Fichier : `src/Form/CreateAlbumForm.php`

- `__construct(EntityTypeManagerInterface $entity_type_manager, EntityFieldManagerInterface $entity_field_manager, RendererInterface $renderer, AlbumConfigService $album_config, MediaAlbumAvCreateService $create_service, CaptionFieldsProvider $caption_fields)`
- `static create(ContainerInterface $container): static`
- `getFormId()`
- `buildForm(array $form, FormStateInterface $form_state)`
- `submitForm(array &$form, FormStateInterface $form_state)` — Crée le nœud album avec les valeurs de stockage, taxonomies et champs de légende ; le statut publié est géré à la création.

### `DeleteAlbumForm`

Fichier : `src/Form/DeleteAlbumForm.php`

- `__construct(EntityTypeManagerInterface $entity_type_manager, MessengerInterface $messenger, LoggerChannelFactoryInterface $logger_factory)`
- `static create(ContainerInterface $container)`
- `getFormId()`
- `buildForm(array $form, FormStateInterface $form_state, ?Node $node = NULL)`
- `submitForm(array &$form, FormStateInterface $form_state)`
- `cancel(array &$form, FormStateInterface $form_state)`

### `MediaAlbumAvCheckForm`

Fichier : `src/Form/MediaAlbumAvCheckForm.php`

- `__construct(MediaAlbumAvChecker $checker, ?MediaAlbumAvIntegrityChecker $integrity_checker = NULL)`
- `static create(ContainerInterface $container)`
- `getFormId()`
- `buildForm(array $form, FormStateInterface $form_state)`
- `submitRepair(array &$form, FormStateInterface $form_state): void`
- `submitForm(array &$form, FormStateInterface $form_state)`
- Callbacks batch : `collectAlbumsBatch(array $selected, array &$context): void`, `checkAlbumsBatch(array $selected, array &$context): void`, `finishCheckBatch(array $selected, array &$context): void`, `batchFinished(bool $success, array $results, array $operations): void`

### `MediaAlbumAvRepairForm`

Fichier : `src/Form/MediaAlbumAvRepairForm.php`

- `__construct(MediaAlbumAvIntegrityChecker $checker)`
- `static create(ContainerInterface $container)`
- `getFormId()`
- `buildForm(array $form, FormStateInterface $form_state)`
- `submitForm(array &$form, FormStateInterface $form_state)`
- `cancel(array &$form, FormStateInterface $form_state)`

### `MediaAlbumAvExportImportForm`

Fichier : `src/Form/MediaAlbumAvExportImportForm.php`

- `__construct(MediaAlbumAvExportImport $export_import, MediaAlbumAvCreateService $album_create, EntityTypeManagerInterface $entity_type_manager)`
- `static create(ContainerInterface $container)`
- `getFormId()`
- `buildForm(array $form, FormStateInterface $form_state)`
- `submitForm(array &$form, FormStateInterface $form_state)`
- Export : `exportSubmit(array &$form, FormStateInterface $form_state)`, `static processExportMedia(array $manifest, int $mid, array &$context): void`, `static finishExport(array $manifest, int $part_size, bool $auto_download, array &$context): void`, `static finishedExport(bool $success, array $results, array $operations): void`, `clearDownloadsSubmit(array &$form, FormStateInterface $form_state)`
- Import : `importSubmit(array &$form, FormStateInterface $form_state)`, `static assembleImportPackage(string|array $source, string $staging_scheme, array &$context): void`, `static extractImportPackage(string $staging_scheme, array &$context): void`, `static importMediaBatch(string $target_scheme, array &$context): void`, `static finishImport(array &$context): void`, `static finishedImport(bool $success, array $results, array $operations): void`

### `MediaAlbumAvMigrateForm`

Fichier : `src/Form/MediaAlbumAvMigrateForm.php`

- `__construct(MediaAlbumAvStorageMigration $migration)`
- `static create(ContainerInterface $container)`
- `getFormId()`
- `buildForm(array $form, FormStateInterface $form_state)`
- `submitForm(array &$form, FormStateInterface $form_state)`
- `static processMedia(int $mid, string $target_scheme, bool $regenerate_derivatives, array &$context): void`
- `static finished(bool $success, array $results, array $operations): RedirectResponse`

### `MediaAlbumAvRegenerateDerivativesForm`

Fichier : `src/Form/MediaAlbumAvRegenerateDerivativesForm.php`

- `__construct(EntityTypeManagerInterface $entity_type_manager, DerivativePlacementService $derivative_placement, ?DerivativeGenerator $derivative_generator = NULL, ?VideoThumbnailGenerator $video_thumbnail_generator = NULL, ?RemoteFileStatusService $remote_file_status = NULL, $grouping_config_service = NULL)`
- `static create(ContainerInterface $container)`
- `getFormId(): string`
- `buildForm(array $form, FormStateInterface $form_state): array`
- `submitForm(array &$form, FormStateInterface $form_state): void`
- Batch : `collectMediaFilesBatch(array &$context): void`, `regenerateMediaDerivativesBatch(array $style_ids, bool $force, int $limit, array &$context): void`, `regenerateVideoThumbnailsBatch(bool $force, array $style_ids, array &$context): void`, `batchFinished(bool $success, array $results, array $operations, ?string $elapsed = NULL): RedirectResponse`

### `MediaAlbumAvSettingsForm`

Fichier : `src/Form/MediaAlbumAvSettingsForm.php`

- `__construct(EntityTypeManagerInterface $entity_type_manager, EntityFieldManagerInterface $entity_field_manager)`
- `static create(ContainerInterface $container): static`
- `getFormId(): string`
- `buildForm(array $form, FormStateInterface $form_state): array`
- `static updateMultiAlbumTermsAjax(array &$form, FormStateInterface $form_state): array`
- `validateForm(array &$form, FormStateInterface $form_state): void`
- `submitForm(array &$form, FormStateInterface $form_state): void`

### `MediaAlbumAvVideoForm`

Fichier : `src/Form/MediaAlbumAvVideoForm.php`

- `__construct(MediaSaver $mediaSaver, FileSystemInterface $fileSystem, EntityTypeManagerInterface $entityTypeManager)`
- `static create(ContainerInterface $container)`
- `getFormId()`
- `buildForm(array $form, FormStateInterface $form_state)`
- `static getVideoProbe(int $fid): ?array`
- `submitForm(array &$form, FormStateInterface $form_state)`
- Actions : `submitRemux(array &$form, FormStateInterface $form_state)`, `submitTranscode(array &$form, FormStateInterface $form_state)`, `submitDelete(array &$form, FormStateInterface $form_state)`, `submitRescan(array &$form, FormStateInterface $form_state)`
- Batch suppression : `static batchDeleteOne(int $fid, array &$context): void`, `static batchDeleteFinished(bool $success, array $results, array $operations): void`
- Batch rescan : `static batchRescanOne(int $fid, array &$context): void`, `static batchRescanFinished(bool $success, array $results, array $operations): void`
- Batch correction S3 : `static batchDownloadOne(int $fid, string $mode, array &$context): void`, `static batchProcessOne(int $fid, string $mode, array &$context): void`, `static batchUploadOne(int $fid, string $mode, array &$context): void`, `static batchFinished(bool $success, array $results, array $operations): void`

---

## 4. Plugins, champ personnalisé et routage

### `AlbumDirectoryBrowser` (Entity Browser widget)

Fichier : `src/Plugin/EntityBrowser/Widget/AlbumDirectoryBrowser.php` — Étend `DirectoryBrowser` pour transmettre le contexte album.

- `static create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition)`
- `__construct(array $configuration, $plugin_id, $plugin_definition, $event_dispatcher, $entity_type_manager, $validation_manager, $current_user, RouteMatchInterface $route_match, $module_handler, $config_factory, $theme_manager)`
- `getForm(array &$original_form, FormStateInterface $form_state, array $additional_widget_parameters)`

### `MediaAlbumMediaReference` (Field Type)

Fichier : `src/Plugin/Field/FieldType/MediaAlbumMediaReference.php` — Référence média avec visibilité et accès par album.

- `static schema(FieldStorageDefinitionInterface $field_definition)`
- `isEmpty()`
- `isInAlbumGallery(): bool`, `setInAlbumGallery(bool $visible): self`
- `isVisuPublic(): bool`, `setVisuPublic(bool $public): self`
- `getAllowedRoles(): array`, `setAllowedRoles(array $roles): self`
- `getAllowedUsers(): array`, `setAllowedUsers(array $users): self`
- `access(AccountInterface $account): bool`
- `static propertyDefinitions(FieldStorageDefinitionInterface $field_definition)`
- `setValue($values, $notify = TRUE)`, `onChange($property_name, $notify = TRUE)`

### Widgets de champ

- `MediaAlbumMediaBrowserWidget` (`src/Plugin/Field/FieldWidget/MediaAlbumMediaBrowserWidget.php`) : `formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state)`, `massageFormValues(array $values, array $form, FormStateInterface $form_state)`
- `MediaAlbumMediaReferenceWidget` (`src/Plugin/Field/FieldWidget/MediaAlbumMediaReferenceWidget.php`) : `formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state)`, `massageFormValues(array $values, array $form, FormStateInterface $form_state)`

### `AlbumVideoThumbnail` (MediaThumbnail)

Fichier : `src/Plugin/MediaThumbnail/AlbumVideoThumbnail.php`

- `__construct(array $configuration, $plugin_id, $plugin_definition, ConfigFactory $config, FileSystemInterface $file_system, LoggerInterface $logger, TranslationInterface $string_translation, DerivativePlacementService $derivative_placement)`
- `static create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): MediaThumbnailBase`
- `createThumbnail($sourceUri)`

### `AlbumDeletionWorker` (QueueWorker)

Fichier : `src/Plugin/QueueWorker/AlbumDeletionWorker.php`

- `__construct(array $configuration, $plugin_id, array $plugin_definition, EntityTypeManagerInterface $entity_type_manager, LoggerChannelFactoryInterface $logger_factory, TranslationInterface $string_translation, FileUsageInterface $file_usage, QueueFactory $queue_factory, TimeInterface $time)`
- `static create(ContainerInterface $container, array $configuration, $plugin_id, array $plugin_definition)`
- `processItem($data)`

### `MediaUnifiedField` (Views Field)

Fichier : `src/Plugin/views/field/MediaUnifiedField.php`

- `query()` — Sans effet sur la requête SQL.
- `buildOptionsForm(&$form, FormStateInterface $form_state)` — Sélection des champs média et du mode d'affichage.
- `render(ResultRow $values)` — Rend le premier champ média pertinent (photo/vidéo).

### `RouteSubscriber`

Fichier : `src/Routing/RouteSubscriber.php` — Altérations de routes (construction du formulaire album, etc.). Service `media_album_av.route_subscriber`.

### Commandes Drush

- `LifecycleTestCommand::lifecycleTest(): void` — Déroule le cycle de vie complet d'un album.
- `UninstallCommand::uninstall(array $options = ['force-delete' => FALSE, 'yes' => FALSE]): void` — Désinstallation forcée avec suppression optionnelle du contenu.

---

## 5. Routes et permissions

### Routes (`media_album_av.routing.yml`)

| Route | Chemin | Entrée | Permission principale |
|---|---|---|---|
| `media_album_av.dashboard` | `/admin/config/media/media-album-av` | `MediaAlbumAvDashboardController::overview` | `media_album_av.access_media_album_dashboard` |
| `media_album_av.settings` | `/admin/config/media/media-album-av/settings` | `MediaAlbumAvSettingsForm` | `media_album_av.administer_settings` |
| `media_album_av.create_album` | `/admin/content/media-album/create` | `CreateAlbumForm` | `media_album_av.create_album` |
| `media_album_av.taxonomy_manager` | `/admin/content/media-album/taxonomy/{vocabulary_id}` | `TaxonomyManagerController::modal` | `media_album_av.create_album` |
| `media_album_av.taxonomy_manager_content` | `.../taxonomy/{vocabulary_id}/content` | `TaxonomyManagerController::modalContent` | `media_album_av.create_album` |
| `media_album_av.taxonomy_manager_api` | `.../taxonomy/{vocabulary_id}/api` | `TaxonomyManagerController::getTreeJson` | `media_album_av.create_album` |
| `media_album_av.repair_references` | `/admin/content/media-album-av/repair` | `MediaAlbumAvRepairForm` | `media_album_av.repair_references` |
| `media_album_av.check_albums` | `/admin/content/media-album-av/check` | `MediaAlbumAvCheckForm` | `media_album_av.administer_settings` |
| `media_album_av.videos` | `/admin/content/media-album-av/videos` | `MediaAlbumAvVideoForm` | `media_album_av.administer_settings` |
| `media_album_av.migrate_storage` | `/admin/content/media-album-av/migrate` | `MediaAlbumAvMigrateForm` | `media_album_av.migrate_storage` |
| `media_album_av.export_import` | `/admin/content/media-album-av/export-import` | `MediaAlbumAvExportImportForm` | `media_album_av.export_import` |
| `media_album_av.export_download` | `/admin/content/media-album-av/export-download` | `ExportDownloadController::download` | `media_album_av.export_import` |
| `media_album_av.export_probe` | `/admin/content/media-album-av/export-probe` | `ExportDownloadController::probe` | `media_album_av.export_import` |
| `media_album_av.export_done` | `/admin/content/media-album-av/export-done` (POST) | `ExportDownloadController::done` | `media_album_av.export_import` |
| `media_album_av.export_upload_status` | `/admin/content/media-album-av/export-upload-status` | `ExportUploadController::status` | `media_album_av.export_import` |
| `media_album_av.export_upload` | `/admin/content/media-album-av/export-upload` (POST) | `ExportUploadController::upload` | `media_album_av.export_import` |
| `media_album_av.export_import_progress` | `/admin/content/media-album-av/export-import-progress` | `ExportUploadController::importProgress` | `media_album_av.export_import` |
| `media_album_av.regenerate_derivatives` | `/admin/content/media-album-av/regenerate-derivatives` | `MediaAlbumAvRegenerateDerivativesForm` | `media_album_av.administer_settings` |
| `media_album_av.delete_album` | `/admin/content/media-album-av/delete/{node}` | `DeleteAlbumForm` | `media_album_av.delete_album` + accès entité `node.delete` |
| `media_album_av.file_proxy` | `/media/secure/{fid}` (GET, HEAD) | `FileProxyController::serve` | `_custom_access` `FileProxyController::access` |
| `media_album_av.file_sample` | `/media/secure/{fid}/sample/{max_bytes}` | `FileProxyController::sample` | `_custom_access` |
| `media_album_av.style_proxy` | `/media/secure/style/{image_style}/{fid}` | `ImageStyleProxyController::serve` | `_custom_access` |

> Les routes `export_done` et `export_upload` valident le CSRF via l'en-tête `X-CSRF-Token` dans le contrôleur. Ne pas ajouter `_csrf_token: 'TRUE'` à ces routes : le mécanisme coeur lirait le paramètre `token` de la requête, ce qui provoquerait un 403.

### Permissions (`media_album_av.permissions.yml`)

- `media_album_av.administer_settings` — Configurer le module et accéder aux outils de maintenance/configuration.
- `media_album_av.access_media_album_dashboard` — Voir le tableau de bord et les liens d'édition/galerie qu'il expose.
- `media_album_av.create_album` — Créer des albums et gérer les taxonomies depuis l'interface de création.
- `media_album_av.repair_references` — Vérifier et réparer les références cassées.
- `media_album_av.migrate_storage` — Migrer les fichiers vers un autre stockage.
- `media_album_av.export_import` — Exporter et importer des albums.
- `media_album_av.delete_album` — Supprimer des albums avec options média/fichiers.
- `bypass albumav secure access` — Contourner les contrôles d'accès aux fichiers `albumav://` (administration).

---

## 6. Points d'extension et fonctions d'accroche du module principal

### Hooks Drupal notables

- **Formulaires** : `media_album_av_form_alter`, `media_album_av_form_node_form_alter`, `media_album_av_form_entity_browser_media_directories_modal_form_alter`.
- **Cycle de vie des entités** : `media_album_av_entity_presave`, `media_album_av_entity_insert`, `media_album_av_file_presave`, `media_album_av_media_access`.
- **Téléchargements et styles** : `media_album_av_file_download`, `media_album_av_image_style_flush`, `media_album_av_media_thumbnails_media_thumbnail_info_alter`.
- **Vues** : `media_album_av_views_data`, `media_album_av_views_data_alter`.
- **Interface** : `media_album_av_theme`, `media_album_av_page_attachments`, `media_album_av_menu_local_tasks_alter`, `media_album_av_preprocess_media_album_av_dashboard`.
- **Cron** : `media_album_av_cron` (purges d'exports, traitements différés).

### Fonctions utilitaires publiques dans `media_album_av.module`

- `media_album_av_current_album_context(): ?int` — Lit le contexte album de la requête courante.
- `media_album_av_relocate_media_to_album($media, $album): void` — Déplace les fichiers d'un nouveau média vers le stockage de l'album.
- `media_album_av_assign_album_directory($media): void` — Affecte le répertoire album aux nouveaux médias sans répertoire.
- `media_album_av_sync_authors($media): void` — Synchronise les auteurs média avec l'album.
- `media_album_av_get_browser_initial_directory(): ?int` — Répertoire initial du navigateur média pour l'album édité.
- `media_album_av_migrate_album_styles(): array` — Migration des styles au niveau vue vers les réglages d'album.
- `media_album_av_image_style_options(): array` — Callback de valeurs autorisées pour les styles d'image.
- `media_album_av_process_media_attachments(&$form, FormStateInterface $form_state): void` — Rattache les médias sélectionnés à l'album via `AlbumMediaManager`.
- `media_album_av_override_upload_destination(&$form, int $album_id): void` — Réécrit `#upload_location` des éléments `managed_file`.

### Installation et mises à jour

Le fichier `media_album_av.install` contient le schéma, l'installation/désinstallation et les mises à jour `media_album_av_update_10301()` à `media_album_av_update_10325()`. Elles couvrent notamment :

- migration de `field_media_album_av_media` vers le type `media_album_media_reference` ;
- colonnes `in_album_gallery` et `visu_public` ;
- migration Category → Moment et Event Group → taxonomie ;
- champs de styles d'image, light table style et légendes d'album ;
- table d'historique des exports et rétention des exports ;
- nettoyage des références orphelines.

---

## 7. Modules associés

### 7.1 `media_album_av_common` — services et accès partagés

**Accès**
- `AlbumGalleryAccess::access(string $term_id, AccountInterface $account): AccessResultInterface` — Accès à la galerie d'un terme événement.
- `AlbumMediaAccess` — Contrôle d'accès aux fichiers `albumav://`, dérivés et vignettes : `fileAccess`, `thumbnailFileAccess`, `sourceFileAccess`, `generatedThumbnailAccess`, `canAccessFile`, `findReferencingMedia`, `findReferencingMediaThumbnails`, `findReferencingNodes`.

**Services structurants**
- `AlbumMediaAccessService` — Source unique de vérité de la visibilité d'un média dans un album : `canViewMediaInAlbum()`, `filterMediasForAlbum()`, `static matchesLinkRestrictions(...)`.
- `AlbumMediaManager` — Relation album ↔ média : `getAlbumMediaFields`, `resolveAlbumField`, `isMediaCompatible`, `getAlbumMediaIds`, `addMediaToAlbum`, `removeMediaFromAlbum`, `reorderAlbumMedias`.
- `AlbumStorageResolver` — Politique effective de stockage : `resolve($album = NULL): array`, `normalizeScheme()`, getters de champs et valeurs par défaut.
- `DerivativePlacementService` — Emplacement des dérivés/vignettes local ou S3 : `getMode`, `isLocal`, `isS3`, `getDerivativeUri`, `getVideoThumbnailUri`, `getThumbnailFileUri`, `buildVideoThumbnailFilename`.
- `MediaSaver` — Sauvegarde locale-first et pipeline vidéo/EXIF/thumbnail : `saveFile`, `saveFileData`, `saveMediaFromLocal`, `createMedia`, `loadFileByUri`, `loadMediaByFile`, `applyExifOrientation`, `probeVideo`, `applyFaststart`, `transcodeToBrowserMp4`, `buildVideoThumbnail`, `refreshVideoThumbnailFromLocal`, `markVideoChecked`, `markVideoUnchecked`, `computePhashForLocalFile`, `static streamSample`, `static readSample`.
- `MediaUploadService` — Primitives d'upload HTTP : `isChunkedRequest`, `collectUploadedFiles`, `storeFileData`, `guessMimeType`, `checkDuplicateFile`, `normalizePathSegments`, `getUploadFolderSegments`.
- `MediaProcessingService` — Enrichissement différé (thumbnail, EXIF, pHash) : `findStatusFieldName`, `supportsDeferred`, `getStatus`, `setStatus`, `enqueue`, `resetToPending`, `processMedia`, `countByStatus`, `enqueuePendingAndFailed`, `getQueueCount`, `runQueue`, `runManualProcessing`, `processPendingAndFailed`.
- `MediaViewRendererService` — Rendu des vues light table/galeries : `renderEmbeddedMediaView`, `renderMediaView`, `getExecutedView`, `getFieldValue`.
- `TaxonomyHierarchyProvider` / `TaxonomyHierarchySaver` — Lecture et écriture de la hiérarchie de groupement : `getGroupingTaxonomies`, `getTerms`, `buildAlbumPayload`, `getAlbumLevels`, `saveAlbumHierarchy`.
- `AlbumGroupingConfigService` et `AlbumGroupingFieldsService` — Champs de groupement, hiérarchies multi-albums, styles et résumés de configuration.
- `AlbumEditableFieldsService` — Champs éditables par groupe de médias et valeurs par désignation.
- `AlbumLookup` — Retrouve l'album propriétaire à partir d'un URI ou d'un fid.
- `AlbumLogger` — Journalisation par canal avec niveaux configurables (`log`, `debug`, `info`, `notice`, `warning`, `error`).
- `CaptionFieldsProvider` — Options et résolution des champs de légende album/média.
- `DirectoryService` — Arborescence taxonomique de répertoires, création/déplacement/suppression de termes et fichiers.
- `ExifFieldManager` — Création/suppression des champs EXIF des médias.
- `FieldWidgetFactory`, `MediaOrderService`, `UploadProgressService` — Construction de widgets, ordre des médias, progression d'upload.

**Contrôleurs**
- `ActionModalController::open($action_id, $album_grp)` — Modale de configuration d'action.
- `GroupingController::applyGrouping(Request $request)` — Applique le groupement à une vue.
- `HierarchyTermsController::getTerms(NodeInterface $node, string $prefixed_field, Request $request): JsonResponse`
- `MediaOrderController::saveMediaOrder(Request $request)` — Enregistre ordre et groupement.
- `TaxonomyAutocompleteController::autocomplete(Request $request, $vocabularies)` — Autocomplétion canonique.
- `TaxonomyDirectoryController` — CRUD AJAX des termes : `createTerm`, `deleteTerm`, `moveTerm`, `updateTerm`, `getTerm`.

**Plugins et formulaires**
- `ActionConfigForm` — Configuration multi-étapes des actions ; callbacks AJAX `cancelFormAjax`, `submitFormAjax`.
- Actions bulk : `AddMediaToNodeAction`, `AddToAlbumAction`, `BaseAlbumAction`, `BulkEditMediaAction`, `DeleteMediaWithFiles`, `ExtractExifDataAction`, `MoveMediaToAlbumAction`, `MoveMediaToDirectory`, `SetAlbumAccessAction`, `SortMediaAction`.
- `MoveToAlbumBatch` — Traitement batch du déplacement vers album.
- `MediaProcessingWorker` — Worker de la file de traitement différé.
- `GroupingFieldsWidget`, `MediaAlbumProcessingStatusItem` — Widget et champ de statut de traitement.

**Traits utilitaires**
- `AlbumTrait`, `ExifFieldDefinitionsTraitMediaAlbum`, `FieldWidgetBuilderTrait`, `MediaTrait`, `TaxonomyTrait`.

### 7.2 `media_drop` — dépôt et upload média

**Contrôleurs**
- `UploadController` — Upload AJAX, dossiers, liste média, suppression, progression, doublons. Méthodes publiques principales : `uploadPage($depot_token)`, `ajaxUpload($depot_token, Request $request)`, `listFolders`, `createFolder`, `listMedia`, `deleteMedia`, `uploadProgress`, `checkUploadAccess`, `triggerNotification`, `checkDuplicate`.
- `ManageMediaController` — Page de gestion, lancement/reprise du traitement différé : `managePage`, `runProcessingOne`, `runProcessingAjax`, `processingStatus`, `createView`.
- `DepotController` — `listDepots()`, `checkFileFieldPathsAjax(Request $request)`.
- `DraggableFlexGridController::saveOrder(Request $request)`.
- `TaxonomyAutocompleteController` — Sous-classe de compatibilité ; l'implémentation canonique est dans `media_album_av_common`.

**Formulaires**
- `AdminSettingsForm`, `DepotForm`, `DepotCleanupForm`, `DepotDeleteForm`, `MimeMappingForm`, `RunProcessingForm`.

**Services et utilitaires**
- `DepotCleanupService` — `scanDepot`, `cleanupDepot`, `countDepotMedia`, `deleteEmptyDirectories`, `deleteEmptyTerms`.
- `NotificationService` — `notifyUploadBatch`, `notifyUpload`.
- `FieldConfigHelper` — introspection de champs, références et application de valeurs.
- Traits : `FileFieldPathsTrait`, `MediaFieldFilterTrait`, `MediaViewsCleanupTrait`.

**Plugins Views**
- `ProcessingStatusArea`, `DirectoryArgument`, `MediaInfoField`, `DirectoryFilter`, `IncludeChildrenFilter`.

### 7.3 `media_album_light_table_style` — édition light table

**Contrôleurs**
- `AlbumUploadController` — Upload direct dans un album : `checkDuplicate(int $album_id, Request $request)`, `upload(int $album_id, Request $request)`, `progress(string $token)`, `setPublished(int $album_id, Request $request)`.
- `MediaActionController` — Actions et métadonnées de la light table : `getMediaInfo`, `executeAction`, `getActionConfig`, `showActionDialog`, `toggleGallery`, `setMediaDescription`, `getMediaAccess`, `setMediaAccess`, `highlightPhashAlbum`, `highlightPhashSimilar`, `renderActionsToolbar`, `deleteMedia`.

**Formulaires**
- `AlbumAddExistingMediaForm`, `AlbumUploadAttributesForm`, `MediaLightTableActionsForm`.

**Plugins Views**
- `MediaAlbumLightTableStyle` — Plugin de style light table : `buildOptionsForm`, `validateOptionsForm`, `render`, `getMediaFullInfo`.
- `AlbumTitleFilter` — Filtre par titre d'album.

**Services**
- `MediaActionService` — `getAvailableActions()`, `executeActionOnMedia($action_id, array $media_ids, array $configuration = [])`.
- `SimilarityHighlightService` — `isAvailable`, `defaultThreshold`, `clampThreshold`, `highlightAlbum`, `highlightSimilarTo`, `highlightSimilarInLibrary`, `resolveSingleAlbumForMedia`.

### 7.4 `media_album_fancybox` — galerie publique

- `AlbumFancyboxGallery` (plugin Views style) — Options, rendu et groupement de la galerie : `buildOptionsForm`, `render`, `validateOptionsForm`, `submitOptionsForm`, `renderGrouping`, `usesFields`, `getField`.
- `AlbumGalleryStatusController` — `status(Request $request, string $token)`, `menuOpen(string $view_id, string $display_id, string $term_id)`, `renderView(Request $request, string $view_id, string $display_id, string $term_id)`, `cleanup(Request $request, string $token)`.
- `ProcessAlbumTrait` — Logique partagée de traitement des albums/galleries (`getFieldValue`).

> `media_album_glightbox` n'est pas activé dans l'environnement de développement ; Fancybox est l'implémentation de référence.

### 7.5 `media_album_s3` — stockage S3 et statut distant

- `PresignedUrlGenerator` — `readRange(string $uri, int $start, int $end): string|false`, `readRangeStream(string $uri, int $start, int $end)`, `downloadToFile(string $uri, string $dest_path): bool`.
- `RemoteFileStatusService` — `getStatus`, `getFileStatus`, `exists`, `isKnownMissing`, `isS3Uri`, `getS3Key`, `invalidate(?string $uri = NULL)`.
- `AlbumsStream` — Hook de stream wrapper S3 pour l'album : `getType`, `getName`, `getDescription`, `getExternalUrl`, `stream_flush`, `rename` ; force les objets en privé et n'expose jamais d'URL S3 directe.

### 7.6 `media_album_av_phash` — sous-module optionnel

- `PerceptualHashService` — `isAvailable`, `imageBundles`, `hashLocalFile`, `static hammingDistanceHex`, `getMediaHash`, `computeForMedia`, `computeAndStore`, `orderIdsBySimilarity`, `clusterIdsBySimilarity`, `findSimilarIds`, `highlightNodeSimilarities`, `findSimilarInNode`, `findSimilarInLibrary`, `clusterLibrarySimilarities`, `reorderNodeBySimilarity`, `findMediaReferenceField`.
- `PerceptualHashQueueWorker` — Traitement en file des calculs pHash.
- `PerceptualHashComputeCommand::compute(array $options = ['bundle' => '', 'only-missing' => TRUE, 'generate-derivatives' => TRUE, 'limit' => 0])`.
- `PerceptualHashBatchForm` — Traitement batch des hashes.
- `HighlightSimilarMediaAction` — Action de mise en évidence des images similaires.
- `PerceptualHashSort` — Tri Views par similarité perceptuelle.

---

## 8. Remarques de maintenance documentaire

- Toute modification d'une signature publique dans `src/` doit être reportée dans ce document et vérifiée avec les tests du module.
- Les inventaires précédents listaient des éléments inexistants (`AlbumTaxonomyManagerForm`, `HmacValidatorTrait`, méthodes `buildUri()` et `fileIsReferencedByAlbum()`). Ils ne doivent pas être réintroduits sans création effective dans le code.
- Les formulaires de maintenance sont accessibles via les permissions dédiées ; pour le parcours complet de modération, vérifier aussi les permissions `administer media drop` et `manage media` dans Media Drop (voir le guide utilisateur/admin).
