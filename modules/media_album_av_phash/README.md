# Media Album AV — Perceptual Hash (sous-module `media_album_av_phash`)

Empreintes perceptuelles (pHash) des médias image, pour détecter dans la
light table les images trop proches (quasi-doublons, rafales) : elles sont
mises en évidence par un cadre coloré et un numéro de groupe commun,
sans jamais modifier l'ordre de l'album.

## Activation

Sous-module de `media_album_av`, activable à la demande :

```bash
composer require intervention/imagehash   # requis (intervention/image ^4, PHP ^8.3)
drush en media_album_av_phash
```

À l'activation, le champ `field_media_album_av_phash` (16 caractères hex)
est créé sur les bundles image (`image`, `media_album_av_photo`,
`photography` — bundles dont le plugin source est `image`). Le champ est
caché dans les formulaires et affichages : ne pas l'éditer à la main.

## Calcul des empreintes

Le hash est calculé depuis le dérivé `medium` (~10 ms/image en local),
jamais depuis l'original (décodage GD d'un 6000×4000 ≈ 0,7 s).

- **Automatique (léger)** : à la sauvegarde d'un média, si le dérivé medium
  existe déjà en local, l'empreinte est calculée en presave. Aucun
  téléchargement S3, aucun décodage d'original.
- **Batch** : `/admin/content/media/perceptual-hash` — calcule les
  empreintes manquantes (ou toutes), en générant le dérivé medium si
  absent (coût unique par image, via le DerivativeGenerator S3-aware de
  `media_album_s3` quand il est présent). Également accessible depuis le
  dashboard `media_album_av` (« Empreintes perceptuelles »).
- **Queue + Drush** : la commande
  `drush media_album_av:phash-compute` (alias historique : `media_album_av_phash:compute`) met les médias image en file
  (`media_album_av_phash_compute`, worker `PerceptualHashQueueWorker`) au
  lieu de les traiter immédiatement :

  ```bash
  drush media_album_av:phash-compute [--bundle=...] [--limit=N] [--only-missing=0|1] [--generate-derivatives=0|1]
  drush queue:run media_album_av_phash_compute   # ou laisser passer le cron
  ```

  Adapté aux grosses bibliothèques et aux exécutions planifiées :
  l’enqueue est rapide, le traitement (génération de dérivés comprise)
  est borné par le temps cron du worker (60 s par passage).

## Images similaires dans la light table

Module `media_album_light_table_style` (option du style « Highlight
visually similar images », seuil Hamming par défaut 10/64) :

1. **Action globale album** (« Similar images ») : groupe les médias de
   l'album en clusters de similarité (distance de Hamming entre
   empreintes). Chaque cluster reçoit un numéro et une couleur ; les
   médias du cluster sont encadrés de cette couleur et badgés du numéro,
   pour repérer les images trop proches et décider laquelle garder.
2. **Action par image** (bouton « deux cercles » dans le menu de chaque
   média) : recherche les images similaires à celle-ci dans le même
   album, avec la même représentation (le numéro est celui que
   l'action globale attribuerait au cluster).

Les deux actions cliquent à nouveau pour effacer les marques (mise en
évidence éphémère, dans la page uniquement). Les empreintes manquantes
sont calculées à la demande (dérivé medium, comme le batch).

Le critère de tri Views « Perceptual hash » reste disponible pour les
vues qui l'utiliseraient déjà ; il n'est plus proposé depuis le
dashboard.

## Notes de charge

- Stockage : 16 octets par média.
- Batch initial sur une bibliothèque déjà affichée (dérivés medium
  présents) : quelques millisecondes par image. Sur des médias jamais
  affichés, le coût est celui de la génération du dérivé medium, une
  seule fois.
- Désactiver le sous-module ne supprime pas les données ; la désinstallation
  supprime le champ.
