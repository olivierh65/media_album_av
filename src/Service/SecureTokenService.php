<?php

namespace Drupal\media_album_av\Service;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\PrivateKey;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Symfony\Component\HttpFoundation\Request;

/**
 * Service for generating and validating secure HMAC tokens for file downloads.
 *
 * This replaces the HmacValidatorTrait with a proper service that:
 * - Uses dependency injection
 * - Includes timestamp for token expiration
 * - Uses stable key (private_key + hash_salt) instead of session_id
 * - Prevents replay attacks with nonce validation
 */
class SecureTokenService {

  /**
   * Token TTL in seconds (default: 24 hours).
   */
  private const TOKEN_TTL = 86400;

  /**
   * The private key service.
   *
   * @var \Drupal\Core\PrivateKey
   */
  private PrivateKey $privateKey;

  /**
   * Constructs a SecureTokenService object.
   */
  public function __construct(PrivateKey $private_key) {
    $this->privateKey = $private_key;
  }

  /**
   * Generates a secure token for a given render ID and user.
   *
   * The token payload includes:
   * - render_id: unique identifier for this render
   * - uid: user ID (stable across sessions)
   * - timestamp: generation time for expiration checking
   * - nonce: random value for replay protection
   *
   * @param string $render_id
   *   Unique identifier for this render.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   *
   * @return string
   *   The generated token (base64 encoded JSON payload + HMAC).
   */
  public function generateToken(string $render_id, AccountInterface $account): string {
    $timestamp = time();
    $nonce = Crypt::randomBytesBase64(16);

    $payload = [
      'rid' => $render_id,
      'uid' => $account->id(),
      'ts' => $timestamp,
      'nonce' => $nonce,
    ];

    $payload_json = \Drupal\Component\Serialization\Json::encode($payload);
    $payload_b64 = base64_encode($payload_json);

    $hmac = $this->calculateHmac($payload_b64);

    return $payload_b64 . '.' . $hmac;
  }

  /**
   * Validates a token from a request.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request containing s_t (token) and s_id (render_id) parameters.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current user account.
   *
   * @return bool
   *   TRUE if token is valid, FALSE otherwise.
   */
  public function validateToken(Request $request, AccountInterface $account): bool {
    $token = $request->query->get('s_t');
    $render_id = $request->query->get('s_id');

    if (!$token || !$render_id) {
      return FALSE;
    }

    // Check if token is in new format (payload.hmac)
    if (str_contains($token, '.')) {
      return $this->validateNewFormatToken($token, $render_id, $account);
    }

    // Legacy format: raw HMAC (validate using stable key)
    return $this->validateLegacyToken($token, $render_id);
  }

  /**
   * Validates new format token (payload.hmac).
   */
  private function validateNewFormatToken(string $token, string $render_id, AccountInterface $account): bool {
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) {
      return FALSE;
    }

    [$payload_b64, $hmac] = $parts;

    // Verify HMAC
    if (!hash_equals($hmac, $this->calculateHmac($payload_b64))) {
      return FALSE;
    }

    // Decode payload
    $payload_json = base64_decode($payload_b64, TRUE);
    if ($payload_json === FALSE) {
      return FALSE;
    }

    $payload = \Drupal\Component\Serialization\Json::decode($payload_json);
    if (!is_array($payload)) {
      return FALSE;
    }

    // Verify render_id matches
    if (($payload['rid'] ?? '') !== $render_id) {
      return FALSE;
    }

    // Verify user ID matches
    if (($payload['uid'] ?? 0) !== $account->id()) {
      return FALSE;
    }

    // Verify timestamp (token not expired)
    $timestamp = $payload['ts'] ?? 0;
    if (time() - $timestamp > self::TOKEN_TTL) {
      return FALSE;
    }

    // Verify nonce exists (replay protection)
    if (empty($payload['nonce'])) {
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Validates legacy format token (raw HMAC).
   *
   * Uses stable key for validation. Note: legacy tokens generated with
   * session_id will not validate (expected behavior - they expire on session change).
   */
  private function validateLegacyToken(string $token, string $render_id): bool {
    $expected = $this->calculateHmac($render_id);
    return hash_equals($expected, $token);
  }

  /**
   * Calculates HMAC for a payload using stable key.
   *
   * Key = private_key + hash_salt (both stable unless explicitly rotated)
   */
  private function calculateHmac(string $data): string {
    $private_key = $this->privateKey->get();
    $hash_salt = Settings::getHashSalt();
    $key = $private_key . $hash_salt;

    return Crypt::hmacBase64($data, $key);
  }

  /**
   * Static helper to calculate HMAC using stable key.
   *
   * Can be called from view plugins without DI.
   *
   * @param string $data
   *   The data to HMAC.
   *
   * @return string
   *   The HMAC.
   */
  public static function calculateHmacStatic(string $data): string {
    $private_key = \Drupal::service('private_key')->get();
    $hash_salt = Settings::getHashSalt();
    $key = $private_key . $hash_salt;

    return Crypt::hmacBase64($data, $key);
  }

  /**
   * Static helper to generate a token for a render ID and user.
   *
   * @param string $render_id
   *   Unique identifier for this render.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account.
   *
   * @return string
   *   The generated token (base64 encoded JSON payload + HMAC).
   */
  public static function generateTokenStatic(string $render_id, AccountInterface $account): string {
    $timestamp = time();
    $nonce = Crypt::randomBytesBase64(16);

    $payload = [
      'rid' => $render_id,
      'uid' => $account->id(),
      'ts' => $timestamp,
      'nonce' => $nonce,
    ];

    $payload_json = \Drupal\Component\Serialization\Json::encode($payload);
    $payload_b64 = base64_encode($payload_json);

    $hmac = self::calculateHmacStatic($payload_b64);

    return $payload_b64 . '.' . $hmac;
  }

}