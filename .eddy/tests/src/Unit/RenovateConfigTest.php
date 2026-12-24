<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the update policy that the Renovate configuration sets.
 *
 * Without lock file maintenance, Renovate never updates the transitive npm
 * dependencies in `package-lock.json` that the direct ones still accept. A
 * lock refresh also moves runtime `dependencies` within their ranges, so it
 * waits for a review.
 *
 * The install snapshot pins `renovate.json`, but a snapshot update accepts
 * any change to it.
 */
#[Group('p0')]
final class RenovateConfigTest extends UnitTestCase {

  #[DataProvider('dataProviderLockFileMaintenanceOption')]
  public function testLockFileMaintenanceOption(string $option, bool $expected): void {
    $this->assertSame($expected, self::lockFileMaintenanceOption($option), sprintf('The lock file maintenance update in renovate.json must resolve "%s" to %s.', $option, var_export($expected, TRUE)));
  }

  public static function dataProviderLockFileMaintenanceOption(): \Iterator {
    yield 'enabled' => ['option' => 'enabled', 'expected' => TRUE];
    yield 'automerge' => ['option' => 'automerge', 'expected' => FALSE];
  }

  public function testDevcontainerManagerIsEnabled(): void {
    $this->assertContains('devcontainer', (array) (self::config()['enabledManagers'] ?? []), 'renovate.json must update the image and the features of the dev container.');
  }

  public function testMinimumReleaseAge(): void {
    $config = self::config();

    $this->assertSame('12 hours', $config['minimumReleaseAge'] ?? NULL, 'renovate.json must hold every new version back for 12 hours.');
    $this->assertTrue($config['minimumReleaseAgePackageManagerSync'] ?? NULL, 'renovate.json must pass the release age to npm, so lock file maintenance waits too.');
    $this->assertSame('strict', $config['internalChecksFilter'] ?? NULL, 'renovate.json must hold back an update until the release age passes.');

    $this->assertArrayNotHasKey('minimumReleaseAgeBehaviour', $config, 'renovate.json must require a release timestamp unless a package rule says otherwise.');

    foreach (self::packageRules() as $rule) {
      $this->assertArrayNotHasKey('minimumReleaseAge', $rule, 'No package rule may shorten the release age.');

      if (array_key_exists('minimumReleaseAgeBehaviour', $rule)) {
        // Git refs have no timestamps, so the keyring commit skips the check
        // and waits for a review instead.
        $allowed = [
          ['matchDatasources' => ['docker'], 'minimumReleaseAgeBehaviour' => 'timestamp-optional'],
          ['matchManagers' => ['custom.regex'], 'matchDepNames' => ['nodejs/release-keys'], 'groupName' => 'Node.js release keys', 'groupSlug' => 'node-release-keys', 'automerge' => FALSE, 'minimumReleaseAgeBehaviour' => 'timestamp-optional'],
        ];
        $this->assertContains($rule, $allowed, 'Only the docker datasource, which has release timestamps on Docker Hub alone, and the Node.js release keys, which are reviewed by hand, may skip the timestamp check.');
      }
    }
  }

  /**
   * @param array<string, string> $update
   * @param array<string, mixed> $expected
   */
  #[DataProvider('dataProviderUpdatePolicy')]
  public function testUpdatePolicy(array $update, array $expected): void {
    $resolved = self::resolve($update);

    $this->assertSame($expected, array_intersect_key($resolved, $expected), 'renovate.json resolves an unexpected policy for ' . json_encode($update) . '.');
  }

