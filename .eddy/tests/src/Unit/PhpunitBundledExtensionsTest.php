<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tests\Unit;

use AlexSkrypnyk\File\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the tooling's PHPUnit configuration covers bundled extensions.
 *
 * An extension bundles others in its 'modules' and 'themes' directories. Their
 * tests run and their code counts toward coverage without a project copy of
 * 'phpunit.xml'.
 */
#[Group('p0')]
final class PhpunitBundledExtensionsTest extends UnitTestCase {

  /**
   * The custom directory of each extension type.
   */
  protected const array CUSTOM_DIRS = ['web/modules/custom', 'web/themes/custom'];

  /**
   * The directories of an extension that hold the extensions it bundles.
   */
  protected const array BUNDLED_DIRS = ['modules', 'themes'];

  /**
   * The suffixes of the PHP files that an extension of either type holds.
   */
  protected const array SUFFIXES = ['.php', '.module', '.install', '.theme'];

  #[DataProvider('dataProviderTestSuiteListsBundledTests')]
  public function testTestSuiteListsBundledTests(string $suite, string $suite_dir): void {
    $directories = self::xpathValues(sprintf('//testsuites/testsuite[@name="%s"]/directory', $suite));

    foreach (self::CUSTOM_DIRS as $custom_dir) {
      $this->assertContains(sprintf('%s/*/tests/src/%s', $custom_dir, $suite_dir), $directories);

      foreach (self::BUNDLED_DIRS as $bundled_dir) {
        $this->assertContains(sprintf('%s/*/%s/*/tests/src/%s', $custom_dir, $bundled_dir, $suite_dir), $directories, sprintf('The "%s" suite skips the tests of the extensions bundled in "%s".', $suite, $bundled_dir));
      }
    }
  }

  /**
   * @return \Iterator<string, array{string, string}>
   *   The suite name and the directory of its tests in 'tests/src'.
   */
  public static function dataProviderTestSuiteListsBundledTests(): \Iterator {
    yield 'unit' => ['unit', 'Unit'];
    yield 'kernel' => ['kernel', 'Kernel'];
    yield 'functional' => ['functional', 'Functional'];
    yield 'functional-javascript' => ['functional-javascript', 'FunctionalJavascript'];
  }

  public function testTestSuiteDirectoriesAreGlobs(): void {
    // PHPUnit stops a run on a missing test directory unless its path holds
    // a '*', so a project without bundled extensions still runs its tests.
    foreach (self::xpathValues('//testsuites/testsuite/directory') as $directory) {
      $this->assertStringContainsString('*', $directory, sprintf('PHPUnit fails a run when "%s" does not exist.', $directory));
    }
  }

  public function testSourceIncludesHookFiles(): void {
    $included = self::sourceDirectories('include');

    foreach (self::CUSTOM_DIRS as $custom_dir) {
      foreach (self::SUFFIXES as $suffix) {
        $this->assertContains($custom_dir . ' ' . $suffix, $included, sprintf('The coverage source of "%s" skips the "%s" files.', $custom_dir, $suffix));
      }
    }
  }

  public function testSourceExcludesBundledTests(): void {
    $excluded = self::sourceDirectories('exclude');

    foreach (self::CUSTOM_DIRS as $custom_dir) {
      $tests_dirs = [$custom_dir . '/*/tests'];

      foreach (self::BUNDLED_DIRS as $bundled_dir) {
        $tests_dirs[] = sprintf('%s/*/%s/*/tests', $custom_dir, $bundled_dir);
      }

      foreach ($tests_dirs as $tests_dir) {
        foreach (self::SUFFIXES as $suffix) {
          $this->assertContains($tests_dir . ' ' . $suffix, $excluded, sprintf('The coverage source counts the "%s" files in "%s".', $suffix, $tests_dir));
        }
      }
    }
  }

  /**
   * Get the text of each node that an XPath query matches in 'phpunit.xml'.
   *
   * @return list<string>
   *   The text of each matched node.
   */
  protected static function xpathValues(string $query): array {
    $values = [];

    foreach (self::xpathElements($query) as $element) {
      $values[] = trim($element->textContent);
    }

    return $values;
  }

  /**
   * Get the directories of the coverage source, each with its suffix.
   *
   * @param string $list
   *   The list to read: 'include' or 'exclude'.
   *
   * @return list<string>
   *   The path and the suffix of each directory, joined with a space. A
   *   directory without a suffix attribute has PHPUnit's default, '.php'.
   */
  protected static function sourceDirectories(string $list): array {
    $directories = [];

    foreach (self::xpathElements(sprintf('//source/%s/directory', $list)) as $element) {
      $suffix = $element->hasAttribute('suffix') ? $element->getAttribute('suffix') : '.php';
      $directories[] = trim($element->textContent) . ' ' . $suffix;
    }

    return $directories;
  }

  /**
   * Get the elements that an XPath query matches in 'phpunit.xml'.
   *
   * @return list<\DOMElement>
   *   The matched elements.
   */
  protected static function xpathElements(string $query): array {
    $path = self::rootDir() . '/.eddy/tooling/assets/phpunit.xml';

    $document = new \DOMDocument();
    self::assertTrue($document->loadXML(File::read($path)), sprintf('Unable to parse %s.', $path));

    $nodes = (new \DOMXPath($document))->query($query);
    self::assertInstanceOf(\DOMNodeList::class, $nodes);

    $elements = [];
    foreach ($nodes as $node) {
      self::assertInstanceOf(\DOMElement::class, $node);
      $elements[] = $node;
    }

    self::assertNotEmpty($elements, sprintf('%s matches nothing in %s.', $query, basename($path)));

    return $elements;
  }

}
