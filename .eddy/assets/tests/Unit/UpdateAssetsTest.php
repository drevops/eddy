<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Assets\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use PHPUnit\Framework\Attributes\Group;

use function DrevOps\Eddy\Assets\arrival_at;
use function DrevOps\Eddy\Assets\canonicalize_cast;
use function DrevOps\Eddy\Assets\create_expect_script;
use function DrevOps\Eddy\Assets\get_jobs;
use function DrevOps\Eddy\Assets\install_steps;
use function DrevOps\Eddy\Assets\is_spinner_tick;
use function DrevOps\Eddy\Assets\join_lines;
use function DrevOps\Eddy\Assets\parse_args;
use function DrevOps\Eddy\Assets\path_replacements;
use function DrevOps\Eddy\Assets\read_cast;
use function DrevOps\Eddy\Assets\release_download;
use function DrevOps\Eddy\Assets\remove_dir;
use function DrevOps\Eddy\Assets\resolve_jobs;
use function DrevOps\Eddy\Assets\sanitize_output;
use function DrevOps\Eddy\Assets\session_tail;
use function DrevOps\Eddy\Assets\split_lines;
use function DrevOps\Eddy\Assets\split_redraws;
use function DrevOps\Eddy\Assets\tooling_composer_config;
use function DrevOps\Eddy\Assets\tooling_version;

// The sniff reads the 'const' keyword as a global class name.
// phpcs:disable Drupal.Classes.UseGlobalClass.RedundantUseStatement
use const DrevOps\Eddy\Assets\END_PAUSE;
use const DrevOps\Eddy\Assets\FRAME_DELAY;
use const DrevOps\Eddy\Assets\STEP_DELAY;

final class UpdateAssetsTest extends UnitTestCase {

  protected ?string $originalHome = NULL;

  public static function setUpBeforeClass(): void {
    self::envSet('SCRIPT_RUN_SKIP', '1');
    require_once self::assetsDir() . '/update-assets.php';
    parent::setUpBeforeClass();
  }

  protected function setUp(): void {
    parent::setUp();
    $home = getenv('HOME');
    $this->originalHome = $home === FALSE ? NULL : $home;
  }

  protected function tearDown(): void {
    putenv($this->originalHome === NULL ? 'HOME' : 'HOME=' . $this->originalHome);
    parent::tearDown();
  }

  /**
   * @param list<array{0: float|int, 1: string, 2: string}> $first
   *   Events of the first recording.
   * @param list<array{0: float|int, 1: string, 2: string}> $second
   *   Events of the second recording of the same session.
   */
  #[DataProvider('dataProviderCanonicalizeCastIsReproducible')]
  public function testCanonicalizeCastIsReproducible(string $command, string $frames, array $first, array $second): void {
    $this->assertSame(canonicalize_cast(self::cast($first), $command, $frames), canonicalize_cast(self::cast($second), $command, $frames));
  }

  public static function dataProviderCanonicalizeCastIsReproducible(): \Iterator {
    yield 'lines, chunking and timing differ' => [
      'ahoy lint',
      'lines',
      [
        [0.5, 'o', "\e[?2004h$ "],
        [2.0, 'o', 'ahoy lint'],
        [1.0, 'o', "\r\r\n\e[?2004l\r"],
        [0.3, 'o', "Running PHPCS\r\r\n.."],
        [0.2, 'o', ". 3 / 3 (100%)\r\r\nTime: 230ms; Memory: 18MB\r\r\n"],
        [0.4, 'o', "\e[?2004h$ "],
        [0.003, 'x', '0'],
      ],
      [
        [0.4, 'o', "\e[?2004h"],
        [0.01, 'o', '$ '],
        [3.5, 'o', 'ahoy'],
        [0.001, 'o', " lint\r\r\n"],
        [1.2, 'o', "\e[?2004l\rRunning PHPCS\r\r\n"],
        [5.0, 'o', '.'],
        [0.9, 'o', '.'],
        [0.9, 'o', ". 3 / 3 (100%)\r\r\n"],
        [0.1, 'o', "Time: 916ms; Memory: 18MB\r\r\n\e[?2004h$ "],
        [0.003, 'x', '0'],
      ],
    ];

    yield 'redraws, chunking and timing differ within the same steps' => [
      'php install.php',
      'redraws',
      [
        [0.5, 'o', "\e[?2004h$ "],
        [2.2, 'o', 'php install.php'],
        [1.0, 'o', "\r\r\n\e[?2004l\r"],
        [0.1, 'o', "Name\r\r\n> _\r\r\n"],
        [2.4, 'o', "\e[2A\r\e[JName\r\r\n> a\r\r\n\e[2A\r\e[JName\r\r\n> ab\r\r\n"],
        [1.0, 'o', "\e[2A\r\e[JName: ab\r\r\n"],
        [1.3, 'o', "\e[?2004h$ "],
      ],
      [
        [0.6, 'o', "\e[?2004h$ php"],
        [0.001, 'o', ' install.php'],
        [1.1, 'o', "\r\r\n"],
        [0.001, 'o', "\e[?2004l\rName\r\r\n"],
        [0.3, 'o', "> _\r\r\n"],
        [2.0, 'o', "\e[2A\r\e[JName\r\r\n> a"],
        [0.01, 'o', "\r\r\n\e[2A\r\e[JName\r\r\n> ab\r\r\n"],
        [3.0, 'o', "\e[2A\r\e[JName: ab\r\r\n\e[?2004h$ "],
      ],
    ];
  }

