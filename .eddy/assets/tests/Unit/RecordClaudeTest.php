<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Assets\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;

use function DrevOps\Eddy\Assets\Claude\bashrc;
use function DrevOps\Eddy\Assets\Claude\claude_settings;
use function DrevOps\Eddy\Assets\Claude\clear_env;
use function DrevOps\Eddy\Assets\Claude\expect_script;
use function DrevOps\Eddy\Assets\Claude\get_jobs;
use function DrevOps\Eddy\Assets\Claude\memory_files;
use function DrevOps\Eddy\Assets\Claude\parse_args;
use function DrevOps\Eddy\Assets\Claude\project_commands;
use function DrevOps\Eddy\Assets\Claude\read_account;
use function DrevOps\Eddy\Assets\Claude\release_versions;
use function DrevOps\Eddy\Assets\Claude\replacement_patterns;
use function DrevOps\Eddy\Assets\Claude\replacements;

final class RecordClaudeTest extends UnitTestCase {

  public static function setUpBeforeClass(): void {
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::assetsDir() . '/record-claude.php';
    parent::setUpBeforeClass();
  }

  /**
   * @param list<string> $args
   *   The arguments.
   * @param array{jobs: list<string>, from: string|null, render: bool} $expected
   *   The options expected.
   */
  #[DataProvider('dataProviderParseArgs')]
  public function testParseArgs(array $args, array $expected): void {
    $this->assertSame($expected, parse_args($args));
  }

  public static function dataProviderParseArgs(): \Iterator {
    yield 'no arguments' => [[], ['jobs' => ['install', 'update'], 'from' => NULL, 'render' => FALSE]];
    yield 'render' => [['--render'], ['jobs' => ['install', 'update'], 'from' => NULL, 'render' => TRUE]];
    yield 'starting release' => [['--from=5.4.1'], ['jobs' => ['install', 'update'], 'from' => '5.4.1', 'render' => FALSE]];
    yield 'both' => [['--from=5.4.1', '--render'], ['jobs' => ['install', 'update'], 'from' => '5.4.1', 'render' => TRUE]];
    yield 'a job' => [['update'], ['jobs' => ['update'], 'from' => NULL, 'render' => FALSE]];
    yield 'jobs run in their order' => [['update', 'install', 'update'], ['jobs' => ['install', 'update'], 'from' => NULL, 'render' => FALSE]];
  }

  /**
   * @param list<string> $args
   *   The arguments.
   * @param non-empty-string $message
   *   The exception message expected.
   */
  #[DataProvider('dataProviderParseArgsRejects')]
  public function testParseArgsRejects(array $args, string $message): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage($message);

