# Guide utilisateur et administrateur — Albums média et collecte Media Drop

Ce guide décrit le fonctionnement quotidien des albums média : création d’un album, collecte des fichiers avec **Media Drop**, modération et affectation des médias, organisation dans l’éditeur visuel, publication et galeries. Il s’adresse aux gestionnaires d’albums, aux modérateurs et aux administrateurs du site.

Les règles détaillées de visibilité publique (`visu_public`) et la matrice de comportement sont documentées dans [`ALBUM_PUBLIQUE.md`](../media_album_av_common/ALBUM_PUBLIQUE.md).

---

## 1. Vocabulaire

| Terme | Signification |
| --- | --- |
| **Album** | Contenu Drupal de type `media_album_av` (un nœud). Il porte le titre, la date, l’événement, le répertoire, les styles d’image, le stockage et la liste ordonnée des médias. |
| **Média** | Entité média Drupal (photo ou vidéo) rattachée à un ou plusieurs albums. |
| **Dépôt (depot)** | Espace de collecte Media Drop identifié par un nom et un jeton dans son URL. |
| **Light table** | Éditeur visuel des albums : grille de vignettes, glisser-déposer, actions de masse, upload direct dans un album. |
| **Galerie frontend** | Restitution publique ou privée des albums par événement, via Fancybox (ou GLightbox si activé). |
| **visu_public** | Réglage porté par le lien album → média permettant de rendre ce média visible publiquement dans une galerie d’album. |

Modules concernés :

- `media_album_av` : dashboard, création et gestion des albums, galeries, export/import, maintenance, vidéos, régénération des dérivées.
- `media_album_av_common` : services partagés, contrôle d’accès des albums et des médias, actions de masse.
- `media_album_light_table_style` : éditeur light table, upload direct, actions de la barre d’outils.
- `media_drop` : dépôts d’upload, collecte de fichiers, vue de gestion/modération des médias déposés.
- `media_album_fancybox` et, le cas échéant, `media_album_glightbox` : galeries frontend.
- `media_album_s3` : stockage privé/S3 (`albumav://`) et livraison contrôlée des fichiers.
- Optionnels : `grouping_hierarchy_ui` (modale de hiérarchie par album), `media_album_av_phash` (empreintes perceptuelles et détection d’images similaires).

---

## 2. Parcours global

1. Un administrateur configure les réglages généraux, les répertoires et, si besoin, un dépôt Media Drop.
2. Les contributeurs déposent leurs fichiers via l’URL du dépôt (ou les gestionnaires utilisent l’upload direct dans un album).
3. Un modérateur ouvre **Media Drop > Manage media**, sélectionne les médias déposés, puis les ajoute ou les déplace vers un album.
4. Un gestionnaire organise l’album dans la light table : ordre, attributs, visibilité des médias, ajout de médias existants.
5. L’album est publié. Les médias autorisés sont visibles dans la galerie de l’événement.
6. Les outils d’administration permettent de contrôler l’intégrité, migrer le stockage, exporter/importer des albums, diagnostiquer les vidéos et régénérer les dérivées.

---

## 3. Créer un album

### 3.1 Accès

- Depuis le dashboard : `/admin/config/media/media-album-av`, bouton **Create Album**.
- Directement : `/admin/content/media-album/create`.
- Permission requise : `media_album_av.create_album`.
- L’accès au dashboard nécessite `media_album_av.access_media_album_dashboard`.

### 3.2 Formulaire de création

Le formulaire est organisé en quatre blocs.

#### Album Information

- **Album Title** *(obligatoire)* : nom de l’album.
- **Album Date** : date de l’album (sans heure).
- **Cover caption field** : champ utilisé comme légende de l’image de couverture (champ album ou champ du média de couverture).
- **Media caption field** : champ utilisé comme légende pour les médias de l’album (champ média ou champ album).
- **Image style (lightbox display)** : dérivée utilisée pour la grande image dans la lightbox.
- **Thumbnail style (carousel)** : dérivée utilisée pour les vignettes du carrousel/quadrillage.
- **Light table image style** : dérivée utilisée pour les vignettes dans la light table.