  #[DataProvider('dataProviderCanonicalizeCastIsReproducibleForRecordings')]
  public function testCanonicalizeCastIsReproducibleForRecordings(string $name): void {
    $job = get_jobs()[$name];
    $canonical = [];

    // The fixtures are 2 real recordings of each session, made by back-to-back
    // regenerations in workspaces with different names.
    foreach (['first' => '111111111111', 'second' => '222222222222'] as $run => $id) {
      $workspace_dir = '/var/folders/aa/T/eddy-assets-' . $id;
      $replacements = [
        $workspace_dir => '/home/user/project',
        '/private' . $workspace_dir => '/home/user/project',
        '/Users/maintainer' => '/home/user',
      ];

      $content = File::read(self::fixturesDir() . '/' . $run . '/' . $name . '.cast');
      $canonical[$run] = canonicalize_cast($content, $job['command'], $job['frames'], $replacements);
    }

    $this->assertSame($canonical['first'], $canonical['second']);
    $this->assertStringNotContainsString('eddy-assets-', $canonical['first']);
    $this->assertStringNotContainsString('/Users/maintainer', $canonical['first']);
  }

  public static function dataProviderCanonicalizeCastIsReproducibleForRecordings(): \Iterator {
    yield 'install' => ['install'];
    yield 'build' => ['build'];
    yield 'lint' => ['lint'];
    yield 'test' => ['test'];
  }

  /**
   * @param list<array{0: float|int, 1: string, 2: string}> $events
   *   Events of the recording.
   * @param list<array{0: string, 1: string}> $expected
   *   Frames of the canonical recording: the delay before the frame ('start',
   *   'step', 'frame' or 'end') and its output.
   */
  #[DataProvider('dataProviderCanonicalizeCast')]
  public function testCanonicalizeCast(string $command, string $frames, array $events, array $expected): void {
    $delays = ['start' => 0.0, 'step' => STEP_DELAY, 'frame' => FRAME_DELAY, 'end' => END_PAUSE];
    $expected_events = array_map(static fn(array $frame): array => [$delays[$frame[0]], 'o', $frame[1]], $expected);

    $this->assertSame(self::canonical($expected_events), canonicalize_cast(self::cast($events), $command, $frames));
  }

  public static function dataProviderCanonicalizeCast(): \Iterator {
    yield 'lines' => [
      'ls',
      'lines',
      [
        [0.5, 'o', '$ '],
        [2.0, 'o', 'ls'],
        [1.0, 'o', "\r\nfirst\r\nsecond\r\n"],
        [3.0, 'o', "third\r\n$ "],
      ],
      [
        ['start', '$ '],
        ['step', 'l'],
        ['frame', 's'],
        ['step', "\r\n"],
        ['frame', "first\r\n"],
        ['frame', "second\r\n"],
        ['frame', "third\r\n"],
        ['frame', '$ '],
        ['end', ' '],
      ],
    ];

    yield 'redraws, a burst continues the step and a gap starts the next' => [
      'ls',
      'redraws',
      [
        [0.5, 'o', '$ '],
        [2.0, 'o', 'ls'],
        [1.0, 'o', "\r\nA\r\n"],
        [2.0, 'o', "\e[1AB\r\n"],
        [0.2, 'o', "\e[1AC\r\n"],
        [0.4, 'o', "\e[1AD\r\n"],
        [0.6, 'o', "\e[1AE\r\n$ "],
      ],
      [
        ['start', '$ '],
        ['step', 'l'],
        ['frame', 's'],
        ['step', "\r\nA\r\n"],
        ['step', "\e[1AB\r\n"],
        ['frame', "\e[1AC\r\n"],
        ['frame', "\e[1AD\r\n"],
        ['step', "\e[1AE\r\n$ "],
        ['end', ' '],
      ],
    ];

    yield 'redraws, spinner ticks are dropped and still continue the step' => [
      'ls',
      'redraws',
      [
        [0.5, 'o', '$ '],
        [2.0, 'o', 'ls'],
        [1.0, 'o', "\r\n◒  Step\r\r\n"],
        [0.4, 'o', "\e[1A\r◐  Step\r\r\n"],
        [0.4, 'o', "\e[1A\r◓  Step\r\r\n"],
        [0.4, 'o', "\e[1A\r◑  Step\r\r\n"],
        [0.4, 'o', "\e[1A\r◆  Step\r\r\n$ "],
      ],
      [
        ['start', '$ '],
        ['step', 'l'],
        ['frame', 's'],
        ['step', "\r\n◒  Step\r\r\n"],
        ['frame', "\e[1A\r◆  Step\r\r\n$ "],
        ['end', ' '],
      ],
    ];

    yield 'redraws, events that draw nothing still take time' => [
      'ls',
      'redraws',
      [
        [0.5, 'o', '$ '],
        [2.0, 'o', 'ls'],
        [1.0, 'o', "\r\nA\r\n"],
        [0.3, 'r', '80x24'],
        [0.3, 'o', "\e[1AB\r\n"],
      ],
      [
        ['start', '$ '],
        ['step', 'l'],
        ['frame', 's'],
        ['step', "\r\nA\r\n"],
        ['step', "\e[1AB\r\n"],
        ['end', ' '],
      ],
    ];

    yield 'output before the prompt stays in the first frame' => [
      'ls',
      'lines',
      [
        [0.5, 'o', "Banner\r\n$ "],
        [2.0, 'o', 'ls'],
        [1.0, 'o', "\r\n$ "],
      ],
      [
        ['start', "Banner\r\n$ "],
        ['step', 'l'],
        ['frame', 's'],
        ['step', "\r\n"],
        ['frame', '$ '],
        ['end', ' '],
      ],
    ];

    yield 'volatile values are masked' => [
      'ls',
      'lines',
      [
        [0.5, 'o', '$ '],
        [2.0, 'o', 'ls'],
        [1.0, 'o', "\r\nTime: 916ms; Memory: 18MB\r\n"],
      ],
      [
        ['start', '$ '],
        ['step', 'l'],
        ['frame', 's'],
        ['step', "\r\n"],
        ['frame', "Time: 230ms; Memory: 18MB\r\n"],
        ['end', ' '],
      ],
    ];
  }

