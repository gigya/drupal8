<?php

declare(strict_types=1);

namespace Drupal\Tests\gigya\Unit;

use Drupal\gigya\CmsStarterKit\fieldMapping\CmsUpdater;
use Drupal\gigya\CmsStarterKit\fieldMapping\GigyaUpdater;
use Drupal\gigya\CmsStarterKit\user\GigyaUser;
use Drupal\gigya_raas\EventSubscriber\GigyaRaasEventSubscriber;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Regression tests for the Drupal 12 / Symfony 8 / PHP 8.5 compatibility fixes.
 */
#[Group('gigya')]
final class Php85CompatibilityTest extends UnitTestCase {

  /**
   * Temporary mapping file used by CmsUpdater.
   */
  private string $mappingFile;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->mappingFile = tempnam(sys_get_temp_dir(), 'gigya_map');
    file_put_contents($this->mappingFile, '[]');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    @unlink($this->mappingFile);
    parent::tearDown();
  }

  /**
   * CmsUpdater must type-hint GigyaUser with the namespace's real case.
   *
   * PSR-4 autoloading is case-sensitive on Linux, so a type hint of
   * "...\User\GigyaUser" (folder is "user/") cannot be autoloaded.
   */
  public function testCmsUpdaterTypeHintMatchesGigyaUserCase(): void {
    $param = (new \ReflectionMethod(CmsUpdater::class, '__construct'))->getParameters()[0];
    $this->assertSame(GigyaUser::class, $param->getType()->getName());
  }

  /**
   * CmsUpdater accepts an autoloaded GigyaUser.
   */
  public function testCmsUpdaterAcceptsGigyaUser(): void {
    $user = new GigyaUser(NULL);
    $updater = new class($user, $this->mappingFile) extends CmsUpdater {

      /**
       * {@inheritdoc}
       */
      protected function callCmsHook() {}

      /**
       * {@inheritdoc}
       */
      protected function saveCmsAccount(&$cmsAccount, $cmsAccountSaver) {}

      /**
       * {@inheritdoc}
       */
      protected function setAccountValues(&$account) {}

      /**
       * {@inheritdoc}
       */
      public function retrieveFieldMappings() {}

    };
    $this->assertSame($user, $updater->getGigyaUser());
  }

  /**
   * GigyaUpdater::castVal() handles "long".
   *
   * The old "case 'long';" syntax is deprecated in PHP 8.5.
   */
  #[DataProvider('castProvider')]
  public function testGigyaUpdaterCastVal(string $type, mixed $value, mixed $expected): void {
    $updater = (new \ReflectionClass(new class() extends GigyaUpdater {

      public function __construct() {}

      /**
       * {@inheritdoc}
       */
      protected function callCmsHook() {}

      /**
       * {@inheritdoc}
       */
      protected function setMappingCache($mappingConf) {}

      /**
       * {@inheritdoc}
       */
      protected function getMappingFromCache() {}

    }))->newInstanceWithoutConstructor();
    $conf = new class($type) {

      public function __construct(private string $type) {}

      /**
       * Returns the configured Gigya type.
       */
      public function getGigyaType(): string {
        return $this->type;
      }

    };
    $result = (new \ReflectionMethod(GigyaUpdater::class, 'castVal'))->invoke($updater, $value, $conf);
    $this->assertSame($expected, $result);
  }

  /**
   * Data provider for testGigyaUpdaterCastVal().
   */
  public static function castProvider(): array {
    return [
      'long' => ['long', '42', 42],
      'int' => ['int', '7', 7],
      'string' => ['string', 5, '5'],
    ];
  }

  /**
   * Symfony 8 requires EventSubscriberInterface::getSubscribedEvents(): array.
   */
  public function testEventSubscriberDeclaresArrayReturnType(): void {
    $method = new \ReflectionMethod(GigyaRaasEventSubscriber::class, 'getSubscribedEvents');
    $this->assertSame('array', (string) $method->getReturnType());
    $this->assertIsArray(GigyaRaasEventSubscriber::getSubscribedEvents());
  }

}
