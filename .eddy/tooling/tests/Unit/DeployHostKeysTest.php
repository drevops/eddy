<?php

declare(strict_types=1);

namespace DrevOps\Eddy\Tooling\Tests\Unit;

use AlexSkrypnyk\File\File;
use DrevOps\Eddy\Tooling\Tests\Traits\GitTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * Tests that the push of the deploy script checks the pinned host keys.
 *
 * The script pushes to an SSH remote through a stub 'ssh', which prints the
 * effective configuration of the real 'ssh -G' and fails the push. The home
 * directory holds an SSH config that turns host key checking off, as the
 * 'Install SSH key' step of older workflows writes it.
 */
#[Group('posix')]
final class DeployHostKeysTest extends UnitTestCase {

  use GitTrait;

  #[DataProvider('dataProviderPushChecksPinnedHostKeys')]
  public function testPushChecksPinnedHostKeys(string $home_name): void {
    $home = self::$tmp . '/' . $home_name;
    File::dump($home . '/.ssh/config', "\nHost *\n\tStrictHostKeyChecking no\n\tUserKnownHostsFile /dev/null\n");

    $stub = self::$tmp . '/stub/ssh';
    File::dump($stub, "#!/bin/sh\nssh -G -F \"\$HOME/.ssh/config\" \"\$@\" > \"\$HOME/ssh-effective-config\"\nexit 1\n");
    chmod($stub, 0755);

    $clone = self::$tmp . '/clone';
    File::mkdir($clone, 0755);
    self::gitInit($clone, ['--quiet', '--initial-branch=main']);
    File::dump($clone . '/file.txt', 'content');
    self::gitRun($clone, ['add', '--all']);
    self::gitRun($clone, ['commit', '--quiet', '--message', 'Commit']);
    // The script deploys only a branch whose commits are all on 'origin'.
    self::gitCreateOrigin($clone, self::$tmp . '/origin.git');

    $process = new Process([PHP_BINARY, self::toolingDir() . '/src/eddy-deploy'], $clone, [
      'HOME' => $home,
      'DEPLOY_USER_NAME' => 'Deploy Bot',
      'DEPLOY_USER_EMAIL' => 'deploy@example.com',
      'DEPLOY_REMOTE' => 'git@example.com:project/deploy.git',
      'DEPLOY_PROCEED' => '1',
      'DEPLOY_BRANCH' => '1.x',
      'DEPLOY_TAG' => '',
      'DEPLOY_SSH_KEY_FINGERPRINT' => '',
      'DEPLOY_SSH_KNOWN_HOSTS' => 'example.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl',
      'GIT_SSH_COMMAND' => escapeshellarg($stub),
      'GIT_CONFIG_GLOBAL' => self::$tmp . '/gitconfig',
      'GIT_CONFIG_SYSTEM' => '/dev/null',
      'DEBUG' => '',
      'TERM' => 'dumb',
    ]);
    $process->run();
    $output = $process->getOutput();

    $this->assertFalse($process->isSuccessful(), 'The stub fails the push.');
    $this->assertStringContainsString('Unable to push to git@example.com:project/deploy.git. When the output reports "Host key verification failed", add the host keys of the remote to DEPLOY_SSH_KNOWN_HOSTS.', $output);

    $this->assertFileExists($home . '/ssh-effective-config', 'The push must run through GIT_SSH_COMMAND.' . "\n" . $output . $process->getErrorOutput());
    $config = explode("\n", File::read($home . '/ssh-effective-config'));

    $this->assertContains('host example.com', $config);
    $this->assertContains('stricthostkeychecking true', $config, 'The command line must turn host key checking on over the SSH config.');
    $this->assertContains('userknownhostsfile ' . $home . '/.ssh/known_hosts_deploy', $config, 'The command line must name the pinned file as the only known hosts file.');

    $this->assertStringEndsWith("\nexample.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl\n", File::read($home . '/.ssh/known_hosts_deploy'));
  }

  public static function dataProviderPushChecksPinnedHostKeys(): \Iterator {
    yield 'home directory' => ['home'];
    yield 'home directory with a space' => ['home dir'];
  }

}