  public function testCanonicalizeCastReplacesPathsSplitAcrossEvents(): void {
    $events = [
      [0.5, 'o', '$ '],
      [2.0, 'o', 'ls'],
      [1.0, 'o', "\r\nDirectory : /var/fold"],
      [0.1, 'o', "ers/ws/build/web\r\n"],
    ];

    $canonical = canonicalize_cast(self::cast($events), 'ls', 'lines', ['/var/folders/ws' => '/home/user/project']);

    $this->assertStringContainsString('Directory : /home/user/project/build/web', $canonical);
    $this->assertStringNotContainsString('/var/folders', $canonical);
  }

  /**
   * @param class-string<\Throwable> $exception
   *   The expected exception class.
   */
  #[DataProvider('dataProviderCanonicalizeCastRejectsRecording')]
  public function testCanonicalizeCastRejectsRecording(string $cast, string $command, string $frames, string $exception, string $message): void {
    $this->expectException($exception);
    $this->expectExceptionMessage($message);

    canonicalize_cast($cast, $command, $frames);
  }

  public static function dataProviderCanonicalizeCastRejectsRecording(): \Iterator {
    $events = [[0.5, 'o', '$ '], [2.0, 'o', 'ls'], [1.0, 'o', "\r\n"]];

    yield 'asciicast v2' => [
      '{"version":2,"width":80,"height":24}' . "\n" . '[0.5,"o","$ ls\r\n"]' . "\n",
      'ls',
      'lines',
      \RuntimeException::class,
      'The recording is not in asciicast v3 format.',
    ];
    yield 'header without terminal size' => [
      '{"version":3}' . "\n" . '[0.5,"o","$ ls\r\n"]' . "\n",
      'ls',
      'lines',
      \RuntimeException::class,
      'The recording is not in asciicast v3 format.',
    ];
    yield 'empty recording' => [
      '',
      'ls',
      'lines',
      \RuntimeException::class,
      'The recording is not in asciicast v3 format.',
    ];
    yield 'no prompt' => [
      self::cast([[0.5, 'o', 'ls'], [1.0, 'o', "\r\n"]]),
      'ls',
      'lines',
      \RuntimeException::class,
      "The recording does not open with the prompt and the typed command 'ls'.",
    ];
    yield 'another command typed' => [
      self::cast($events),
      'pwd',
      'lines',
      \RuntimeException::class,
      "The recording does not open with the prompt and the typed command 'pwd'.",
    ];
    yield 'unknown frame mode' => [
      self::cast($events),
      'ls',
      'words',
      \InvalidArgumentException::class,
      "Unknown frame mode 'words'.",
    ];
  }

  /**
   * @param array{header: array<mixed>, stream: string, arrivals: array<int, float>} $expected
   *   The decoded header, the joined output and the arrival times.
   */
  #[DataProvider('dataProviderReadCast')]
  public function testReadCast(string $content, array $expected): void {
    $this->assertSame($expected, read_cast($content));
  }

  public static function dataProviderReadCast(): \Iterator {
    yield 'events' => [
      implode("\n", [
        '{"version":3,"term":{"cols":80,"rows":24}}',
        '[0.5, "o", "ab"]',
        'not json',
        '[0.25, "i", "x"]',
        '[0.25, "o", 5]',
        '[0.25, "o", "cd"]',
        '[0.5, "o"]',
        '["late", "o", "ef"]',
        '[1.0, "x", "0"]',
        '',
      ]),
      [
        'header' => ['version' => 3, 'term' => ['cols' => 80, 'rows' => 24]],
        'stream' => 'abcd',
        'arrivals' => [0 => 0.5, 2 => 1.0],
      ],
    ];
    yield 'empty' => ['', ['header' => [], 'stream' => '', 'arrivals' => []]];
  }