Les valeurs par défaut proviennent des réglages Media Album AV et peuvent être surchargées pour l’album. Une valeur laissée sur `- None -` n’est pas enregistrée.

#### Media Storage

- **Media storage location** : emplacement des fichiers médias de cet album (par défaut `private`).
- **Derivatives storage location** : emplacement des vignettes et dérivées générées.

L’option de stockage **Album S3** (`albumav://`) nécessite le module `media_album_s3`. Elle n’expose jamais les fichiers par URL S3 directe : la livraison passe par Drupal.

#### Event

- Arbre **Event** : sélection de l’événement associé. Si un vocabulaire Event est configuré, la sélection est obligatoire.
- Arbre **Event Group** : si un vocabulaire Event Group est configuré, sélection du groupe parent (les racines sont sélectionnables ; profondeur par défaut limitée à 1).
- Les arbres permettent aussi d’ajouter, modifier, supprimer et réordonner les termes directement depuis le formulaire. La route de gestion des taxonomies est `/admin/content/media-album/taxonomy/{vocabulary_id}` (permission `media_album_av.create_album`).

#### Preferred Media Directory

- Sélection du répertoire de stockage de l’album. Un répertoire est obligatoire.
- L’arbre permet également de créer, modifier, supprimer et réordonner les répertoires.
- Si aucun vocabulaire de répertoires n’est configuré, le message « No storage directories available. » s’affiche et la création bloque faute de répertoire sélectionnable.

### 3.3 Validation et suites

- Le bouton **Create Album** crée le nœud album avec le statut **publié** (`status = 1`).
- Les valeurs de style, légendes, stockage et hiérarchie de groupement par défaut sont appliquées à la création.
- Un message confirme la création, puis l’utilisateur est redirigé vers la page de l’album.
- Aucun média n’est ajouté automatiquement : ajoutez-les depuis la light table (upload direct ou **Add to Album**), le navigateur de médias du formulaire album, ou via **Media Drop > Manage media**.

### 3.4 Album non publié

Le dashboard affiche aussi les albums non publiés, signalés par un badge **Unpublished**. Ces albums restent accessibles à la gestion pour être organisés dans la light table. La galerie publique applique un filtre sur les albums publiés (`status = 1`) : un album non publié n’y apparaît pas tant qu’il ne repasse pas au statut publié sur le nœud, après organisation.

---

## 4. Le dashboard et les actions disponibles

Page : `/admin/config/media/media-album-av`.

- Statistiques : nombre d’albums, nombre total de médias, moyenne de médias par album.
- Tableau des albums : titre avec lien vers l’album, nombre de médias, événement, date/moment, date de création, liens d’action.
- Un rapport de lot du dernier traitement (migration ou régénération de dérivées) peut être affiché sur le dashboard.

Actions globales affichées selon les droits et les modules activés :

- **Settings** : réglages généraux.
- **Create Album** : formulaire de création.
- **Maintenance** : contrôle des références, fichiers, stockage et vidéos.
- **Migrate Storage** : changement de schéma de stockage.
- **Export / Import** : export et import d’albums.
- **All Albums (Frontend)** : galerie de tous les albums ; le lien est réservé aux titulaires de `manage_media_albums`.
- **Gérer les albums** : accès à la vue de l’éditeur light table (permission `manage_media_albums`).
- **Vidéos** : diagnostic et correction des vidéos.
- **Regenerate Derivatives** : régénération des dérivées d’images.
- **Empreintes perceptuelles** : visible uniquement si `media_album_av_phash` est activé.

Actions par album :

- **Gestion** *(light table)* : ouvre l’éditeur filtré sur l’album.
- **Voir** : galerie frontend de l’événement de l’album (si disponible).
- **Hiérarchie** : modale de la hiérarchie de l’album, si `grouping_hierarchy_ui` est activé.
- **Vidéos** : contrôle des vidéos de cet album.
- **Régénérer** : régénération des dérivées de cet album.
- **Supprimer** : formulaire de suppression avec confirmation.

---

## 5. Collecter des médias avec Media Drop

Media Drop permet de mettre à disposition d’utilisateurs, y compris anonymes, une URL de dépôt pour envoyer des fichiers sans créer de contenu Drupal.