  public static function dataProviderUpdatePolicy(): \Iterator {
    yield 'npm runtime dependency' => [
      ['manager' => 'npm', 'datasource' => 'npm', 'depType' => 'dependencies', 'depName' => 'is-positive', 'updateType' => 'minor'],
      ['enabled' => TRUE, 'automerge' => FALSE, 'groupSlug' => 'runtime', 'minimumReleaseAgeBehaviour' => 'timestamp-required'],
    ];

    yield 'npm development dependency' => [
      ['manager' => 'npm', 'datasource' => 'npm', 'depType' => 'devDependencies', 'depName' => 'eslint', 'updateType' => 'minor'],
      ['enabled' => TRUE, 'automerge' => TRUE, 'groupSlug' => 'all'],
    ];

    yield 'GitHub Action' => [
      ['manager' => 'github-actions', 'datasource' => 'github-tags', 'depType' => 'action', 'depName' => 'actions/checkout', 'updateType' => 'digest', 'packageFile' => '.github/workflows/test.yml'],
      ['enabled' => TRUE, 'automerge' => TRUE, 'groupSlug' => 'all', 'minimumReleaseAgeBehaviour' => 'timestamp-required'],
    ];

    // The pull request never runs these workflows, and the merge hands the
    // new action the deploy key or a write token.
    yield 'GitHub Action of the deploy workflow' => [
      ['manager' => 'github-actions', 'datasource' => 'github-tags', 'depType' => 'action', 'depName' => 'shimataro/ssh-key-action', 'updateType' => 'digest', 'packageFile' => '.github/workflows/deploy.yml'],
      ['enabled' => TRUE, 'automerge' => FALSE, 'groupSlug' => 'deploy', 'minimumReleaseAgeBehaviour' => 'timestamp-required'],
    ];

    yield 'GitHub Action shared with the deploy workflow' => [
      ['manager' => 'github-actions', 'datasource' => 'github-tags', 'depType' => 'action', 'depName' => 'actions/checkout', 'updateType' => 'digest', 'packageFile' => '.github/workflows/deploy.yml'],
      ['enabled' => TRUE, 'automerge' => FALSE, 'groupSlug' => 'deploy'],
    ];

    yield 'GitHub Action major' => [
      ['manager' => 'github-actions', 'datasource' => 'github-tags', 'depType' => 'action', 'depName' => 'actions/checkout', 'updateType' => 'major', 'packageFile' => '.github/workflows/test.yml'],
      ['enabled' => FALSE],
    ];

    yield 'GitHub Action major of the deploy workflow' => [
      ['manager' => 'github-actions', 'datasource' => 'github-tags', 'depType' => 'action', 'depName' => 'shimataro/ssh-key-action', 'updateType' => 'major', 'packageFile' => '.github/workflows/deploy.yml'],
      ['enabled' => FALSE],
    ];

    yield 'GitHub Action of the release notes workflow' => [
      ['manager' => 'github-actions', 'datasource' => 'github-tags', 'depType' => 'action', 'depName' => 'release-drafter/release-drafter', 'updateType' => 'minor', 'packageFile' => '.github/workflows/draft-release-notes.yml'],
      ['enabled' => TRUE, 'automerge' => FALSE, 'groupSlug' => 'deploy'],
    ];

    // No pull request runs the Scorecard job.
    yield 'GitHub Action of the Scorecard job' => [
      ['manager' => 'github-actions', 'datasource' => 'github-tags', 'depType' => 'action', 'depName' => 'ossf/scorecard-action', 'updateType' => 'digest', 'packageFile' => '.github/workflows/audit.yml'],
      ['enabled' => TRUE, 'automerge' => FALSE, 'groupSlug' => 'deploy', 'minimumReleaseAgeBehaviour' => 'timestamp-required'],
    ];

    // The job skips Renovate's own pull request, so the new action first runs
    // with the write token after the merge.
    yield 'GitHub Action of the assign author workflow' => [
      ['manager' => 'github-actions', 'datasource' => 'github-tags', 'depType' => 'action', 'depName' => 'toshimaru/auto-author-assign', 'updateType' => 'digest', 'packageFile' => '.github/workflows/assign-author.yml'],
      ['enabled' => TRUE, 'automerge' => FALSE, 'groupSlug' => 'deploy', 'minimumReleaseAgeBehaviour' => 'timestamp-required'],
    ];

    yield 'npm major update' => [
      ['manager' => 'npm', 'datasource' => 'npm', 'depType' => 'dependencies', 'depName' => 'is-positive', 'updateType' => 'major'],
      ['enabled' => FALSE],
    ];

    // The docker datasource reads release timestamps from Docker Hub only, so
    // an image on another registry would stay pending forever.
    yield 'dev container image digest' => [
      ['manager' => 'devcontainer', 'datasource' => 'docker', 'depType' => 'image', 'depName' => 'ghcr.io/drevops/eddy-devcontainer-php8.3', 'updateType' => 'digest', 'currentValue' => '5.3.0'],
      ['enabled' => TRUE, 'automerge' => TRUE, 'groupSlug' => 'all', 'minimumReleaseAgeBehaviour' => 'timestamp-optional'],
    ];

    // The tag is the Eddy release that the project came from, so a later
    // release of the same major updates it.
    yield 'dev container image Eddy release' => [
      ['manager' => 'devcontainer', 'datasource' => 'docker', 'depType' => 'image', 'depName' => 'ghcr.io/drevops/eddy-devcontainer-php8.5', 'updateType' => 'minor', 'currentValue' => '5.3.0'],
      ['enabled' => TRUE, 'automerge' => TRUE, 'groupSlug' => 'all', 'minimumReleaseAgeBehaviour' => 'timestamp-optional'],
    ];

    yield 'dev container image Eddy major' => [
      ['manager' => 'devcontainer', 'datasource' => 'docker', 'depType' => 'image', 'depName' => 'ghcr.io/drevops/eddy-devcontainer-php8.3', 'updateType' => 'major', 'currentValue' => '5.3.0'],
      ['enabled' => FALSE],
    ];

    // The stage of each PHP version stays on that version.
    yield 'dev container base image digest' => [
      ['manager' => 'dockerfile', 'datasource' => 'docker', 'depType' => 'stage', 'depName' => 'mcr.microsoft.com/devcontainers/php', 'updateType' => 'digest', 'currentValue' => '8.3-trixie'],
      ['enabled' => TRUE, 'automerge' => TRUE, 'groupSlug' => 'all', 'minimumReleaseAgeBehaviour' => 'timestamp-optional'],
    ];

    yield 'dev container base image PHP version' => [
      ['manager' => 'dockerfile', 'datasource' => 'docker', 'depType' => 'stage', 'depName' => 'mcr.microsoft.com/devcontainers/php', 'updateType' => 'minor', 'currentValue' => '8.3-trixie'],
      ['enabled' => FALSE],
    ];

    yield 'dev container Node.js release' => [
      ['manager' => 'custom.regex', 'datasource' => 'node', 'depType' => '', 'depName' => 'node', 'updateType' => 'minor', 'currentValue' => '22.23.5'],
      ['enabled' => TRUE, 'automerge' => TRUE, 'groupSlug' => 'all', 'minimumReleaseAgeBehaviour' => 'timestamp-required'],
    ];

    yield 'dev container Node.js major' => [
      ['manager' => 'custom.regex', 'datasource' => 'node', 'depType' => '', 'depName' => 'node', 'updateType' => 'major', 'currentValue' => '22.23.5'],
      ['enabled' => FALSE],
    ];

    yield 'dev container tool release' => [
      ['manager' => 'custom.regex', 'datasource' => 'github-tags', 'depType' => '', 'depName' => 'krakjoe/pcov', 'updateType' => 'minor', 'currentValue' => '1.0.12'],
      ['enabled' => TRUE, 'automerge' => TRUE, 'groupSlug' => 'all'],
    ];

    yield 'dev container tool major' => [
      ['manager' => 'custom.regex', 'datasource' => 'github-tags', 'depType' => '', 'depName' => 'krakjoe/pcov', 'updateType' => 'major', 'currentValue' => '1.0.12'],
      ['enabled' => FALSE],
    ];

    yield 'dev container tool release with a pinned checksum' => [
      ['manager' => 'custom.regex', 'datasource' => 'github-release-attachments', 'depType' => '', 'depName' => 'php/pie', 'updateType' => 'minor', 'currentValue' => '1.6.4'],
      ['enabled' => TRUE, 'automerge' => TRUE, 'groupSlug' => 'all', 'minimumReleaseAgeBehaviour' => 'timestamp-required'],
    ];

    yield 'workflow image digest' => [
      ['manager' => 'custom.regex', 'datasource' => 'docker', 'depType' => '', 'depName' => 'kjanat/actionlint', 'updateType' => 'digest', 'currentValue' => '1.17.0'],
      ['enabled' => TRUE, 'automerge' => TRUE, 'groupSlug' => 'all', 'minimumReleaseAgeBehaviour' => 'timestamp-optional'],
    ];

    yield 'workflow image major' => [
      ['manager' => 'custom.regex', 'datasource' => 'docker', 'depType' => '', 'depName' => 'kjanat/actionlint', 'updateType' => 'major', 'currentValue' => '1.17.0'],
      ['enabled' => FALSE],
    ];

    // The keyring decides which releasers the image trusts, so a change to
    // it is reviewed rather than merged with the other updates.
    yield 'dev container Node.js release keys' => [
      ['manager' => 'custom.regex', 'datasource' => 'git-refs', 'depType' => '', 'depName' => 'nodejs/release-keys', 'updateType' => 'digest', 'currentValue' => 'main'],
      ['enabled' => TRUE, 'automerge' => FALSE, 'groupSlug' => 'node-release-keys', 'minimumReleaseAgeBehaviour' => 'timestamp-optional'],
    ];

    yield 'dev container feature' => [
      ['manager' => 'devcontainer', 'datasource' => 'docker', 'depType' => 'feature', 'depName' => 'ghcr.io/devcontainers/features/github-cli', 'updateType' => 'minor'],
      ['enabled' => TRUE, 'automerge' => TRUE, 'groupSlug' => 'all', 'minimumReleaseAgeBehaviour' => 'timestamp-optional'],
    ];

    yield 'dev container feature major' => [
      ['manager' => 'devcontainer', 'datasource' => 'docker', 'depType' => 'feature', 'depName' => 'ghcr.io/devcontainers/features/github-cli', 'updateType' => 'major'],
      ['enabled' => FALSE],
    ];

    yield 'Node.js engine' => [
      ['manager' => 'npm', 'datasource' => 'npm', 'depType' => 'engines', 'depName' => 'node', 'updateType' => 'minor'],
      ['enabled' => FALSE],
    ];
  }

