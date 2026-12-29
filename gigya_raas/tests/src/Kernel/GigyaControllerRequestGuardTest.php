<?php

declare(strict_types=1);

namespace Drupal\Tests\gigya_raas\Kernel;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\gigya\Helper\GigyaHelper;
use Drupal\gigya_raas\GigyaController;
use Drupal\gigya_raas\Helper\GigyaRaasHelper;
use Drupal\KernelTests\KernelTestBase;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the RaaS AJAX endpoints' request handling.
 *
 * The Gigya helpers are mocked, so no request ever leaves the test.
 */
#[Group('gigya')]
#[RunTestsInSeparateProcesses]
final class GigyaControllerRequestGuardTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'gigya', 'gigya_raas'];

  /**
   * The mocked RaaS helper.
   */
  private GigyaRaasHelper&MockObject $raasHelper;

  /**
   * The controller under test.
   */
  private GigyaController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('gigya_encryption_key', bin2hex(random_bytes(64)));
    $this->installEntitySchema('user');
    $this->installConfig(['gigya', 'gigya_raas']);
    $this->raasHelper = $this->createMock(GigyaRaasHelper::class);
    $this->controller = new GigyaController($this->raasHelper, $this->createStub(GigyaHelper::class));
  }

  /**
   * RequestValue() mirrors the removed Request::get(): attributes, query, body.
   */
  #[AllowMockObjectsWithoutExpectations]
  public function testRequestValueLookupOrderAndRawValues(): void {
    $method = new \ReflectionMethod($this->controller, 'requestValue');
    $request = Request::create('/x?q=query&both=query', 'POST', [
      'body' => 'body',
      'both' => 'body',
      'nested' => ['a' => ['b' => 'c']],
    ]);
    $request->attributes->set('attr', 'attribute');

    $this->assertSame('attribute', $method->invoke($this->controller, $request, 'attr'));
    $this->assertSame('query', $method->invoke($this->controller, $request, 'q'));
    $this->assertSame('body', $method->invoke($this->controller, $request, 'body'));
    $this->assertSame('query', $method->invoke($this->controller, $request, 'both'), 'Query string wins over body, as Request::get() did.');
    $this->assertSame(['a' => ['b' => 'c']], $method->invoke($this->controller, $request, 'nested'));
    $this->assertNull($method->invoke($this->controller, $request, 'missing'));
  }

  /**
   * Malformed profile/field-mapping payloads are rejected before validation.
   */
  #[DataProvider('malformedProfilePayloads')]
  public function testProfileEndpointsRejectMalformedPayload(array $post): void {
    $this->raasHelper->expects($this->never())->method('validateAndFetchRaasUser');

    foreach (['gigyaRaasProfileAjax', 'gigyaRaasProcessFieldMapping'] as $endpoint) {
      $response = $this->controller->{$endpoint}(Request::create('/gigya/x', 'POST', $post));
      $this->assertInstanceOf(AjaxResponse::class, $response);
      $this->assertSame([], $response->getCommands(), $endpoint);
    }
  }

  /**
   * Data provider for testProfileEndpointsRejectMalformedPayload().
   */
  public static function malformedProfilePayloads(): array {
    return [
      'no gigyaData' => [[]],
      'gigyaData is a string' => [['gigyaData' => 'oops']],
      'missing UID' => [['gigyaData' => ['UIDSignature' => 's', 'signatureTimestamp' => '1']]],
      'missing signature' => [['gigyaData' => ['UID' => 'u', 'signatureTimestamp' => '1']]],
      'UID is an array' => [['gigyaData' => ['UID' => ['x'], 'UIDSignature' => 's']]],
      'signature is an array' => [['gigyaData' => ['UID' => 'u', 'UIDSignature' => ['s']]]],
    ];
  }

  /**
   * Well-formed profile payloads still reach Gigya validation unchanged.
   */
  public function testProfileEndpointPassesWellFormedPayloadToValidation(): void {
    $this->raasHelper->expects($this->once())
      ->method('validateAndFetchRaasUser')
      ->with('uid-1', 'sig-1', '1700000000')
      ->willReturn(FALSE);

    $response = $this->controller->gigyaRaasProfileAjax(Request::create('/gigya/raas-profile-update', 'POST', [
      'gigyaData' => ['UID' => 'uid-1', 'UIDSignature' => 'sig-1', 'signatureTimestamp' => '1700000000'],
    ]));
    $this->assertSame([], $response->getCommands());
  }

  /**
   * In RSA mode the id_token is the signature; UIDSignature is not required.
   */
  public function testProfileEndpointUsesIdTokenInRsaMode(): void {
    $this->config('gigya.settings')->set('gigya.gigya_auth_mode', 'user_rsa')->save();
    $controller = new GigyaController($this->raasHelper, $this->createStub(GigyaHelper::class));
    $this->raasHelper->expects($this->once())
      ->method('validateAndFetchRaasUser')
      ->with('uid-1', 'jwt-token', NULL)
      ->willReturn(FALSE);

    $controller->gigyaRaasProfileAjax(Request::create('/gigya/raas-profile-update', 'POST', [
      'gigyaData' => ['UID' => 'uid-1', 'id_token' => 'jwt-token'],
    ]));
  }

  /**
   * Malformed login requests are rejected before validation.
   */
  #[DataProvider('malformedLoginPayloads')]
  public function testLoginRejectsMalformedPayload(array $post): void {
    $this->raasHelper->expects($this->never())->method('validateAndFetchRaasUser');

    $response = $this->controller->gigyaRaasLoginAjax(Request::create('/gigya/raas-login', 'POST', $post));
    $this->assertInstanceOf(AjaxResponse::class, $response);
    $this->assertSame([], $response->getCommands());
  }

  /**
   * Data provider for testLoginRejectsMalformedPayload().
   */
  public static function malformedLoginPayloads(): array {
    return [
      'empty' => [[]],
      'missing uid' => [['uid_sig' => 's', 'sig_timestamp' => '1']],
      'missing signature' => [['uid' => 'u', 'sig_timestamp' => '1']],
      'uid is an array' => [['uid' => ['u'], 'uid_sig' => 's']],
      'signature is an array' => [['uid' => 'u', 'uid_sig' => ['s']]],
      'session validation, no data' => [['is_session_validation_process' => '1']],
    ];
  }

  /**
   * A well-formed login with a bad signature still gets the normal error.
   */
  public function testLoginPassesWellFormedPayloadToValidation(): void {
    $this->raasHelper->expects($this->once())
      ->method('validateAndFetchRaasUser')
      ->with('uid-1', 'sig-1', '1700000000')
      ->willReturn(FALSE);

    $response = $this->controller->gigyaRaasLoginAjax(Request::create('/gigya/raas-login', 'POST', [
      'uid' => 'uid-1',
      'uid_sig' => 'sig-1',
      'sig_timestamp' => '1700000000',
    ]));
    $commands = $response->getCommands();
    $this->assertCount(1, $commands);
    $this->assertSame('alert', $commands[0]['command']);
    $this->assertStringContainsString('Something went wrong', (string) $commands[0]['text']);
  }

  /**
   * In RSA mode login validates with the id_token, without uid_sig.
   */
  public function testLoginUsesIdTokenInRsaMode(): void {
    $this->config('gigya.settings')->set('gigya.gigya_auth_mode', 'user_rsa')->save();
    $this->raasHelper->expects($this->once())
      ->method('validateAndFetchRaasUser')
      ->with('uid-1', 'jwt-token', NULL)
      ->willReturn(FALSE);

    $this->controller->gigyaRaasLoginAjax(Request::create('/gigya/raas-login', 'POST', [
      'uid' => 'uid-1',
      'id_token' => 'jwt-token',
    ]));
  }

  /**
   * Dynamic-session JWTs are signed correctly with firebase/php-jwt 7.
   */
  #[AllowMockObjectsWithoutExpectations]
  public function testDynamicSessionJwtSignature(): void {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $private_pem);
    $public_pem = openssl_pkey_get_details($key)['key'];
    $expiration = time() + 600;

    $jwt = (new \ReflectionMethod($this->controller, 'calculateDynamicSessionSignatureJwtSigned'))
      ->invoke($this->controller, 'login-token', $expiration, 'app-key', $private_pem);

    $headers = new \stdClass();
    $claims = JWT::decode($jwt, new Key($public_pem, 'RS256'), $headers);
    $this->assertSame('app-key', $headers->kid);
    $this->assertSame('login-token', $claims->sub);
    $this->assertSame('gltexp', $claims->aud);
    $this->assertSame($expiration, $claims->exp);
  }

}