### 5.1 Prérequis et permissions

Permissions principales :

| Permission | Effet |
| --- | --- |
| `upload media to depots` | Accède à la page de dépôt et peut téléverser des fichiers. |
| `view own uploaded media` | Peut lister les médias déjà déposés par lui-même. |
| `delete own uploaded media` | Peut supprimer ses propres médias déposés. |
| `create depot folders` | Peut créer des sous-répertoires dans les dépôts. |
| `manage media` | Accède aux opérations de masse de gestion des médias déposés (déplacement, édition, affectation aux albums, etc.). |
| `administer media drop` | Gère les dépôts, les réglages, les mappings MIME et la vue/route d’administration de la gestion des médias. |

Remarques :

- Pour le parcours complet **Manage media** (menu, vue et actions), prévoir `administer media drop` **et** `manage media`.
- `administer media drop` est une permission d’administration système ; réservez-la aux administrateurs.
- `manage media` ne donne pas à lui seul accès aux pages de configuration des dépôts.

### 5.2 Configurer un dépôt (administrateur)

Pages d’administration :

- Réglages généraux : `/admin/config/media/media-drop`.
- Liste des dépôts : `/admin/config/media/media-drop/depots`.
- Ajout : `/admin/config/media/media-drop/depots/add`.
- Modification : `/admin/config/media/media-drop/depots/{depot_id}/edit`.
- Nettoyage : `/admin/config/media/media-drop/depots/{depot_id}/cleanup`.
- Suppression : `/admin/config/media/media-drop/depots/{depot_id}/delete`.
- Mappages MIME : `/admin/config/media/media-drop/mime-mapping`.

Toutes ces pages nécessitent `administer media drop`.

#### Paramètres principaux d’un dépôt

- **Depot name** : nom lisible du dépôt (exemple « Mariage de Sophie & Pierre »).
- **Media types** : types média créés pour les images et les vidéos, ou « Use default MIME mapping ».
- **Disable filefield_paths for this media type** : case à cocher par type média pour permettre une sélection manuelle du répertoire.
- **Directories / Storage location** : répertoire et schéma de stockage.
- **Base directory path** : répertoire de base, sans schéma (`public://`, `private://` ou `albumav://`). Les sous-répertoires utilisateurs sont créés à l’intérieur.
- **Path tokens (filefield_paths)** : tokens optionnels pour créer des sous-répertoires dynamiques, par exemple `[date:custom:Y]-[date:custom:m]` ou `[user:name]`.
- **Drop URL** : URL de dépôt contenant le jeton.
- **Regenerate token** : génère une nouvelle URL ; l’ancienne devient immédiatement invalide.
- **Enable email notifications** : active les notifications d’upload.
- **Notify users with these roles** : rôles destinataires des notifications. Cela ne contrôle pas l’accès au dépôt.
- **Additional notification email** : adresse supplémentaire optionnelle.
- **Maintenance** : suppression des dossiers vides créés par les uploads récursifs ; la racine du dépôt et les dossiers contenant des fichiers sont conservés.
- **Depot active** : décocher rend le dépôt inaccessible aux dépôts de fichiers.

Le stockage de type Album S3 pour un dépôt nécessite `media_album_s3` ; les fichiers ne sont jamais exposés par une URL S3 directe.

#### Nettoyage et suppression

- **Nettoyage** : supprime les dossiers vides et éléments de répertoire vides ; la racine du dépôt est toujours préservée. Option possible : supprimer aussi les médias et fichiers du dépôt. Les fichiers encore utilisés ailleurs ne sont pas supprimés.
- **Suppression** : peut supprimer les dossiers vides du dépôt ou, sur option explicite, tous les médias et fichiers du dépôt. Les fichiers utilisés par d’autres contenus sont conservés. Action irréversible.

### 5.3 Réglages généraux Media Drop

Page : `/admin/config/media/media-drop`.