  #[DataProvider('dataProviderMajorUpdatesAreDisabled')]
  public function testMajorUpdatesAreDisabled(string $manager): void {
    $resolved = self::resolve(['manager' => $manager, 'datasource' => 'docker', 'depType' => '', 'depName' => 'vendor/package', 'updateType' => 'major', 'packageFile' => '.github/workflows/test.yml']);

    $this->assertFalse($resolved['enabled'], sprintf('renovate.json must not update the %s manager to a new major version.', $manager));
  }

  public static function dataProviderMajorUpdatesAreDisabled(): \Iterator {
    foreach ((array) (self::config()['enabledManagers'] ?? []) as $manager) {
      yield $manager => [$manager];
    }
  }

  /**
   * A pull request never runs a workflow without a 'pull_request' trigger,
   * so no check covers the new digest of an action that only it uses.
   */
  #[DataProvider('dataProviderWorkflowsOutsidePullRequestsWaitForReview')]
  public function testWorkflowsOutsidePullRequestsWaitForReview(string $workflow): void {
    $resolved = self::resolve(['manager' => 'github-actions', 'datasource' => 'github-tags', 'depType' => 'action', 'depName' => 'actions/checkout', 'updateType' => 'digest', 'packageFile' => $workflow]);

    $this->assertFalse($resolved['automerge'], sprintf('renovate.json must not automerge the actions of %s, which no pull request runs.', $workflow));
  }

