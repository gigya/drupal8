<?php

declare(strict_types=1);

namespace Drupal\Tests\gigya_ds\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests _gigya_ds_create_query() builds queries without PHP warnings.
 *
 * The mappings have no OIDs, so no Data Store request is sent.
 */
#[Group('gigya')]
#[RunTestsInSeparateProcesses]
final class GigyaDsCreateQueryTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'gigya', 'gigya_raas', 'gigya_ds'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('gigya_encryption_key', bin2hex(random_bytes(64)));
    $this->installConfig(['gigya', 'gigya_raas', 'gigya_ds']);
  }

  /**
   * Building a query raises no "Undefined array key/variable" warnings.
   */
  #[DataProvider('mappingProvider')]
  public function testCreateQueryRaisesNoWarnings(array $gigya_keyed, bool $use_search): void {
    $this->config('gigya_ds.settings')->set('gigya_ds.gigya_ds_use_search', $use_search)->save();

    $warnings = [];
    set_error_handler(function (int $errno, string $message) use (&$warnings): bool {
      $warnings[] = $message;
      return TRUE;
    }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
    try {
      $result = _gigya_ds_create_query($gigya_keyed, 'test-uid');
    }
    finally {
      restore_error_handler();
    }

    $this->assertSame([], $warnings);
    $this->assertSame([], $result);
  }

  /**
   * Data provider for testCreateQueryRaisesNoWarnings().
   */
  public static function mappingProvider(): array {
    $no_oid = [['custom' => ['oid' => '']]];
    $ds_fields = [
      'ds.typeA.field1' => $no_oid,
      'ds.typeA.field2' => $no_oid,
      'ds.typeB.field1' => $no_oid,
    ];
    return [
      'ds.* fields, get' => [$ds_fields, FALSE],
      'ds.* fields, search' => [$ds_fields, TRUE],
      'no ds.* fields' => [['profile.firstName' => [['custom' => []]]], FALSE],
      'empty mapping' => [[], FALSE],
    ];
  }

}