- **Depots** et **MIME Types** : liens vers les écrans dédiés.
- **Maximum file size** : taille maximale par fichier en Mo, valeur par défaut 50.
- **Allowed extensions** : extensions autorisées séparées par des espaces ; valeur par défaut `jpg jpeg png gif webp mp4 mov avi webm`.
- **Enable image preview** : affiche les miniatures dans l’interface d’upload.
- **Compute perceptual hash on deposit** : calcule une empreinte perceptuelle à l’upload pour détecter les images similaires, si `media_album_av_phash` est activé.
- **Media Directory Vocabulary** : vocabulaire de taxonomie utilisé pour organiser les médias en répertoires.
- **Name required for anonymous users** : par défaut, un utilisateur anonyme doit saisir son nom avant de déposer.
- **Depot token lifetime** : durée de validité des URLs de dépôt (`Unlimited`, 30 jours, 90 jours, 180 jours, 1 an). À expiration, l’URL est invalide et doit être régénérée.

### 5.4 Côté déposant

1. Ouvrir l’URL `/media-drop/{depot_token}` fournie par le gestionnaire.
2. Si le navigateur n’est pas authentifié et que le nom est obligatoire, saisir son nom.
3. Choisir ou créer un sous-répertoire si l’option est autorisée.
4. Glisser-déposer les fichiers ou utiliser le sélecteur de fichiers.
5. Suivre la progression ; les dépôts multiples et les reprises sont supportés par l’interface Dropzone.
6. Si les droits correspondants sont accordés, consulter ses propres médias déposés et les supprimer.

Points de vigilance :

- L’URL contient un jeton : la traiter comme un lien sensible. La régénération du jeton invalide l’ancienne URL.
- Les permissions restent nécessaires en plus du lien ; pour autoriser les anonymes, attribuer les permissions de dépôt au rôle anonyme (généralement seulement `upload media to depots`, plus éventuellement consultation/suppression de ses propres médias).
- Les fichiers non autorisés par les extensions ou trop volumineux sont refusés.
- À l’ouverture de la page de dépôt, le système vérifie et recrée les répertoires supprimés et retire les références de médias dont les fichiers ont disparu.

---

## 6. Modérer les médias collectés et les affecter à un album

### 6.1 Accès à la vue de gestion

- Menu **Media Drop > Manage media**, ou URL de la vue : `/admin/config/media/media-drop/manage`.
- La vue `media_drop_manage` s’intitule **Media Drop - Gestion des médias** et a pour titre de page **Gestion des médias Media Drop**.
- Si la vue n’existe pas, la page de contrôle propose de la créer automatiquement ou d’importer `views.view.media_drop_manage.yml`.

La vue affiche les médias déposés dans une light table (miniature, nom, type, métadonnées albums : titre, événement, moment, auteur, description). Filtres exposés notamment : répertoire (avec option « Inclure les sous-répertoires »), nom du média, type de média.

### 6.2 Actions de masse disponibles

Dans cette vue, la barre d’actions propose les actions pertinentes pour les médias déposés :

- **Move to Album** ;
- **Add to Album** ;
- **Highlight similar images** uniquement si le module pHash et l’option de similarité sont activés.

Les autres actions de la light table (accès album, tri, édition de masse, EXIF) ne sont pas proposées dans la vue Media Drop, faute de contexte album.

### 6.3 Move to Album

Action de déplacement/affectation principale.

1. Sélectionner un ou plusieurs médias.
2. Lancer **Move to Album**.
3. Étape 1 : choisir l’album cible.
4. Étape 2 : compléter les champs de l’album à appliquer aux médias sélectionnés (notamment répertoire de destination, titre, événement, moment, auteur, description, taxonomies selon la configuration ; les valeurs indiquées sont appliquées à tous les médias sélectionnés).
5. Lire le résumé avant validation :
   - médias déjà présents dans l’album : ils seront ignorés ;
   - médias sélectionnés déjà dans l’album : signalés comme doublons et ignorés ;
   - médias incompatibles : listés et non importés ;
   - médias à ajouter.
6. Valider : les médias compatibles sont ajoutés à l’album cible, les doublons sont ignorés et les médias incompatibles ne sont pas importés. L’action de déplacement prend en charge le rangement du média et retire les références des albums source lorsque l’album cible diffère.

### 6.4 Add to Album

