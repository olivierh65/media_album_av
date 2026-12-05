<?php

declare(strict_types=1);

namespace Drupal\grouping_hierarchy_ui\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\State\StateInterface;

/**
 * Charge et persiste l'ordre des niveaux et des termes pour le module.
 *
 * L'ordre est stocké dans State API pour rester léger et n'exposer aucune
 * nouvelle table. La clé utilisée est préfixée par le champ de taxonomie du
 * niveau, ce qui permet de garder un ordre par champ sans dépendance forte à
 * un identifiant de vocabulaire (un même champ peut pointer vers plusieurs
 * vocabulaires).
 */
class HierarchyManager {

  public const STATE_KEY_LEVELS = 'grouping_hierarchy_ui.level_order';
  public const STATE_KEY_TERMS_PREFIX = 'grouping_hierarchy_ui.terms.';

  /**
   * Constructeur.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LoggerChannelInterface $logger,
  ) {}

  /**
   * Logger channel dédié.
   */
  protected function log() {
    return $this->logger;
  }

  /**
   * Renvoie la configuration editable.
   */
  public function getEditableConfig() {
    return $this->configFactory->getEditable('grouping_hierarchy_ui.settings');
  }

  /**
   * Renvoie le nombre maximum de niveaux configuré.
   */
  public function getMaxLevels(): int {
    $max = (int) $this->configFactory->get('grouping_hierarchy_ui.settings')->get('max_levels');
    return $max > 0 ? $max : 5;
  }

  /**
   * Renvoie le mapping niveau -> champ (et vocabulaires).
   *
   * @return array<int, array{level: int, field_id: string, vocabularies: string[]}>
   *   Tableau indexé par numéro de niveau (1..N).
   */
  public function getLevelFields(): array {
    $rows = $this->configFactory->get('grouping_hierarchy_ui.settings')->get('level_fields') ?? [];
    $out = [];
    foreach ($rows as $row) {
      if (empty($row['level']) || empty($row['field_id'])) {
        continue;
      }
      $out[(int) $row['level']] = [
        'level' => (int) $row['level'],
        'field_id' => (string) $row['field_id'],
        'vocabularies' => $row['vocabularies'] ?? [],
      ];
    }
    return $out;
  }

  /**
   * Liste des niveaux configurés, triés par ordre courant.
   *
   * @return array<int, array{level: int, field_id: string, vocabularies: string[]}>
   *   Tableau indexé par numéro de niveau (1..N), dans l'ordre choisi.
   */
  public function getOrderedLevels(): array {
    $fields = $this->getLevelFields();
    $order = $this->getLevelOrder();

    $ordered = [];
    foreach ($order as $level) {
      if (isset($fields[$level])) {
        $ordered[$level] = $fields[$level];
      }
    }
    // Niveaux éventuellement non couverts par l'ordre (nouveaux niveaux).
    foreach ($fields as $level => $row) {
      if (!isset($ordered[$level])) {
        $ordered[$level] = $row;
      }
    }
    return $ordered;
  }

  /**
   * Renvoie l'ordre des niveaux (numéros de niveaux dans l'ordre choisi).
   *
   * @return int[]
   */
  public function getLevelOrder(): array {
    $stored = $this->state->get(self::STATE_KEY_LEVELS);
    if (is_array($stored) && !empty($stored)) {
      return array_values(array_map('intval', $stored));
    }
    // Par défaut, l'ordre croissant des niveaux configurés.
    return array_keys($this->getLevelFields());
  }

  /**
   * Persiste l'ordre des niveaux.
   *
   * @param int[] $levelOrder
   *   Liste de numéros de niveaux, dans le nouvel ordre.
   */
  public function setLevelOrder(array $levelOrder): void {
    $clean = array_values(array_filter(array_map('intval', $levelOrder)));
    $this->state->set(self::STATE_KEY_LEVELS, $clean);
  }

  /**
   * Renvoie l'ordre des termes pour un champ donné.
   *
   * @param string $fieldId
   *   Identifiant de champ (ex: field_media_album_av_event).
   *
   * @return int[]
   *   Liste de term IDs, dans l'ordre choisi.
   */
  public function getTermOrder(string $fieldId): array {
    $key = self::STATE_KEY_TERMS_PREFIX . $fieldId;
    $stored = $this->state->get($key);
    if (is_array($stored)) {
      return array_values(array_map('intval', $stored));
    }
    return [];
  }

  /**
   * Persiste l'ordre des termes pour un champ donné.
   *
   * @param string $fieldId
   *   Identifiant de champ.
   * @param int[] $termIds
   *   Liste de term IDs, dans le nouvel ordre.
   */
  public function setTermOrder(string $fieldId, array $termIds): void {
    $key = self::STATE_KEY_TERMS_PREFIX . $fieldId;
    $clean = array_values(array_filter(array_map('intval', $termIds)));
    $this->state->set($key, $clean);
  }