  /**
   * @param array<int, float> $arrivals
   *   Arrival times keyed by stream offset.
   */
  #[DataProvider('dataProviderArrivalAt')]
  public function testArrivalAt(array $arrivals, int $offset, float $expected): void {
    $this->assertSame($expected, arrival_at($arrivals, $offset));
  }

  public static function dataProviderArrivalAt(): \Iterator {
    $arrivals = [0 => 0.5, 4 => 1.5, 10 => 3.0];

    yield 'no arrivals' => [[], 5, 0.0];
    yield 'start of the first chunk' => [$arrivals, 0, 0.5];
    yield 'inside the first chunk' => [$arrivals, 3, 0.5];
    yield 'start of a later chunk' => [$arrivals, 4, 1.5];
    yield 'inside a later chunk' => [$arrivals, 9, 1.5];
    yield 'past the last chunk' => [$arrivals, 50, 3.0];
  }

  /**
   * @param list<string> $expected
   *   The expected frames.
   */
  #[DataProvider('dataProviderSplitLines')]
  public function testSplitLines(string $data, array $expected): void {
    $this->assertSame($expected, split_lines($data));
  }

  public static function dataProviderSplitLines(): \Iterator {
    yield 'empty' => ['', []];
    yield 'no line break' => ['$ ', ['$ ']];
    yield 'line breaks kept' => ["a\r\nb\n", ["a\r\n", "b\n"]];
    yield 'text after the last line break' => ["a\nb", ["a\n", 'b']];
    yield 'blank lines' => ["\n\n", ["\n", "\n"]];
    yield 'redraw within a line' => ["0/10\e[1G\e[2K10/10\n", ["0/10\e[1G\e[2K10/10\n"]];
  }

  /**
   * @param list<string> $expected
   *   The expected frames.
   */
  #[DataProvider('dataProviderSplitRedraws')]
  public function testSplitRedraws(string $data, array $expected): void {
    $this->assertSame($expected, split_redraws($data));
  }

  public static function dataProviderSplitRedraws(): \Iterator {
    yield 'empty' => ['', []];
    yield 'no redraw' => ["a\nb\n", ["a\nb\n"]];
    yield 'redraws' => ["a\n\e[1Ab\n\e[12Ac\n", ["a\n", "\e[1Ab\n", "\e[12Ac\n"]];
    yield 'starts with a redraw' => ["\e[2Aa\n", ["\e[2Aa\n"]];
    yield 'other sequences' => ["\e[1G\e[2Ka\e[?25h\n", ["\e[1G\e[2Ka\e[?25h\n"]];
  }

  #[DataProvider('dataProviderIsSpinnerTick')]
  public function testIsSpinnerTick(string $part, bool $expected): void {
    $this->assertSame($expected, is_spinner_tick($part));
  }

  public static function dataProviderIsSpinnerTick(): \Iterator {
    yield 'colored tick' => ["\e[1A\r\e[36m◐\e[0m  Renaming the template\r\r\n", TRUE];
    yield 'plain tick' => ["\e[1A\r◓  Renaming the template\r\r\n", TRUE];
    yield 'every glyph' => ["\e[1A\r\e[36m◑\e[0m  Step\r\r\n", TRUE];
    yield 'last glyph' => ["\e[1A\r\e[36m◒\e[0m  Step\r\r\n", TRUE];
    yield 'completed step' => ["\e[1A\r\e[J\e[36m◆\e[0m  Renaming the template\r\r\n\e[90m│\e[0m  \e[32m✓ Named\e[0m\r\r\n", FALSE];
    yield 'tick followed by more output' => ["\e[1A\r\e[36m◐\e[0m  Step\r\r\nmore\r\r\n", FALSE];
    yield 'redraw of more than 1 line' => ["\e[2A\r\e[36m◐\e[0m  Step\r\r\n", FALSE];
    yield 'other glyph' => ["\e[1A\r\e[36m◆\e[0m  Step\r\r\n", FALSE];
  }

  /**
   * @param array<string, string> $replacements
   *   Literal replacements keyed by the text to replace.
   */
  #[DataProvider('dataProviderSanitizeOutput')]
  public function testSanitizeOutput(string $text, array $replacements, string $expected): void {
    $this->assertSame($expected, sanitize_output($text, $replacements));
  }