    parse_args($args);
  }

  public static function dataProviderParseArgsRejects(): \Iterator {
    yield 'unknown argument' => [['--keep'], "Unknown argument '--keep'."];
    yield 'not a version' => [['--from=5.4'], "The release '5.4' is not an X.Y.Z version."];
    yield 'empty version' => [['--from='], "The release '' is not an X.Y.Z version."];
  }

  public function testReleaseVersions(): void {
    $releases = [
      ['tag_name' => '5.6.0', 'draft' => TRUE, 'prerelease' => FALSE],
      ['tag_name' => '5.6.0-rc.1', 'draft' => FALSE, 'prerelease' => TRUE],
      ['tag_name' => '5.5.0', 'draft' => FALSE, 'prerelease' => FALSE],
      'not a release',
      ['draft' => FALSE, 'prerelease' => FALSE],
      ['tag_name' => '5.4.1', 'draft' => FALSE, 'prerelease' => FALSE],
      ['tag_name' => '5.4.0', 'draft' => FALSE, 'prerelease' => FALSE],
    ];

    $this->assertSame(['from' => '5.4.1', 'to' => '5.5.0'], release_versions((string) json_encode($releases)));
  }

  #[DataProvider('dataProviderReleaseVersionsRejects')]
  public function testReleaseVersionsRejects(string $json): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Fewer than 2 published releases to update between.');

    release_versions($json);
  }

  public static function dataProviderReleaseVersionsRejects(): \Iterator {
    yield 'not JSON' => ['Not Found'];
    yield 'no releases' => ['[]'];
    yield '1 release' => ['[{"tag_name": "5.5.0", "draft": false, "prerelease": false}]'];
  }

  public function testProjectCommands(): void {
    $this->assertSame([
      "mkdir release 'your_extension'",
      "curl -fsSL -o 'release/install.php' 'https://github.com/drevops/eddy/releases/download/5.4.1/install.php'",
      "curl -fsSL -o 'release/eddy-5.4.1.tar.gz' 'https://github.com/drevops/eddy/releases/download/5.4.1/eddy-5.4.1.tar.gz'",
      "curl -fsSL -o 'release/SHA256SUMS' 'https://github.com/drevops/eddy/releases/download/5.4.1/SHA256SUMS'",
      "curl -fsSL -o 'release/SHA256SUMS.asc' 'https://github.com/drevops/eddy/releases/download/5.4.1/SHA256SUMS.asc'",
      "php '/installer/verify-release.php' release",
      "cp release/install.php 'your_extension'",
      "cd 'your_extension' && env -u EDDY_GITHUB_TOKEN -u GITHUB_TOKEN -u GH_TOKEN INSTALL_NAME='Your Extension' INSTALL_COMMAND_WRAPPER=ahoy INSTALL_GITHUB_REPOSITORY=your-org/your_extension php install.php < /dev/null",
      'git init -q --bare origin.git',
      "cd 'your_extension' && git init -q -b 1.x",
      "cd 'your_extension' && git config user.name 'Your Name' && git config user.email 'you@example.com' && git config commit.gpgsign false",
      "cd 'your_extension' && git add -A && git commit -q -m 'Initial commit.'",
      "cd 'your_extension' && git remote add origin ../origin.git && git push -q -u origin 1.x && git remote set-head origin 1.x",
      "mkdir -p 'your_extension/.claude/skills/update-consumer-eddy' && cp '/skills/SKILL.md' 'your_extension/.claude/skills/update-consumer-eddy/SKILL.md'",
    ], project_commands('5.4.1', '/skills/SKILL.md', '/installer/verify-release.php'));
  }

  public function testClearEnv(): void {
    $names = ['EDDY_GITHUB_TOKEN', 'GITHUB_TOKEN', 'GH_TOKEN', 'INSTALL_NAME'];

    foreach ($names as $name) {
      self::envSet($name, 'value');
    }

    clear_env();

    foreach ($names as $name) {
      $this->assertFalse(getenv($name), sprintf('%s is removed.', $name));
    }
  }

  public function testMemoryFiles(): void {
    $home = self::$sut . '/home';
    $parent = self::$sut . '/projects';
    $workspace = $parent . '/workspace';

    File::dump($home . '/.claude/CLAUDE.md', "# Rules\n\n@~/.claude/voice.md\n@missing.md\n@notes.md\n");
    File::dump($home . '/.claude/voice.md', 'Voice');
    File::dump($home . '/.claude/notes.md', 'Notes');
    File::dump($parent . '/CLAUDE.md', "@AGENTS.md\n@" . $home . "/.claude/voice.md\n");
    File::dump($parent . '/AGENTS.md', 'Agents');
    File::dump($parent . '/CLAUDE.local.md', 'Local');
    File::dump($parent . '/.claude/CLAUDE.md', 'Project');
    File::dump($workspace . '/CLAUDE.md', 'The workspace itself is not above the session.');

    $this->assertSame([
      $home . '/.claude/CLAUDE.md',
      $home . '/.claude/voice.md',
      $home . '/.claude/notes.md',
      $parent . '/CLAUDE.md',
      $parent . '/AGENTS.md',
      $parent . '/CLAUDE.local.md',
      $parent . '/.claude/CLAUDE.md',
    ], memory_files($home, $workspace));
  }

  public function testClaudeSettings(): void {
    $home = self::$sut . '/home';
    File::dump($home . '/.claude/CLAUDE.md', 'Rules');

    $this->assertSame([
      'claudeMdExcludes' => [$home . '/.claude/CLAUDE.md'],
      'autoMemoryEnabled' => FALSE,
      'spinnerTipsEnabled' => FALSE,
    ], claude_settings($home, self::$sut . '/workspace'));
  }

  public function testBashrc(): void {
    $this->assertSame("PS1='$ '\nclaude() { command claude --setting-sources project --settings '/w/settings.json' --model sonnet --permission-mode acceptEdits --allowedTools Bash \"\$@\"; }\n", bashrc('/w/settings.json'));
  }

  #[DataProvider('dataProviderExpectScript')]
  public function testExpectScript(string $name): void {
    $prompt = get_jobs()[$name]['prompt'];
    $script = expect_script('/w/your_extension', '/w/bashrc', $prompt);

    // Tcl reads a brace in the prompt as the end of the typed text.
    $this->assertStringNotContainsString('{', $prompt);
    $this->assertStringNotContainsString('}', $prompt);

    foreach ([
      'cd {/w/your_extension}',
      'spawn -noecho bash --noprofile --rcfile {/w/bashrc} -i',
      'type_text {claude}',
      'type_text {' . $prompt . '}',
      'set chunk "$tail$expect_out(0,string)"',
      'if {[regexp {Esc.{1,8}to.{1,8}cancel} $chunk]} {',
      'set tail [string range $chunk end-63 end]',
      'global deadline',
      'set timeout 120',
      '[string match CLAUDE* $name]',
      '$name in {EDDY_GITHUB_TOKEN GITHUB_TOKEN GH_TOKEN}',
      'set deadline [expr {[clock seconds] + 3600}]',
      'puts stderr "The session ran longer than 3600 seconds."',
      '-re {.+} { check_deadline; exp_continue }',
      '-re {I.{1,8}trust.{1,8}this.{1,8}folder} { settle; send "\x1b\[B"; settle; send "\r" }',
      '-re {accept.{1,8}edits.{1,8}on} {}',
      'send "\x03"',
      'exit 0',
    ] as $line) {
      $this->assertStringContainsString($line, $script);
    }
  }

  public static function dataProviderExpectScript(): \Iterator {
    yield 'install' => ['install'];
    yield 'update' => ['update'];
  }

  public function testJobs(): void {
    $jobs = get_jobs();

    $this->assertSame(['install', 'update'], array_keys($jobs));
    $this->assertSame('/update-consumer-eddy', $jobs['update']['prompt']);
    $this->assertStringContainsString('https://eddy.drevops.com', $jobs['install']['prompt']);
    $this->assertSame(['installed', 'updated'], array_column($jobs, 'check'));
  }

  /**
   * @param array<string, string> $account
   *   The account.
   * @param array<string, string> $expected
   *   The replacements expected, in order.
   */
  #[DataProvider('dataProviderReplacements')]
  public function testReplacements(string $home, string $workspace, array $account, array $expected): void {
    $this->assertSame($expected, replacements($home, $workspace, $account));
  }

  public static function dataProviderReplacements(): \Iterator {
    yield 'workspace in the home' => [
      '/Users/me',
      '/Users/me/www/eddy/.artifacts/tmp/eddy-update-demo',
      ['displayName' => 'Me', 'emailAddress' => 'me@example.org', 'organizationName' => 'Me Inc'],
      [
        '/Users/me/www/eddy/.artifacts/tmp/eddy-update-demo' => '/home/user',
        '~/www/eddy/.artifacts/tmp/eddy-update-demo' => '~',
        '-Users-me-www-eddy--artifacts-tmp-' => '-home-user-',
        'me@example.org' => 'you@example.com',
        '-Users-me' => '-home-user',
        '/Users/me' => '/home/user',
        'Me Inc' => "Your Name's Organization",
        'Me' => 'Your Name',
      ],
    ];
    yield 'workspace outside the home, no account' => [
      '/Users/me',
      '/srv/eddy-update-demo',
      [],
      ['/srv/eddy-update-demo' => '/home/user', '-Users-me' => '-home-user', '/Users/me' => '/home/user', '-srv-' => '-home-user-'],
    ];
    yield 'root home' => [
      '/',
      '/srv/eddy-update-demo',
      ['emailAddress' => 'root@example.org'],
      ['/srv/eddy-update-demo' => '/home/user', 'root@example.org' => 'you@example.com', '-srv-' => '-home-user-'],
    ];
  }

  /**
   * @param array<string, string> $expected
   *   The patterns expected.
   */
  #[DataProvider('dataProviderReplacementPatterns')]
  public function testReplacementPatterns(string $home, array $expected, string $shown, string $expected_shown): void {
    $patterns = replacement_patterns($home, '/Users/me/eddy/.artifacts/tmp/eddy-update-demo');

    $this->assertSame($expected, $patterns);

    foreach ($patterns as $pattern => $replacement) {
      $shown = (string) preg_replace('#' . $pattern . '#u', $replacement, $shown);
    }

    $this->assertSame($expected_shown, $shown);
  }

  public static function dataProviderReplacementPatterns(): \Iterator {
    yield 'banner path' => [
      '/Users/me',
      ['[~/]\S*/eddy\-update\-demo' => '~', '/home/user/eddy/\.artifacts/tmp/\S*…' => '/home/user/…'],
      'cd ~/…/eddy/.artifacts/tmp/eddy-update-demo/your_extension',
      'cd ~/your_extension',
    ];
    yield 'command cut short' => [
      '/Users/me',
      ['[~/]\S*/eddy\-update\-demo' => '~', '/home/user/eddy/\.artifacts/tmp/\S*…' => '/home/user/…'],
      'cd /home/user/eddy/.artifacts/tmp/ed… && git status',
      'cd /home/user/… && git status',
    ];
    yield 'workspace outside the home' => [
      '/home/other',
      ['[~/]\S*/eddy\-update\-demo' => '~', '/Users/me/eddy/\.artifacts/tmp/\S*…' => '/home/user/…'],
      'cd /Users/me/eddy/.artifacts/tmp/eddy-up…',
      'cd /home/user/…',
    ];
  }

  /**
   * @param array<string, string> $expected
   *   The account expected.
   */
  #[DataProvider('dataProviderReadAccount')]
  public function testReadAccount(?string $config, array $expected): void {
    $home = self::$sut . '/home';

    if ($config !== NULL) {
      File::dump($home . '/.claude.json', $config);
    }

    $this->assertSame($expected, read_account($home));
  }

  public static function dataProviderReadAccount(): \Iterator {
    yield 'account' => [
      '{"oauthAccount": {"accountUuid": "1", "displayName": "Me", "emailAddress": "me@example.org", "organizationName": ""}}',
      ['displayName' => 'Me', 'emailAddress' => 'me@example.org'],
    ];
    yield 'no account' => ['{"numStartups": 1}', []];
    yield 'not JSON' => ['{', []];
    yield 'no file' => [NULL, []];
  }

}