1. Sélectionner les médias.
2. Lancer **Add to Album**.
3. Choisir l’album et appliquer éventuellement des champs.
4. Valider.

À la différence de **Move to Album**, cette action ajoute la référence du média à l’album cible sans déplacer ses fichiers ; un même média peut ainsi appartenir à plusieurs albums. Les doublons et médias incompatibles sont également écartés.

### 6.5 Après affectation

- Les médias déposés et affectés sont désormais visibles dans l’album et dans la light table pour l’organisation.
- Contrôler les métadonnées (titre, événement, moment, auteur, description, taxonomies) et corriger si nécessaire.
- Un dépôt peut contenir des fichiers non encore affectés : la vue de gestion permet de les retrouver par répertoire et de les traiter par lot.

---

## 7. Organiser un album dans la light table

### 7.1 Accès

- Depuis le dashboard : action **Gestion** d’un album, ou **Gérer les albums**.
- Permission requise : `manage_media_albums`.
- La vue `media_album_av_editor` s’intitule **Media Album AV - Editor** ; elle est accessible aux gestionnaires d’albums.
- Le style de vue est `media_album_light_table` : grille de vignettes, regroupement par événement/album, barre d’actions, enregistrement de l’ordre.

### 7.2 Fonctions de l’éditeur

- **Grille de médias** avec vignettes et informations (titre, type, détails).
- **Glisser-déposer** pour réordonner les médias lorsque l’option de sauvegarde du réordonnancement est active (`use_save_reorg`).
- **Sélection multiple** de médias pour appliquer les actions de masse.
- **Upload direct dans l’album** : dans un contexte album, un panneau de dépôt Dropzone apparaît pour envoyer des fichiers directement dans le stockage de l’album. Le formulaire d’attributs d’upload permet de définir les champs appliqués aux nouveaux médias. Les fichiers sont enregistrés via le service de sauvegarde des médias.
- **Ajout de médias existants** : formulaire **Add existing media** dans le contexte album, et navigateur de médias depuis le formulaire album.
- **Contrôle du nombre de colonnes** de la grille.
- **Barre d’actions** limitée à une liste choisie : **Move to Album**, **Add to Album**, **Set album access rights** (contexte album uniquement), **Sort media**, **Highlight similar images** (option pHash), **Extract EXIF data**.
- **Droits d’accès de l’album** : l’action **Set album access rights** permet de modifier la visibilité des médias sélectionnés, dont le réglage `visu_public`.
- **Badges et restrictions** : dans la liste d’édition, les médias restreints ou masqués restent visibles avec un badge pour les éditeurs, sans appliquer le filtrage d’accès public. Voir `ALBUM_PUBLIQUE.md` pour les règles exactes.

Les actions de masse peuvent échouer si l’album cible n’existe plus ou si les médias sélectionnés sont incompatibles ; toujours lire les messages de résultat.

---

## 8. Publication et galeries frontend

### 8.1 Conditions d’affichage

- Les vues publiques utilisent le type de contenu `media_album_av` et filtrent les albums sur `node.status = 1`.
- Un album non publié n’apparaît donc pas dans la galerie publique.
- À l’intérieur d’un album publié, chaque lien album → média est soumis aux règles d’accès et à `visu_public` détaillées dans `ALBUM_PUBLIQUE.md`.

### 8.2 URLs principales

- Galerie Fancybox par événement : `/album-gallery/event/{term_id}`.
  - `{term_id}` est l’ID du terme d’événement, ou `all` pour tous les albums.
  - Le lien **All Albums (Frontend)** du dashboard ouvre `all`.
- Rendu interne Fancybox : `/album-gallery/render/{view_id}/{display_id}/{term_id}`.
- Si le module `media_album_glightbox` est activé : `/album-glightbox/event/{term_id}` et rendu associé.
- Dans l’environnement de développement actuel, `media_album_glightbox` n’est pas activé ; la galerie de référence est Fancybox.

### 8.3 Visibilité publique en bref

