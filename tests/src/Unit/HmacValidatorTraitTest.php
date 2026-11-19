<?php

declare(strict_types=1);

namespace Drupal\Tests\media_album_av\Unit;

use Drupal\Component\DependencyInjection\Container;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\PrivateKey;
use Drupal\Core\Session\SessionManagerInterface;
use Drupal\media_album_av\HmacValidatorTrait;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the HMAC validation used to protect private album files.
 *
 * This is security-critical: a wrong implementation leaks private media.
 * The token is HMAC(render_id, session_id + private_key) transmitted as
 * ?s_t=...&s_id=...
 *
 * @group media_album_av
 * @coversDefaultClass \Drupal\media_album_av\HmacValidatorTrait
 */
class HmacValidatorTraitTest extends UnitTestCase {

  /**
   * The expected HMAC for (render_id="render-123", session="sess-42").
   *
   * @var string
   */
  protected string $validToken;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $private_key = 'super-secret-key';
    $session_id = 'sess-42';
    $this->validToken = Crypt::hmacBase64('render-123', $session_id . $private_key);

    $session_manager = $this->createMock(SessionManagerInterface::class);
    $session_manager->method('getId')->willReturn($session_id);

    $key = $this->createMock(PrivateKey::class);
    $key->method('get')->willReturn($private_key);

    $container = new Container();
    $container->set('session_manager', $session_manager);
    $container->set('private_key', $key);
    \Drupal::setContainer($container);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::setContainer(new Container());
    parent::tearDown();
  }

  /**
   * Builds the object under test.
   */
  protected function buildSubject(): object {
    return new class {
      use HmacValidatorTrait;

      /**
       * Exposes the protected method for testing.
       */
      public function check(Request $request): bool {
        return $this->validateHmac($request);
      }

    };
  }

  /**
   * Tests that missing query parameters are rejected.
   *
   * @covers ::validateHmac
   */
  public function testMissingParametersAreRejected(): void {
    $subject = $this->buildSubject();

    $this->assertFalse($subject->check(new Request()));
    $this->assertFalse($subject->check(new Request(['s_t' => $this->validToken])));
    $this->assertFalse($subject->check(new Request(['s_id' => 'render-123'])));
    $this->assertFalse($subject->check(new Request(['s_t' => '', 's_id' => ''])));
  }

  /**
   * Tests that a correctly computed token is accepted.
   *
   * @covers ::validateHmac
   */
  public function testValidTokenIsAccepted(): void {
    $request = new Request([
      's_t' => $this->validToken,
      's_id' => 'render-123',
    ]);

    $this->assertTrue($this->buildSubject()->check($request));
  }

  /**
   * Tests that a tampered token is rejected.
   *
   * @covers ::validateHmac
   */
  public function testTamperedTokenIsRejected(): void {
    $request = new Request([
      's_t' => $this->validToken . 'x',
      's_id' => 'render-123',
    ]);

    $this->assertFalse($this->buildSubject()->check($request));
  }

  /**
   * Tests that a token cannot be replayed with another render id.
   *
   * @covers ::validateHmac
   */
  public function testTokenBoundToRenderId(): void {
    $request = new Request([
      's_t' => $this->validToken,
      's_id' => 'another-render',
    ]);

    $this->assertFalse($this->buildSubject()->check($request));
  }

}
