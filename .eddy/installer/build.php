#!/usr/bin/env php
<?php

/**
 * @file
 * Build 'install.php' from the parts in 'src/'.
 *
 * 'install.php' ships and runs as 1 file, so its code lives in 'src/' and is
 * joined here in the order of PARTS. The first part is copied as it is. Every
 * other part loses its opening tag, its '@file' docblock and its
 * 'declare(strict_types=1);', which the first part holds for the whole file.
 *
 * The parts are never run on their own: '__FILE__' in the installer must be
 * the path of 'install.php'.
 *
 * Usage:
 * @code
 * php .eddy/installer/build.php
 * php .eddy/installer/build.php --check
 * @endcode
 */

declare(strict_types=1);

namespace DrevOps\Eddy\Installer\Build;

/**
 * The parts of 'install.php', in the order they are joined.
 */
const PARTS = [
  'header',
  'prompty',
  'main',
  'options',
  'steps',
  'render',
  'internal',
  'renovate',
  'workflow-branches',
  'repository',
  'github',
  'github-plan',
  'github-repository',
  'github-settings',
  'github-rulesets',
  'workflows',
  'tools',
  'json',
  'download',
  'npm',
  'content',
  'paths',
  'filesystem',
  'bootstrap',
];

/**
 * The 'git archive' placeholder that the built file must hold exactly once.
 */
const VERSION_PLACEHOLDER = '$Format:';

/**
 * Build 'install.php', or check it with '--check'.
 *
 * @param array<int, string> $argv
 *   The command line arguments.
 * @param string $dir
 *   The directory that holds 'install.php' and 'src/'.
 *
 * @return int
 *   The exit code.
 */
function main(array $argv, string $dir = __DIR__): int {
  $arguments = array_slice($argv, 1);
  $unknown = array_diff($arguments, ['--check']);

  if ($unknown !== []) {
    echo sprintf('Error: Unknown argument "%s". Pass no argument to build, or --check to check the build.', reset($unknown)) . "\n";

    return 1;
  }

  $target = $dir . '/install.php';

  try {
    $content = build($dir . '/src');

    if ($arguments !== []) {
      return check($target, $content);
    }

    write($target, $content);
  }
  catch (\RuntimeException $runtime_exception) {
    echo 'Error: ' . $runtime_exception->getMessage() . "\n";

    return 1;
  }

  echo sprintf('Built install.php from %d parts.', count(PARTS)) . "\n";

  return 0;
}

/**
 * Join the parts into the content of 'install.php'.
 *
 * @param string $src
 *   The directory that holds the parts.
 *
 * @return string
 *   The content of 'install.php'.
 *
 * @throws \RuntimeException
 *   When a part is missing or malformed, a file in the directory is not a
 *   part, or the result does not parse or holds the placeholder other than
 *   once.
 */
function build(string $src): string {
  check_parts($src);

  $content = rtrim(read($src . '/' . PARTS[0] . '.php')) . "\n";

  foreach (array_slice(PARTS, 1) as $part) {
    $content .= "\n" . part_body(read($src . '/' . $part . '.php'), $part) . "\n";
  }

  check_output($content);

  return $content;
}

/**
 * Check that the directory holds every part and nothing else.
 *
 * @param string $src
 *   The directory that holds the parts.
 *
 * @throws \RuntimeException
 *   When a part is missing or a PHP file is not a part.
 */
function check_parts(string $src): void {
  $files = array_map(fn(string $file): string => basename($file, '.php'), glob($src . '/*.php') ?: []);

  $missing = array_diff(PARTS, $files);

  if ($missing !== []) {
    throw new \RuntimeException(sprintf('src/%s.php is missing.', reset($missing)));
  }

  $unknown = array_diff($files, PARTS);

  if ($unknown !== []) {
    throw new \RuntimeException(sprintf('src/%s.php is not in PARTS of build.php.', reset($unknown)));
  }
}

/**
 * Return the code of a part without its preamble.
 *
 * The preamble is the opening tag, the '@file' docblock and
 * 'declare(strict_types=1);', in that order, which the coding standard
 * requires in every file.
 *
 * @param string $content
 *   The content of the part.
 * @param string $part
 *   The name of the part, for the error messages.
 *
 * @return string
 *   The code after the preamble, without trailing whitespace.
 *
 * @throws \RuntimeException
 *   When the preamble is incomplete or no code follows it.
 */