- Les réglages `visu_public` s’appliquent au lien album → média, pas à l’entité média globale.
- Pour un visiteur anonyme, dès qu’un album contient au moins un lien marqué public (`visu_public = TRUE`), la galerie ne montre que les médias dont le lien est public ; les autres règles d’accès ne s’appliquent plus pour ces liens publics.
- L’accès à l’album lui-même et l’appartenance à la galerie de l’album restent nécessaires (album publié, média non exclu de la galerie).
- Un lien non public est conservé avec une valeur nulle, jamais forcée à `0` par défaut.
- Les utilisateurs authentifiés conservent leurs règles d’accès habituelles, sauf lien explicitement public.

Pour les tests, captures de comportement et détails techniques, se reporter à [`ALBUM_PUBLIQUE.md`](../media_album_av_common/ALBUM_PUBLIQUE.md).

---

## 9. Outils d’administration des albums

### 9.1 Réglages généraux Media Album AV

Page : `/admin/config/media/media-album-av/settings`.
Permission : `media_album_av.administer_settings`.

Réglages principaux :

- **Global Settings** : champ « Node Authors Field » utilisé pour renseigner les auteurs à partir des médias.
- **Album Grouping Settings** : champ de configuration du groupement, hiérarchie de groupement par défaut, nombre de niveaux, groupement multi-albums.
- **Album Creation Settings** : type de contenu album, vocabulaires Event / Event Group, champs de légende de couverture et de média, types média préférés pour photos et vidéos, emplacements de stockage préférés (médias et dérivées), styles d’image par défaut, répertoire de médias préféré, répertoire initial du navigateur de médias (`Album directory` ou `Root`).
- **Export Retention** : durée de conservation des exports en heures (défaut 24 ; 0 = suppression au prochain cron).
- **Security** : durée de vie des URLs de téléchargement signées (défaut 3600 s, maximum 86400 s).
- **Upload** : taille des morceaux d’upload.
- **Video** : encodeur vidéo (`libx264`, `libopenh264`, `mpeg4` ou `auto`).
- **Logs** : options de journalisation.
- **Media Type Author Fields** et **Media Type Moment Fields** : champ auteur et champ moment par type média, avec autorisation éventuelle de création automatique des termes.

Les réglages servent de valeurs par défaut ; le formulaire de création d’album permet de surcharger les styles et le stockage.

### 9.2 Maintenance et réparation des références

Contrôle : `/admin/content/media-album-av/check`.
Permission : `media_album_av.administer_settings`.

Choix de contrôles exécutés par lots :

- **References** : références mortes et médias manquants.
- **Files** : existence des fichiers sources sur le stockage.
- **Storage configuration** : contrôle de la configuration de stockage.
- **Videos** : contrôle des vidéos, dont les diagnostics ffprobe persistés.

Le résultat affiche : nombre d’albums, médias, références cassées, médias sans fichier, fichiers manquants et vidéos non contrôlées, avec un détail des anomalies.

Réparation : `/admin/content/media-album-av/repair`.
Permission : `media_album_av.repair_references`.

- Sélectionner les albums à réparer.
- Par défaut, seules les références cassées sont retirées des albums ; les entités média sont conservées.
- Option **Also remove media whose file is missing** : retire aussi les références des médias dont le fichier est manquant. Les entités média elles-mêmes sont conservées.
- L’action est journalisée et affiche un bilan.

### 9.3 Diagnostic et correction des vidéos

Page : `/admin/content/media-album-av/videos`.
Permission : `media_album_av.administer_settings`.
Un filtre par album est disponible depuis le dashboard.

Le formulaire classe les fichiers vidéo en deux catégories (anomalies et conformes) et permet :

- **Remux faststart (rapide, sans perte)** : rend les vidéos lisibles en streaming sans ré-encodage complet.
- **Ré-encoder H.264/AAC** : pour les vidéos non lisibles.
- **Supprimer fichiers + médias sélectionnés** : opération destructive, à utiliser avec prudence.

Le contrôle tient compte du dernier diagnostic ffprobe persisté (codec, faststart, lisibilité navigateur).

### 9.4 Régénérer les dérivées d’images

Pages : `/admin/content/media-album-av/regenerate-derivatives` ou action **Régénérer** par album.
Permission : `media_album_av.administer_settings`.