  /**
   * Renvoie les termes d'un niveau, dans l'ordre courant.
   *
   * On charge tous les termes des vocabulaires associés au champ, puis on
   * réordonne selon l'ordre persisté. Les termes non classés sont placés
   * après, triés alphabétiquement.
   *
   * @param string $fieldId
   *   Identifiant de champ.
   * @param string[] $vocabularies
   *   Machine names des vocabulaires.
   *
   * @return array<int, array{id: int, label: string, vid: string, weight: int}>
   */
  public function getOrderedTerms(string $fieldId, array $vocabularies): array {
    $all = [];
    foreach ($vocabularies as $vid) {
      $terms = $this->loadTerms($vid);
      foreach ($terms as $term) {
        $all[$term->id()] = $term;
      }
    }
    if (empty($all)) {
      return [];
    }

    $order = $this->getTermOrder($fieldId);
    $ordered = [];
    $used = [];
    foreach ($order as $tid) {
      if (isset($all[$tid])) {
        $term = $all[$tid];
        $ordered[] = [
          'id' => (int) $term->id(),
          'label' => (string) $term->label(),
          'vid' => $term->bundle(),
          'weight' => count($ordered),
        ];
        $used[$tid] = TRUE;
      }
    }
    // Termes non classés: tri alphabétique, à la fin.
    $unsorted = [];
    foreach ($all as $tid => $term) {
      if (!isset($used[$tid])) {
        $unsorted[$tid] = (string) $term->label();
      }
    }
    asort($unsorted, SORT_STRING | SORT_FLAG_CASE);
    foreach ($unsorted as $tid => $label) {
      $ordered[] = [
        'id' => (int) $tid,
        'label' => $label,
        'vid' => $all[$tid]->bundle(),
        'weight' => count($ordered),
      ];
    }
    return $ordered;
  }

  /**
   * Charge les termes publiés d'un vocabulaire.
   */
  protected function loadTerms(string $vid): array {
    try {
      $storage = $this->entityTypeManager->getStorage('taxonomy_term');
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('vid', $vid)
        ->sort('weight')
        ->sort('name')
        ->execute();
      if (empty($ids)) {
        return [];
      }
      return $storage->loadMultiple($ids);
    } catch (\Throwable $e) {
      $this->log()->error('Erreur de chargement des termes du vocabulaire @vid: @msg', [
        '@vid' => $vid,
        '@msg' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Persiste l'ordre des niveaux ET des termes en une fois (save AJAX).
   *
   * @param array $payload
   *   [
   *     'levels' => int[],            // nouvel ordre des niveaux
   *     'terms'  => [field_id => int[], ...] // nouvel ordre des termes par champ
   *   ]
   *
   * @return array
   *   Statut + compteurs.
   */
  public function saveFromPayload(array $payload): array {
    $levels = $payload['levels'] ?? [];
    $terms = $payload['terms'] ?? [];
    $levelCount = 0;
    $termCount = 0;

    if (is_array($levels)) {
      // The modal JS sends ordered prefixed field refs; map them back to
      // configured level numbers. Legacy int payloads pass through.
      $fields = $this->getLevelFields();
      $by_field = [];
      foreach ($fields as $num => $cfg) {
        if (!empty($cfg['field_id'])) {
          $by_field[$cfg['field_id']] = $num;
        }
      }
      $order = [];
      foreach ($levels as $ref) {
        if (is_int($ref) || ctype_digit((string) $ref)) {
          $order[] = (int) $ref;
        }
        elseif (is_string($ref)) {
          $bare = preg_replace('/^(node|media):/', '', $ref);
          if (isset($by_field[$bare])) {
            $order[] = $by_field[$bare];
          }
          elseif (isset($by_field[$ref])) {
            $order[] = $by_field[$ref];
          }
        }
      }
      if (!empty($order)) {
        $this->setLevelOrder($order);
        $levelCount = count($order);
      }
    }
    if (is_array($terms)) {
      foreach ($terms as $fieldId => $list) {
        if (!is_array($list)) {
          continue;
        }
        $this->setTermOrder((string) $fieldId, $list);
        $termCount += count($list);
      }
    }
    $this->log()->notice('Ordre sauvegardé: @l niveaux, @t termes.', [
      '@l' => $levelCount,
      '@t' => $termCount,
    ]);
    return [
      'status' => 'ok',
      'levels' => $levelCount,
      'terms' => $termCount,
    ];
  }

}
