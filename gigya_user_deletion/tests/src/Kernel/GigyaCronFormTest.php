<?php

declare(strict_types=1);

namespace Drupal\Tests\gigya_user_deletion\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\gigya_user_deletion\Form\GigyaCronForm;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the job-frequency handling of the user-deletion cron form.
 *
 * Only job-disabled submissions are saved, so no S3 validation call is made.
 */
#[Group('gigya')]
#[RunTestsInSeparateProcesses]
final class GigyaCronFormTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'gigya', 'gigya_raas', 'gigya_user_deletion'];

  /**
   * {@inheritdoc}
   *
   * @todo Remove once gigya_user_deletion.schema.yml declares
   *   storageDetails.region, which GigyaCronForm::submitForm() saves.
   */
  protected static array $configSchemaCheckerExclusions = ['gigya_user_deletion.job'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('gigya_encryption_key', bin2hex(random_bytes(64)));
    $this->installEntitySchema('user');
    $this->installConfig(['gigya', 'gigya_raas', 'gigya_user_deletion']);
  }

  /**
   * Submits the cron form programmatically.
   */
  private function submit(string $frequency, bool $enable_job = FALSE): FormState {
    $form_state = (new FormState())->setValues([
      // Programmatic submissions only uncheck a checkbox when it is NULL.
      'enableJob' => $enable_job ? 1 : NULL,
      'jobFrequency' => $frequency,
      'deletionType' => 'soft',
      'region' => 'us-east-1',
      'op' => 'Save configuration',
    ]);
    \Drupal::formBuilder()->submitForm(GigyaCronForm::class, $form_state);
    return $form_state;
  }

  /**
   * Returns the stored job frequency in seconds.
   */
  private function storedFrequency(): mixed {
    return \Drupal::config('gigya_user_deletion.job')->get('gigya_user_deletion.jobFrequency');
  }

  /**
   * Numeric minutes are saved as seconds, exactly as before the fix.
   */
  #[DataProvider('numericProvider')]
  public function testNumericFrequencyIsSavedInSeconds(string $minutes, int $seconds): void {
    $form_state = $this->submit($minutes);
    $this->assertSame([], $form_state->getErrors());
    $this->assertEquals($seconds, $this->storedFrequency());
  }

  /**
   * Data provider for testNumericFrequencyIsSavedInSeconds().
   */
  public static function numericProvider(): array {
    return [
      'whole minutes' => ['1440', 86400],
      'surrounding spaces' => [' 30 ', 1800],
      'decimal minutes' => ['1.5', 90],
    ];
  }

  /**
   * An empty frequency on a disabled job saves "no frequency" (used to 500).
   */
  public function testEmptyFrequencyOnDisabledJobIsSaved(): void {
    $form_state = $this->submit('');
    $this->assertSame([], $form_state->getErrors());
    $this->assertEmpty($this->storedFrequency());
  }

  /**
   * A non-numeric frequency is a form error, not a TypeError (used to 500).
   */
  #[DataProvider('nonNumericProvider')]
  public function testNonNumericFrequencyIsRejected(bool $enable_job): void {
    $before = $this->storedFrequency();
    $form_state = $this->submit('abc', $enable_job);

    $errors = $form_state->getErrors();
    $this->assertArrayHasKey('jobFrequency', $errors);
    $this->assertStringContainsString('must be a number', (string) $errors['jobFrequency']);
    $this->assertSame($before, $this->storedFrequency(), 'Nothing was saved.');
  }

  /**
   * Data provider for testNonNumericFrequencyIsRejected().
   */
  public static function nonNumericProvider(): array {
    return ['job disabled' => [FALSE], 'job enabled' => [TRUE]];
  }

}