function part_body(string $content, string $part): string {
  $tokens = token_get_all($content);

  if (!is_array($tokens[0] ?? NULL) || $tokens[0][0] !== T_OPEN_TAG) {
    throw new \RuntimeException(sprintf('src/%s.php does not start with "<?php".', $part));
  }

  $index = skip_whitespace($tokens, 1);
  $docblock = $tokens[$index] ?? NULL;

  if (!is_array($docblock) || $docblock[0] !== T_DOC_COMMENT || !str_contains($docblock[1], '@file')) {
    throw new \RuntimeException(sprintf('src/%s.php has no @file docblock after "<?php".', $part));
  }

  $index = skip_whitespace($tokens, $index + 1);
  $declare = [];

  while (isset($tokens[$index]) && end($declare) !== ';') {
    $token = $tokens[$index++];
    $text = is_array($token) ? $token[1] : $token;

    if (trim($text) !== '') {
      $declare[] = $text;
    }
  }

  if ($declare !== ['declare', '(', 'strict_types', '=', '1', ')', ';']) {
    throw new \RuntimeException(sprintf('src/%s.php has no "declare(strict_types=1);" after its @file docblock.', $part));
  }

  $body = '';

  foreach (array_slice($tokens, skip_whitespace($tokens, $index)) as $token) {
    $body .= is_array($token) ? $token[1] : $token;
  }

  $body = rtrim($body);

  if ($body === '') {
    throw new \RuntimeException(sprintf('src/%s.php holds no code.', $part));
  }

  return $body;
}

/**
 * Return the index of the first token from an index that is not whitespace.
 *
 * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
 *   The tokens.
 * @param int $index
 *   The index to start from.
 *
 * @return int
 *   The index of the first token that is not whitespace, or the count of
 *   tokens when only whitespace follows.
 */
function skip_whitespace(array $tokens, int $index): int {
  while (is_array($tokens[$index] ?? NULL) && $tokens[$index][0] === T_WHITESPACE) {
    $index++;
  }

  return $index;
}

/**
 * Check the content of the built file.
 *
 * @param string $content
 *   The content of 'install.php'.
 *
 * @throws \RuntimeException
 *   When the content does not parse, does not open with a shebang line and
 *   '<?php', or holds the placeholder other than once.
 */
function check_output(string $content): void {
  try {
    $tokens = token_get_all($content, TOKEN_PARSE);
  }
  catch (\ParseError $parse_error) {
    throw new \RuntimeException(sprintf('The built file does not parse: %s on line %d.', $parse_error->getMessage(), $parse_error->getLine()), 0, $parse_error);
  }

  $shebang = $tokens[0] ?? NULL;
  $open_tag = $tokens[1] ?? NULL;

  if (!is_array($shebang) || $shebang[0] !== T_INLINE_HTML || !str_starts_with($shebang[1], '#!') || !is_array($open_tag) || $open_tag[0] !== T_OPEN_TAG) {
    throw new \RuntimeException(sprintf('The built file does not start with a shebang line and "<?php". src/%s.php opens it.', PARTS[0]));
  }

  $count = substr_count($content, VERSION_PLACEHOLDER);

  // 'git archive' expands every placeholder up to the next dollar sign, so a
  // second one would corrupt the code after it.
  if ($count !== 1) {
    throw new \RuntimeException(sprintf('The built file holds "%s" %d times instead of once.', VERSION_PLACEHOLDER, $count));
  }
}

/**
 * Compare 'install.php' with the build.
 *
 * @param string $target
 *   The path of 'install.php'.
 * @param string $content
 *   The content of the build.
 *
 * @return int
 *   0 when the file equals the build, 1 otherwise.
 */
function check(string $target, string $content): int {
  if (!is_file($target) || file_get_contents($target) !== $content) {
    echo 'install.php is not the build of src/. Run "php .eddy/installer/build.php" and commit the result.' . "\n";

    return 1;
  }

  echo 'install.php is the build of src/.' . "\n";

  return 0;
}

/**
 * Read a part with LF line endings.
 *
 * Parts checked out with CRLF line endings build the same LF file.
 *
 * @param string $file
 *   The path of the part.
 *
 * @return string
 *   The content of the part.
 *
 * @throws \RuntimeException
 *   When the part can't be read.
 */
function read(string $file): string {
  $content = file_get_contents($file);

  // check_parts() has found the file, so only a read error gets here.
  // @codeCoverageIgnoreStart
  if ($content === FALSE) {
    throw new \RuntimeException(sprintf("%s can't be read.", $file));
  }
  // @codeCoverageIgnoreEnd

  return str_replace("\r\n", "\n", $content);
}

/**
 * Write 'install.php' as an executable file.
 *
 * @param string $target
 *   The path of 'install.php'.
 * @param string $content
 *   The content of the build.
 *
 * @throws \RuntimeException
 *   When the file can't be written.
 */
function write(string $target, string $content): void {
  // @codeCoverageIgnoreStart
  if (file_put_contents($target, $content) === FALSE || !chmod($target, 0755)) {
    throw new \RuntimeException(sprintf("%s can't be written.", $target));
  }
  // @codeCoverageIgnoreEnd
}

// PHPUnit loads this file to call main() directly, so it runs only outside it.
// @codeCoverageIgnoreStart
if (!class_exists('PHPUnit\Framework\TestCase')) {
  exit(main($argv));
}
// @codeCoverageIgnoreEnd