  public static function dataProviderSanitizeOutput(): \Iterator {
    $paths = [
      '/var/folders/ws' => '/home/user/project',
      '/private/var/folders/ws' => '/home/user/project',
      '/Users/someone' => '/home/user',
    ];

    yield 'workspace path' => ['Directory : /var/folders/ws/build/web', $paths, 'Directory : /home/user/project/build/web'];
    yield 'resolved workspace path' => ['Note: Using configuration file /private/var/folders/ws/build/phpstan.neon.', $paths, 'Note: Using configuration file /home/user/project/build/phpstan.neon.'];
    yield 'home path' => ['Cache: /Users/someone/.cache', $paths, 'Cache: /home/user/.cache'];
    yield 'PHPUnit time' => ['Time: 00:15.641, Memory: 22.00 MB', [], 'Time: 00:14.625, Memory: 22.00 MB'];
    yield 'PHPCS time' => ['Time: 346ms; Memory: 18MB', [], 'Time: 230ms; Memory: 18MB'];
    yield 'coverage report time' => ['Generating code coverage report in HTML format ... done [00:00.020]', [], 'Generating code coverage report in HTML format ... done [00:00.010]'];
    yield 'Jest test duration' => ['✓ should format a date into a load time string (21 ms)', [], '✓ should format a date into a load time string (10 ms)'];
    yield 'Jest run time' => ["\e[1mTime:\e[22m        0.782 s", [], "\e[1mTime:\e[22m        0.705 s"];
    yield 'Jest run time with an estimate' => ['Time:        1.2 s, estimated 2 s', [], 'Time:        0.705 s'];
    yield 'browser output' => [
      'http://localhost:8000/sites/simpletest/browser_output/Drupal_Tests_your_extension_Functional_YourExtensionFunctionalTest-12-78200526.html',
      [],
      'http://localhost:8000/sites/simpletest/browser_output/Drupal_Tests_your_extension_Functional_YourExtensionFunctionalTest-12-58204617.html',
    ];
    yield 'one-time login link' => [
      'One-time login link: http://0.0.0.0:8000/user/reset/1/1791274419/FHd4oUDA15X1bmUc2BlGjFC3a4fCmclR0nusHML4Bwo/login',
      [],
      'One-time login link: http://0.0.0.0:8000/user/reset/1/1790000000/Aq3VnR8sKe1LwZp6Hc0YtJ5uMg9Xb2DfNo7Ti4WkQrE/login',
    ];
    yield 'webserver port on all interfaces' => ['URL       : http://0.0.0.0:8013', [], 'URL       : http://0.0.0.0:8000'];
    yield 'webserver port on localhost' => ['http://localhost:8099/sites/simpletest', [], 'http://localhost:8000/sites/simpletest'];
    yield 'webserver port on the loopback address' => ['http://127.0.0.1:8042/', [], 'http://127.0.0.1:8000/'];
    yield 'port outside the webserver range' => ['http://localhost:4444/wd/hub', [], 'http://localhost:4444/wd/hub'];
    yield 'versions' => ['PHPUnit 11.5.57 by Sebastian Bergmann and contributors.', [], 'PHPUnit 11.5.57 by Sebastian Bergmann and contributors.'];
    yield 'memory' => ['Memory: 22.00 MB', [], 'Memory: 22.00 MB'];
  }

  /**
   * @param array<string, string> $expected
   *   The expected replacements, keyed by the text to replace.
   */
  #[DataProvider('dataProviderPathReplacements')]
  public function testPathReplacements(string|false $home, array $expected): void {
    $workspace_dir = self::$sut . '/workspace';
    File::mkdir($workspace_dir, 0755);
    putenv($home === FALSE ? 'HOME' : 'HOME=' . $home);

    $replacements = path_replacements($workspace_dir);

    $this->assertSame('/home/user/project', $replacements[$workspace_dir] ?? NULL);
    $this->assertSame('/home/user/project', $replacements[self::locationsRealpath($workspace_dir)] ?? NULL);

    foreach ($expected as $search => $replace) {
      $this->assertSame($replace, $replacements[$search] ?? NULL);
    }

    $this->assertCount(count(array_unique([$workspace_dir, self::locationsRealpath($workspace_dir)])) + count($expected), $replacements);
  }

  public static function dataProviderPathReplacements(): \Iterator {
    yield 'home' => ['/Users/someone', ['/Users/someone' => '/home/user']];
    yield 'home is the root' => ['/', []];
    yield 'home is empty' => ['', []];
    yield 'home is not set' => [FALSE, []];
  }

  /**
   * @param list<string> $only
   *   The requested asset names.
   * @param list<string> $run
   *   The expected jobs to run.
   * @param list<string> $render
   *   The expected jobs to render.
   */
  #[DataProvider('dataProviderResolveJobs')]
  public function testResolveJobs(array $only, array $run, array $render): void {
    $this->assertSame(['run' => $run, 'render' => $render], resolve_jobs(['install', 'build', 'lint', 'test'], $only));
  }

  public static function dataProviderResolveJobs(): \Iterator {
    $all = ['install', 'build', 'lint', 'test'];

    yield 'all' => [[], $all, $all];
    yield 'first' => [['install'], ['install'], ['install']];
    yield 'second' => [['build'], ['install', 'build'], ['build']];
    yield 'third' => [['lint'], ['install', 'build', 'lint'], ['lint']];
    yield 'last' => [['test'], $all, ['test']];
    yield 'several, out of order' => [['test', 'install'], $all, ['install', 'test']];
    yield 'repeated' => [['lint', 'lint'], ['install', 'build', 'lint'], ['lint']];
  }

