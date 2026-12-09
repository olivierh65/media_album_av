# Media Album AV — Perceptual Hash (sous-module `media_album_av_phash`)

Empreintes perceptuelles (pHash) des médias image, pour faciliter le tri
visuel dans la light table : détection des quasi-doublons, rafales, et
réordonnancement d'un album par similarité.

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
  `drush media_album_av_phash:compute` met les médias image en file
  (`media_album_av_phash_compute`, worker `PerceptualHashQueueWorker`) au
  lieu de les traiter immédiatement :

  ```bash
  drush media_album_av_phash:compute [--bundle=...] [--limit=N] [--only-missing=0|1] [--generate-derivatives=0|1]
  drush queue:run media_album_av_phash_compute   # ou laisser passer le cron
  ```

  Adapté aux grosses bibliothèques et aux exécutions planifiées :
  l’enqueue est rapide, le traitement (génération de dérivés comprise)
  est borné par le temps cron du worker (60 s par passage).

## Tri dans la light table

Deux modes complémentaires :

1. **Tri Views « Perceptual hash »** : critère de tri ascendant sur
   l'empreinte. Les empreintes étant des hexadécimaux de longueur fixe,
   l'ordre lexicographique = ordre numérique : les images visuellement
   proches deviennent adjacentes. Coût nul à l'affichage (tri SQL).
2. **Réordonnancement par similarité** :
   `/admin/content/media/perceptual-hash/reorder` — pour un album donné,
   chaîne gloutonne plus-proche-voisin (distance de Hamming entre
   empreintes) appliquée à l'ordre delta du champ de référence média du
   nœud : exactement l'ordre que le drag & drop de la light table persiste.

Les médias sans empreinte sont toujours relégués en fin de liste.

## Notes de charge

- Stockage : 16 octets par média.
- Batch initial sur une bibliothèque déjà affichée (dérivés medium
  présents) : quelques millisecondes par image. Sur des médias jamais
  affichés, le coût est celui de la génération du dérivé medium, une
  seule fois.
- Désactiver le sous-module ne supprime pas les données ; la désinstallation
  supprime le champ.