  public static function dataProviderWorkflowsOutsidePullRequestsWaitForReview(): \Iterator {
    foreach (glob(self::rootDir() . '/.github/workflows/*.yml') ?: [] as $path) {
      // The scaffold's own workflows don't ship, and its code owners review
      // every change to them.
      if (str_starts_with(basename($path), 'eddy-')) {
        continue;
      }

      $workflow = Yaml::parse(File::read($path));
      $on = is_array($workflow) ? $workflow['on'] ?? [] : [];
      // The trigger takes a string, a list or a map of events.
      $triggers = is_array($on) ? (array_is_list($on) ? $on : array_keys($on)) : [$on];

      if (!in_array('pull_request', $triggers, TRUE)) {
        $file = '.github/workflows/' . basename($path);
        yield $file => [$file];
      }
    }
  }

  /**
   * Resolve an option of the lock file maintenance update.
   *
   * Renovate merges the `lockFileMaintenance` block onto the repository
   * configuration, so a value in the block wins over a top-level one. The
   * block defaults `enabled` to false.
   */
  protected static function lockFileMaintenanceOption(string $option): mixed {
    $config = self::config();
    $block = (is_array($config['lockFileMaintenance'] ?? NULL) ? $config['lockFileMaintenance'] : []) + ['enabled' => FALSE];

    return $block[$option] ?? $config[$option] ?? NULL;
  }

