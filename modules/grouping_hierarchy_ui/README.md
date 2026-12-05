# Grouping Hierarchy UI

Module Drupal 10 fournissant une interface ergonomique (modale + drag & drop
**Sortable.js**) pour ordonner les **niveaux de taxonomies** puis, pour chaque
niveau, ordonner ses **termes**.

Il s'agit d'une alternative plus graphique à l'écran natif Drupal *Define
grouping hierarchy* qui affiche des listes `<select>` peu pratiques.

## Fonctionnalités

- Tableau de bord récapitulatif des niveaux configurés.
- Modale AJAX (rendu via `core/jquery.ui.dialog`) ouverte depuis le tableau
  de bord ou via un lien d'action.
- Drag & drop des **niveaux** (cartes) pour réordonner les taxonomies.
- Drag & drop des **termes** dans chaque niveau (lignes).
- Sauvegarde AJAX (POST JSON) sur bouton **Enregistrer**.
- Réinitialisation de l'affichage (sans sauvegarde) sur bouton dédié.
- Nombre de niveaux configurable (cible: 5, limite absolue: 10).
- Mapping **niveau → champ de taxonomie** + sélection des vocabulaires.
- Stockage léger via **State API** (aucune table dédiée).

## Pré-requis

- Drupal 10.x
- Modules core: `taxonomy`, `system`
- La librairie **Sortable.js 1.15.2** est embarquée localement
  (`js/sortable.min.js`), aucune dépendance CDN n'est nécessaire.
- La modale s'appuie sur `core/jquery.ui.dialog` (inclus dans le core).

## Installation

1. Copiez le dossier `grouping_hierarchy_ui/` dans
   `web/modules/custom/` (ou `modules/custom/`).
2. Activez le module:

   ```bash
   drush en -y grouping_hierarchy_ui
   ```

   ou via l'UI: *Extend* → cherchez *Grouping Hierarchy UI*.

3. (Optionnel) Vérifiez la permission:
   *People → Permissions* → *Administrer la hiérarchie de groupement*.

## Configuration

Rendez-vous sur:
`/admin/config/grouping-hierarchy-ui/settings`

- **Nombre maximum de niveaux**: 1..10 (recommandé: 5).
- Pour chaque *Level N*:
  - **Champ de taxonomie**: sélectionnez un champ `entity_reference` vers
    `taxonomy_term` (ex: `field_media_album_av_event`,
    `field_media_album_av_author`).
  - **Vocabulaires associés**: cochez un ou plusieurs vocabulaires. Les
    termes de tous les vocabulaires cochés seront fusionnés et ordonnés
    ensemble pour ce niveau.

Exemple (correspondant à votre écran actuel):

| Level | Champ                       | Vocabulaire(s)        |
|-------|-----------------------------|-----------------------|
| 1     | field_media_album_av_event  | event                 |
| 2     | field_media_album_av_author | author                |
| 3..5  | (vide ou à configurer)      | -                     |

## Utilisation

1. Allez sur le tableau de bord:
   `/admin/config/grouping-hierarchy-ui/dashboard`
2. Cliquez sur **Ouvrir la modale d'ordonnancement**.
3. Dans la modale:
   - Glissez les cartes de niveaux pour réordonner les taxonomies.
   - Dans chaque carte, glissez les lignes de termes pour réordonner les
     termes de ce niveau.
   - Cliquez sur **Enregistrer** pour persister les ordres via AJAX.
   - (Optionnel) **Réinitialiser l'affichage** annule vos déplacements sans
     sauvegarder.

## Intégration programme

Le service `grouping_hierarchy_ui.hierarchy_manager` expose:

- `getMaxLevels(): int`
- `getLevelFields(): array` (mapping niveau → champ)
- `getOrderedLevels(): array` (niveaux dans l'ordre courant)
- `getLevelOrder(): int[]`
- `setLevelOrder(int[]): void`
- `getTermOrder(string $fieldId): int[]`
- `setTermOrder(string $fieldId, int[]): void`
- `getOrderedTerms(string $fieldId, array $vids): array`
- `saveFromPayload(array $payload): array`

Exemple:

```php
/** @var \Drupal\grouping_hierarchy_ui\Service\HierarchyManager $mgr */
$mgr = \Drupal::service('grouping_hierarchy_ui.hierarchy_manager');
$mgr->setTermOrder('field_media_album_av_event', [42, 17, 8]);
```

## Ouvrir la modale depuis un autre tableau de bord

Pour appeler la modale depuis un tableau de bord personnalisé en lui passant
la liste des taxonomies et des termes associés, il suffit d'ajouter un lien
`use-ajax` pointant vers la route `grouping_hierarchy_ui.modal`. Le rendu de
la modale se base sur la configuration courante du module (niveaux + champs +
vocabulaires) qui joue le rôle de "liste des taxonomies et termes associés".

Exemple de render array:

```php
use Drupal\Core\Url;

$link = [
  '#type' => 'link',
  '#title' => t('Ordonner'),
  '#url' => Url::fromRoute('grouping_hierarchy_ui.modal'),
  '#attributes' => [
    'class' => ['button', 'button--primary', 'use-ajax'],
    'data-dialog-type' => 'modal',
    'data-dialog-options' => json_encode([
      'title' => 'Ordonner les niveaux et les termes',
      'width' => '90%',
      'height' => '85%',
    ]),
  ],
];
```

> Si vous avez besoin de passer une liste de taxonomies *différente* de la
> configuration du module (par contexte applicatif), créez une route
> personnalisée qui construit son propre `#theme = grouping_hierarchy_ui_modal`
> en lui passant `#hierarchy` (même structure que `ModalHelper::buildHierarchyData()`),
> puis appelez-la via un lien `use-ajax` comme ci-dessus.

## Routes exposées

| Route                              | Chemin                                        | Méthode | Rôle |
|------------------------------------|-----------------------------------------------|---------|------|
| `grouping_hierarchy_ui.dashboard`  | `/admin/config/grouping-hierarchy-ui/dashboard` | GET  | tableau de bord |
| `grouping_hierarchy_ui.modal`      | `/admin/config/grouping-hierarchy-ui/modal`     | GET  | rendu de la modale (AJAX) |
| `grouping_hierarchy_ui.save`       | `/admin/config/grouping-hierarchy-ui/save`      | POST | sauvegarde JSON |
| `grouping_hierarchy_ui.settings`   | `/admin/config/grouping-hierarchy-ui/settings`  | GET  | formulaire de config |

## Permissions

- `administer grouping hierarchy` : accéder au tableau de bord, à la modale
  et au formulaire de paramètres.

## Notes techniques

- L'ordre est stocké dans **State API** (clés:
  `grouping_hierarchy_ui.level_order` et
  `grouping_hierarchy_ui.terms.<field_id>`). Cela reste léger et évite une
  table dédiée. Pour un stockage durable inter-environnements, vous pouvez
  basculer vers une `config` ou une table dédiée en adaptant
  `HierarchyManager`.
- Les termes "non classés" (non présents dans l'ordre persisté) sont placés
  à la fin, triés alphabétiquement, comme dans l'écran natif Drupal.
- La modale est responsive (vue d'affichage adaptée sous 640px).
