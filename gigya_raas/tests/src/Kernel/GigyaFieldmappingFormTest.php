<?php

declare(strict_types=1);

namespace Drupal\Tests\gigya_raas\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\gigya_raas\Form\GigyaFieldmappingForm;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests saving the RaaS field-mapping form.
 */
#[Group('gigya')]
#[RunTestsInSeparateProcesses]
final class GigyaFieldmappingFormTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'gigya', 'gigya_raas'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('gigya_encryption_key', bin2hex(random_bytes(64)));
    $this->installEntitySchema('user');
    $this->installConfig(['gigya', 'gigya_raas']);
  }

  /**
   * Saving the form works and raises no PHP warnings ("Undefined $helper").
   */
  public function testSaveRaisesNoWarnings(): void {
    $form_state = (new FormState())->setValues([
      'uid_mapping' => '',
      'gigya_fieldmapping_config' => '{"profile.firstName": [{"cmsName": "name"}]}',
      'enable_job' => 0,
      'email_on_success' => '',
      'email_on_failure' => '',
      'op' => 'Save configuration',
    ]);

    $warnings = [];
    set_error_handler(function (int $errno, string $message) use (&$warnings): bool {
      $warnings[] = $message;
      return TRUE;
    }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
    try {
      \Drupal::formBuilder()->submitForm(GigyaFieldmappingForm::class, $form_state);
    }
    finally {
      restore_error_handler();
    }

    $this->assertSame([], $warnings);
    $this->assertSame([], $form_state->getErrors());
    $this->assertSame(
      '{"profile.firstName": [{"cmsName": "name"}]}',
      \Drupal::config('gigya_raas.fieldmapping')->get('gigya.fieldmapping_config'),
    );
  }

}
