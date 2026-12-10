<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tests\Traits\DeployWorkflowTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the configuration that the deploy workflow reads.
 *
 * Deployment is optional, so every step is gated on DEPLOY_REMOTE and a notice
 * step reports the skip. Without the gate, the SSH key step fails on the empty
 * key of every repository that has not configured deployment.
 *
 * DEPLOY_PROCEED comes from a repository variable, with the secret as a
 * fallback that a warning step reports.
 */
#[Group('p0')]
final class DeployWorkflowConfigurationTest extends UnitTestCase {

  use DeployWorkflowTrait;

  protected const string NOTICE_STEP = 'Report missing deployment configuration';

  protected const string PROCEED_SECRET_STEP = 'Report DEPLOY_PROCEED secret';

  protected const string CONFIGURED = "\${{ env.DEPLOY_REMOTE != '' }}";

  protected const string NOT_CONFIGURED = "\${{ env.DEPLOY_REMOTE == '' }}";

  public function testRemoteIsReadIntoTheJobEnvironment(): void {
    $remote = self::deployChild(self::deployChild(self::deployJob(), 'env'), 'DEPLOY_REMOTE');

    $this->assertSame('${{ secrets.DEPLOY_REMOTE }}', $remote, 'The step conditions read DEPLOY_REMOTE, so it must be defined for the whole job.');
  }

  public function testStepsRequireRemote(): void {
    $ungated = [];

    foreach (self::deploySteps() as $step) {
      $name = self::deployChild($step, 'name');

      if (in_array($name, [self::NOTICE_STEP, self::PROCEED_SECRET_STEP], TRUE)) {
        continue;
      }

      if (self::deployChild($step, 'if') !== self::CONFIGURED) {
        $ungated[] = is_string($name) ? $name : '(unnamed)';
      }
    }

    $this->assertSame([], $ungated, sprintf('Steps of the deploy job must run only when DEPLOY_REMOTE is set: %s', implode(', ', $ungated)));
  }

  public function testNoticeRequiresMissingRemote(): void {
    $step = self::deployStep(self::NOTICE_STEP);

    $this->assertSame(self::NOT_CONFIGURED, self::deployChild($step, 'if'), sprintf('The "%s" step must run only when DEPLOY_REMOTE is not set.', self::NOTICE_STEP));

    $script = self::deployChild($step, 'run');
    $this->assertIsString($script);
    $this->assertStringContainsString('::notice::', $script);
    $this->assertStringContainsString('DEPLOY_REMOTE', $script);
  }

  public function testProceedPrefersVariable(): void {
    $proceed = self::deployChild(self::deployChild(self::deployJob(), 'env'), 'DEPLOY_PROCEED');

    $this->assertSame('${{ vars.DEPLOY_PROCEED || secrets.DEPLOY_PROCEED }}', $proceed, 'DEPLOY_PROCEED must come from the repository variable, with the secret as the fallback.');
  }

  public function testProceedSecretWarning(): void {
    $step = self::deployStep(self::PROCEED_SECRET_STEP);

    $this->assertSame("\${{ vars.DEPLOY_PROCEED == '' && env.DEPLOY_PROCEED != '' }}", self::deployChild($step, 'if'), sprintf('The "%s" step must run only when DEPLOY_PROCEED comes from the secret.', self::PROCEED_SECRET_STEP));

    $script = self::deployChild($step, 'run');
    $this->assertIsString($script);
    $this->assertStringContainsString('::warning::', $script);
    $this->assertStringContainsString('repository variable', $script);
    $this->assertStringContainsString('delete the secret', $script);
    $this->assertMatchesRegularExpression('/Eddy \d+\.\d+\.\d+ stops reading/', $script);
    // A secret of 1 masks the digits of the release, and the link holds none.
    $this->assertStringContainsString('https://eddy.drevops.com/deployment#move-deploy_proceed-to-a-variable', $script);
    $this->assertStringContainsString('### Move `DEPLOY_PROCEED` to a variable', File::read(self::rootDir() . '/.eddy/docs/content/deployment/README.mdx'), 'The section that the warning links to must exist.');
  }

  #[DataProvider('dataProviderProceedSecretRemovalIsDocumented')]
  public function testProceedSecretRemovalIsDocumented(string $file): void {
    $this->assertStringContainsString('Eddy ' . self::proceedSecretRemovalRelease(), File::read(self::rootDir() . '/' . $file), sprintf('%s must name the release that stops reading the DEPLOY_PROCEED secret, as the deploy workflow does.', $file));
  }

  public static function dataProviderProceedSecretRemovalIsDocumented(): \Iterator {
    yield 'releasing guide' => ['RELEASING.dist.md'];
    yield 'deployment page' => ['.eddy/docs/content/deployment/README.mdx'];
    yield 'environment variables page' => ['.eddy/docs/content/development/environment-variables.mdx'];
    yield 'update skill' => ['.eddy/skills/update-consumer-eddy/SKILL.md'];
  }

  /**
   * Read the release that the DEPLOY_PROCEED secret warning names.
   *
   * @return string
   *   The release, such as 6.1.0.
   */
  protected static function proceedSecretRemovalRelease(): string {
    $script = self::deployChild(self::deployStep(self::PROCEED_SECRET_STEP), 'run');

    if (!is_string($script) || preg_match('/Eddy (\d+\.\d+\.\d+) stops reading/', $script, $matches) !== 1) {
      self::fail(sprintf('The "%s" step names no release that stops reading the secret.', self::PROCEED_SECRET_STEP));
    }

    return $matches[1];
  }

}