  /**
   * @param list<string> $only
   *   The requested asset names.
   */
  #[DataProvider('dataProviderResolveJobsRejectsUnknownName')]
  public function testResolveJobsRejectsUnknownName(array $only, string $message): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage($message);

    resolve_jobs(['install', 'build', 'lint', 'test'], $only);
  }

  public static function dataProviderResolveJobsRejectsUnknownName(): \Iterator {
    yield 'unknown' => [['docs'], 'Unknown asset(s): docs'];
    yield 'option' => [['--record', 'install'], 'Unknown asset(s): --record'];
    yield 'several unknown' => [['install', 'docs', 'logo'], 'Unknown asset(s): docs, logo'];
  }

  public function testJobsRunInWorkspaceOrder(): void {
    $this->assertSame(['install', 'build', 'lint', 'test'], array_keys(get_jobs()));
  }

  /**
   * @param list<string> $present
   *   Lines the expect script must contain.
   * @param list<string> $absent
   *   Lines the expect script must not contain.
   */
  #[DataProvider('dataProviderCreateExpectScript')]
  #[Group('posix')]
  public function testCreateExpectScript(string $name, array $present, array $absent): void {
    $path = self::$sut . '/' . $name . '.exp';
    $workspace_dir = self::$sut . '/work space';
    $job = get_jobs()[$name];
    $run_dir = isset($job['dir']) ? $workspace_dir . '/' . $job['dir'] : $workspace_dir;

    create_expect_script($path, $workspace_dir, $job);

    $this->assertFileExists($path);
    $this->assertTrue(is_executable($path));

    $content = File::read($path);

    $common = [
      '#!/usr/bin/env expect',
      'log_user 1',
      'cd {' . $run_dir . '}',
      'set env(PS1) {$ }',
      'set env(TERM) xterm-256color',
      'set env(BASH_SILENCE_DEPRECATION_WARNING) 1',
      'spawn -noecho bash --norc --noprofile',
      'fconfigure $spawn_id -encoding binary',
      'fconfigure $user_spawn_id -encoding binary',
      'expect "\$ "',
      'send "\r"',
      'log_user 0',
      'send "exit\r"',
      'exit [lindex [wait] 3]',
    ];

    foreach (array_merge($common, $present) as $line) {
      $this->assertStringContainsString($line . "\n", $content);
    }

    foreach (array_merge(['send -h', 'send_human'], $absent) as $line) {
      $this->assertStringNotContainsString($line, $content);
    }
  }

  public static function dataProviderCreateExpectScript(): \Iterator {
    yield 'install' => [
      'install',
      ['set timeout 120', 'type_text {curl -fsSL https://eddy.drevops.com/install > install.php && php install.php}', 'expect "Extension name"', 'type_text "Your Extension"', 'expect "Proceed"', 'press "y"', 'unset -nocomplain env(GITHUB_TOKEN)', 'unset -nocomplain env(GH_TOKEN)', '/work space/vendor/.eddy-assets/bin} $env(PATH)] :]'],
      ['set env(CI)', 'set env(WEBSERVER_HOST)'],
    ];
    yield 'build' => [
      'build',
      ['set timeout 600', 'type_text {ahoy build}', 'set env(WEBSERVER_HOST) {127.0.0.1}'],
      ['set env(CI)', 'set env(PATH)', 'env(GITHUB_TOKEN)', 'expect "Extension name"'],
    ];
    yield 'lint' => [
      'lint',
      ['set timeout 600', 'type_text {ahoy lint}', 'set env(CI) {true}', 'set env(FORCE_COLOR) {1}'],
      ['set env(WEBSERVER_HOST)', 'expect "Extension name"'],
    ];
    yield 'test' => [
      'test',
      ['set timeout 600', 'type_text {ahoy test}', 'set env(CI) {true}', 'set env(FORCE_COLOR) {1}'],
      ['set env(WEBSERVER_HOST)', 'expect "Extension name"'],
    ];
  }

  #[Group('posix')]
  public function testCreateExpectScriptQuotesWorkspacePath(): void {
    $path = self::$sut . '/install.exp';

    create_expect_script($path, '/work [exit] $HOME', get_jobs()['install']);

    $this->assertStringContainsString('set env(PATH) [join [list {/work [exit] $HOME/vendor/.eddy-assets/bin} $env(PATH)] :]' . "\n", File::read($path));
  }

  /**
   * The wrapper is taken from the end of the download command, so the test
   * downloads nothing.
   */
  #[Group('posix')]
  public function testReleaseDownloadCurlPrintsInstaller(): void {
    $workspace_dir = self::$sut . '/work $(exit 1) "quoted"';
    File::dump($workspace_dir . '/vendor/.eddy-assets/release/install.php', "<?php\n");
    File::mkdir($workspace_dir . '/vendor/.eddy-assets/bin');
    $command = release_download();
    $wrapper = substr($command, (int) strpos($command, "printf '%s\\n' '#!/bin/sh'"));

    $write = Process::fromShellCommandline($wrapper, $workspace_dir);
    $write->mustRun();
    $curl = new Process([$workspace_dir . '/vendor/.eddy-assets/bin/curl', '-fsSL', 'https://eddy.drevops.com/install'], self::$sut);
    $curl->mustRun();

    $this->assertSame("<?php\n", $curl->getOutput());
  }

  public function testInstallStepsAnswerEveryInstallPrompt(): void {
    $dir = self::$tmp . '/prompts';
    File::dump($dir . '/your_extension.info.yml', "name: Your Extension\n");

    // 'update-assets.php' runs the build of the installer too.
    $installer = dirname(self::assetsDir()) . '/installer/build/install.php';
    $this->assertFileExists($installer, 'Build the installer with "composer --working-dir=.eddy/tests build-installer".');
    File::copy($installer, $dir . '/install.php');

    // The answer to "Proceed" cancels the installation after the last prompt.
    // The recording has a token, and its repository exists, so the creation
    // questions don't show. They don't show for an unreachable API either.
    $process = new Process([PHP_BINARY, 'install.php'], $dir, [
      'EDDY_GITHUB_TOKEN' => 'demo',
      'INSTALL_GITHUB' => 'true',
      'INSTALL_GITHUB_REPOSITORY' => 'your-org/your_extension',
      'INSTALL_GITHUB_API_URL' => 'http://127.0.0.1:1',
      'INSTALL_PROCEED' => 'false',
    ]);
    $process->run();

    $output = (string) preg_replace('/\e\[[0-9;]*m/', '', $process->getOutput() . $process->getErrorOutput());
    preg_match_all('/^\W*(\w.*) \(\d+(?:\.\d+)?\)\s*$/mu', $output, $matches);
    preg_match_all('/^expect "([^"]+)"$/m', install_steps(), $patterns);
    $labels = $matches[1];

    $this->assertNotSame([], $labels);
    $this->assertCount(count($labels), $patterns[1], 'Every install prompt has 1 expect statement, in order.');

    foreach ($labels as $index => $label) {
      $this->assertStringStartsWith($patterns[1][$index], $label);
    }
  }

  /**
   * @param list<string> $args
   *   The command line arguments.
   * @param array{only: list<string>, version: string|null}|null $expected
   *   The parsed arguments, or NULL when they are refused.
   */
  #[DataProvider('dataProviderParseArgs')]
  public function testParseArgs(array $args, ?array $expected, string $expected_message = ''): void {
    if ($expected === NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage($expected_message);
    }

    $this->assertSame($expected, parse_args($args));
  }

  public static function dataProviderParseArgs(): \Iterator {
    yield 'none' => [[], ['only' => [], 'version' => NULL]];
    yield 'names' => [['install', 'lint'], ['only' => ['install', 'lint'], 'version' => NULL]];
    yield 'name and version' => [['install', '--version=5.8.0'], ['only' => ['install'], 'version' => '5.8.0']];
    yield 'version with a suffix' => [['--version=5.8.0-rc.1'], ['only' => [], 'version' => '5.8.0-rc.1']];
    yield 'empty version' => [['--version='], NULL, "'' is not a version"];
    yield 'v prefix' => [['--version=v5.8.0'], NULL, "'v5.8.0' is not a version"];
    yield 'path in the version' => [['--version=5.8.0-/../x'], NULL, 'is not a version'];
    yield 'unknown option' => [['--release=5.8.0'], NULL, 'Unknown option: --release=5.8.0'];
  }

  #[DataProvider('dataProviderReleaseStub')]
  public function testReleaseStub(string $url, string $expected): void {
    $file = self::$sut . '/eddy-5.8.0.tar.gz';
    File::dump($file, str_repeat('archive', 2000));
    // PHP skips 'auto_prepend_file' for the code of '-r'.
    File::dump(self::$sut . '/read.php', '<?php echo md5((string) @file_get_contents($argv[1]));');

    $process = new Process([
      PHP_BINARY,
      '-d',
      'auto_prepend_file=' . self::assetsDir() . '/release-stub.php',
      'read.php',
      $url,
    ], self::$sut, ['RELEASE_STUB_URL' => 'https://example.com/eddy-5.8.0.tar.gz', 'RELEASE_STUB_FILE' => $file]);
    $process->mustRun();

    $this->assertSame(md5($expected), $process->getOutput());
  }

  public static function dataProviderReleaseStub(): \Iterator {
    yield 'the archive of the release' => ['https://example.com/eddy-5.8.0.tar.gz', str_repeat('archive', 2000)];
    yield 'another URL' => ['https://example.com/other.tar.gz', ''];
  }

  public function testSessionTail(): void {
    $lines = [];

    for ($i = 1; $i <= 12; $i++) {
      $lines[] = sprintf("\e[32mline %d\e[0m\r\n", $i);
    }

    $events = [
      [0.1, 'o', "\e]0;title\x07" . implode('', array_slice($lines, 0, 6))],
      [0.1, 'o', implode('', array_slice($lines, 6)) . "\r\n\rlast\e[K"],
    ];

    $this->assertSame(implode("\n", ['line 11', 'line 12', 'last']), session_tail(self::cast($events), 3));
    $this->assertSame('', session_tail(''));
  }

  /**
   * @param list<string> $lines
   *   The lines to join.
   */
  #[DataProvider('dataProviderJoinLines')]
  public function testJoinLines(array $lines, string $expected): void {
    $this->assertSame($expected, join_lines(...$lines));
  }

  public static function dataProviderJoinLines(): \Iterator {
    yield 'none' => [[], ''];
    yield 'one' => [['a'], 'a'];
    yield 'several' => [['a', 'b'], 'a' . "\n" . 'b'];
    yield 'empty lines skipped' => [['', 'a', '', 'b', ''], 'a' . "\n" . 'b'];
    yield 'only empty lines' => [['', ''], ''];
    yield 'zero kept' => [['0', 'a'], '0' . "\n" . 'a'];
  }

  #[DataProvider('dataProviderRemoveDir')]
  public function testRemoveDir(bool $exists): void {
    $directory = self::$sut . '/workspace';

    if ($exists) {
      File::dump($directory . '/build/web/sites/default/settings.php', '<?php');
      chmod($directory . '/build/web/sites/default', 0555);
    }

    remove_dir($directory);

    $this->assertDirectoryDoesNotExist($directory);
  }

  public static function dataProviderRemoveDir(): \Iterator {
    yield 'read-only directory' => [TRUE];
    yield 'missing directory' => [FALSE];
  }

  #[DataProvider('dataProviderToolingVersion')]
  public function testToolingVersion(string $constraint, ?string $expected): void {
    if ($expected === NULL) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage('Unable to read a tooling version');
    }

    $this->assertSame($expected, tooling_version($constraint));
  }

  public static function dataProviderToolingVersion(): \Iterator {
    yield 'tilde' => ["~1.4.0\n", '1.4.0'];
    yield 'caret' => ['^2.0.1', '2.0.1'];
    yield 'exact' => ['1.10.3', '1.10.3'];
    yield 'v prefix' => ['~v1.4.0', '1.4.0'];
    yield 'surrounding whitespace' => ["  ~1.4.0  \n", '1.4.0'];
    yield 'empty' => ['', NULL];
    yield 'minor only' => ['~1.4', NULL];
    yield 'any' => ['*', NULL];
    yield 'range' => ['>=1.4.0 <2', NULL];
  }

  /**
   * @param array<string, mixed> $config
   *   The global configuration.
   * @param array<string, mixed> $expected
   *   The configuration with the tooling copy added.
   */
  #[DataProvider('dataProviderToolingComposerConfig')]
  public function testToolingComposerConfig(array $config, array $expected): void {
    $this->assertSame($expected, tooling_composer_config($config, '/workspace/vendor/.eddy-assets/tooling', '1.4.0'));
  }

  public static function dataProviderToolingComposerConfig(): \Iterator {
    $repository = ['type' => 'path', 'url' => '/workspace/vendor/.eddy-assets/tooling', 'options' => ['symlink' => FALSE, 'versions' => ['drevops/eddy-tooling' => '1.4.0']]];
    $platform = ['platform' => ['php' => '8.3.0']];
    $private = ['type' => 'composer', 'url' => 'https://example.com'];

    yield 'empty configuration' => [[], ['repositories' => [$repository]]];
    yield 'settings kept' => [['config' => $platform], ['config' => $platform, 'repositories' => [$repository]]];
    yield 'repository list follows the copy' => [['repositories' => [$private]], ['repositories' => [$repository, $private]]];
    yield 'named repositories follow the copy' => [['repositories' => ['private' => $private]], ['repositories' => [$repository, $private]]];
    yield 'invalid repositories replaced' => [['repositories' => 'invalid'], ['repositories' => [$repository]]];
  }

  /**
   * Build a recording from its events.
   *
   * @param list<array{0: float|int, 1: string, 2: string}> $events
   *   Events with relative timestamps.
   */
  protected static function cast(array $events): string {
    $lines = [json_encode(['version' => 3, 'term' => ['cols' => 80, 'rows' => 24], 'timestamp' => 1791274314], JSON_THROW_ON_ERROR)];

    foreach ($events as $event) {
      $lines[] = json_encode($event, JSON_THROW_ON_ERROR);
    }

    return implode("\n", $lines) . "\n";
  }

  /**
   * Build a canonical recording from its events.
   *
   * @param array<array{0: float, 1: string, 2: string}> $events
   *   Events with relative timestamps.
   */
  protected static function canonical(array $events): string {
    $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    $lines = [json_encode(['version' => 3, 'term' => ['cols' => 80, 'rows' => 24]], $flags)];

    foreach ($events as $event) {
      $lines[] = json_encode($event, $flags);
    }

    return implode("\n", $lines) . "\n";
  }

}