  /**
   * Resolve the options of an update the way Renovate applies package rules.
   *
   * Every rule whose matchers all match is merged in order, so a later rule
   * wins. Only the matchers the template uses are supported, so a new one
   * fails the test until it is added here. A value matches as a glob, as
   * Renovate matches the names and the current value.
   *
   * @param array<string, string> $update
   *   The 'manager', 'datasource', 'depType', 'depName' and 'updateType' of
   *   the update, and its 'currentValue' and 'packageFile' when a rule
   *   matches on them.
   *
   * @return array<string, mixed>
   *   The resolved 'enabled', 'automerge', 'groupSlug' and
   *   'minimumReleaseAgeBehaviour' options.
   */
  protected static function resolve(array $update): array {
    $config = self::config();
    $resolved = ['enabled' => TRUE, 'automerge' => $config['automerge'] ?? FALSE, 'groupSlug' => NULL, 'minimumReleaseAgeBehaviour' => $config['minimumReleaseAgeBehaviour'] ?? 'timestamp-required'];
    $matchers = ['matchManagers' => 'manager', 'matchDatasources' => 'datasource', 'matchDepTypes' => 'depType', 'matchDepNames' => 'depName', 'matchPackageNames' => 'depName', 'matchUpdateTypes' => 'updateType', 'matchCurrentValue' => 'currentValue', 'matchFileNames' => 'packageFile'];

    foreach (self::packageRules() as $rule) {
      foreach (array_filter(array_keys($rule), static fn(int|string $key): bool => str_starts_with((string) $key, 'match')) as $key) {
        if (!isset($matchers[$key])) {
          self::fail(sprintf('RenovateConfigTest does not support the "%s" matcher.', $key));
        }

        $value = $update[$matchers[$key]] ?? '';
        $patterns = array_filter((array) $rule[$key], is_string(...));

        if (array_filter($patterns, static fn(string $pattern): bool => preg_match('/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/', $value) === 1) === []) {
          continue 2;
        }
      }

      $resolved = array_replace($resolved, array_intersect_key($rule, $resolved));
    }

    return $resolved;
  }

  /**
   * Read the template's Renovate configuration.
   *
   * @return array<mixed>
   *   The configuration.
   */
  protected static function config(): array {
    $config = json_decode(File::read(self::rootDir() . '/renovate.json'), TRUE);

    if (!is_array($config)) {
      self::fail('renovate.json does not parse to an object.');
    }

    return $config;
  }

  /**
   * Read the package rules of the template's Renovate configuration.
   *
   * @return list<array<mixed>>
   *   The package rules, in order.
   */
  protected static function packageRules(): array {
    $rules = self::config()['packageRules'] ?? [];

    if (!is_array($rules)) {
      self::fail('The packageRules of renovate.json is not a list.');
    }

    $list = [];

    foreach ($rules as $rule) {
      if (!is_array($rule)) {
        self::fail('A package rule in renovate.json is not an object.');
      }

      $list[] = $rule;
    }

    return $list;
  }

}