- Régénération pour un album ou pour tous les albums.
- Sélection des styles d’image à régénérer.
- **Force regeneration** : supprime les dérivées existantes avant de les régénérer ; sinon seules les dérivées manquantes sont créées.
- Limite de médias par lot réglable (0 = pas de limite).
- Traitement par lot avec barre de progression et rapport sur le dashboard (photos, vidéos, dérivées, erreurs).

### 9.5 Migration du stockage

Page : `/admin/content/media-album-av/migrate`.
Permission : `media_album_av.migrate_storage`.

- Choisir un ou plusieurs albums, ou **All albums**.
- Choisir le stockage cible proposé par le formulaire (`private://`, `public://`).
- Option **Regenerate image derivatives** pour vider et régénérer les dérivées sur les nouveaux URI.
- Le traitement se fait par lots, au niveau de chaque média : copie via fichier temporaire local, puis suppression des anciens fichiers.
- Un bilan détaillé est affiché et conservé sur le dashboard (médias migrés, fichiers déplacés, vignettes, dérivées, erreurs).

Ne pas lancer plusieurs migrations concurrentes sur les mêmes albums.

### 9.6 Export et import d’albums

Page : `/admin/content/media-album-av/export-import`.
Permission : `media_album_av.export_import`.

#### Export

- Sélectionner l’album à exporter : structure de l’album, références de médias, métadonnées, termes de taxonomie et fichiers.
- **Destination directory URI** : répertoire de destination, par exemple `private://album-export/album-157`. Le manifeste et les fichiers y sont écrits, puis les archives ZIP sont téléchargées via un contrôleur (adapté aux fichiers volumineux).
- **Split archive into parts of** : découpe l’archive en plusieurs parties pour les gros albums ; chaque partie est téléchargeable séparément, avec reprise HTTP Range.
- **Start download automatically when the archive is ready** : lance le téléchargement dès la fin du batch.
- **Export media references only (do not copy source files)** : exporte seulement le manifeste, sans fichiers sources ; les fichiers devront être copiés manuellement sur le site cible avant/après import.

#### Import

- Fournir l’archive `.zip` ou toutes les parties `.zip.partN` d’un export multi-parties.
- L’upload est découpé par morceaux (8 Mo) avec progression et reprise ; les limites PHP d’upload ne bloquent pas les gros fichiers.
- **Staging storage for upload** : `private://` recommandé pour les archives volumineuses ; `temporary://` si `/tmp` est suffisamment dimensionné.
- Après import, vérifier les albums, les médias et les fichiers ; les références peuvent nécessiter un contrôle de maintenance.

Les exports sont conservés selon le réglage **Export Retention** et purgés par cron. Les URLs de téléchargement signées ont une durée de vie limitée (réglage Security).

### 9.7 Supprimer un album

Page : `/admin/content/media-album-av/delete/{node}`.
Permission : `media_album_av.delete_album` et accès de suppression sur le nœud.

Le formulaire affiche le nombre de médias associés, le nombre total de fichiers et le détail par média. Options :

- **Delete associated media entities** : supprime les entités média référencées par l’album. Si décoché, seules les références de l’album sont retirées, les médias sont conservés.
- **Delete associated files from storage** : supprime les fichiers réels du stockage, uniquement si la suppression des médias est cochée. Sinon les fichiers restent sur le disque et peuvent devenir orphelins.
- Case de confirmation obligatoire : **I understand this action cannot be undone.**
- La suppression est mise en file de traitement.

À utiliser avec la plus grande prudence : l’opération est irréversible.

---

## 10. Matrice indicative des permissions

Attribuer les permissions par rôle selon le besoin réel ; ne donner `administer media drop` qu’aux administrateurs.

| Rôle / besoin | Permissions minimales |
| --- | --- |
| Déposant anonyme ou contributeur | `upload media to depots` ; éventuellement `view own uploaded media`, `delete own uploaded media`, `create depot folders`. |
| Modérateur Media Drop | `administer media drop`, `manage media`, `manage_media_albums`, `media_album_av.access_media_album_dashboard`, `media_album_av.create_album` pour choisir/créer les albums cibles. |
| Gestionnaire d’albums | `media_album_av.access_media_album_dashboard`, `media_album_av.create_album`, `manage_media_albums` ; ajouter les permissions Media Drop selon le besoin de modération. |
| Administrateur fonctionnel des albums | Toutes les permissions `media_album_av.*` sauf éventuellement `bypass albumav secure access`, plus les permissions `media_drop` nécessaires. |
| Administrateur technique | Toutes permissions, y compris `administer media drop` et `bypass albumav secure access`, cette dernière étant réservée à la livraison directe de fichiers. |

Permissions `media_album_av` :

- `administer_settings` : réglages, maintenance, vidéos, régénération des dérivées.
- `access_media_album_dashboard` : accès au dashboard.
- `create_album` : création d’album et gestion des taxonomies associées.
- `repair_references` : réparation des références.
- `migrate_storage` : migration de stockage.
- `export_import` : export/import.
- `delete_album` : suppression d’album.
- `bypass albumav secure access` : contournement des contrôles de livraison sécurisée des fichiers.

Permission commune : `manage_media_albums` : accès à l’éditeur light table et au lien galerie du dashboard.

---

## 11. Bonnes pratiques et dépannage rapide

### Avant d’ouvrir un dépôt

- Vérifier que `media_drop` est activé et que le vocabulaire de répertoires est configuré si nécessaire.
- Créer un dépôt dédié par événement ou projet, plutôt qu’un dépôt fourre-tout.
- Choisir un stockage adapté (privé par défaut ; S3 album seulement avec `media_album_s3`).
- Tester l’URL en navigation privée avec uniquement le rôle destinataire.
- Communiquer le lien de dépôt comme un secret ; le régénérer en cas de fuite.

### Après une collecte

- Ouvrir **Manage media**, filtrer par répertoire et vérifier les types de médias.
- Appliquer **Move to Album** ou **Add to Album** par lot suffisamment petit pour contrôler le résumé.
- Vérifier les médias ignorés (doublons/incompatibles) et les métadonnées appliquées.
- Organiser l’ordre et la visibilité dans la light table, puis contrôler la galerie côté visiteur anonyme et côté utilisateur connecté.

### Symptômes fréquents

| Symptôme | Piste |
| --- | --- |
| Le dépôt renvoie une erreur ou un accès refusé | Vérifier que le dépôt est actif, que l’URL/token n’a pas expiré ou été régénéré, et que l’utilisateur possède `upload media to depots`. |
| Un utilisateur ne voit pas ses propres dépôts | Vérifier `view own uploaded media`. |
| Impossible de créer un sous-répertoire | Vérifier `create depot folders`. |
| Le menu ou la vue Manage media est inaccessible | Vérifier la présence conjointe de `administer media drop` et `manage media`, et que la vue `media_drop_manage` existe. |
| Un média n’apparaît pas dans la galerie | Vérifier que l’album est publié, que le média est dans l’album, que le lien album → média n’est pas exclu de la galerie, et les règles `visu_public` / permissions. |
| Un album non publié n’est pas visible publiquement | Comportement normal : le publier après organisation. |
| Des dérivées manquent ou sont corrompues | Lancer **Regenerate Derivatives** ; cocher **Force regeneration** si nécessaire. |
| Des références ou fichiers sont cassés | Lancer **Maintenance**, puis **Repair selected albums** ; sauvegarder avant les opérations destructives. |
| Une vidéo ne se lit pas correctement | Ouvrir **Vidéos**, tenter le remux faststart, puis le ré-encodage H.264/AAC si nécessaire. |
| Un album volumineux ne s’exporte pas d’un bloc | Utiliser la découpe en plusieurs parties, puis fournir toutes les parties à l’import. |

---

## 12. Références internes

- [`ALBUM_PUBLIQUE.md`](../media_album_av_common/ALBUM_PUBLIQUE.md) : visibilité publique, accès anonymes, matrice de sélection, tests.
- `web/modules/custom/media_album_av/ARCHITECTURE_ECOSYSTEM.md` : architecture de l’écosystème.
- `web/modules/custom/media_album_av/REFERENCE_API.md` : services et API.
- `web/modules/custom/media_drop/README_FR.md` : présentation du module Media Drop (vérifier les libellés dans l’interface en cas d’écart).
