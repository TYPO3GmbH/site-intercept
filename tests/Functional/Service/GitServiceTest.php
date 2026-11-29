<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Tests\Functional\Service;

use App\Extractor\GithubCorePullRequest;
use App\Service\GitService;
use App\Service\LocalCoreGitService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Runs the git operations against local repositories, the "remote" is a bare repository in a temporary directory.
 */
final class GitServiceTest extends TestCase
{
    private string $workspace;
    private string $remote;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/intercept-git-' . bin2hex(random_bytes(6));
        $this->remote = $this->workspace . '/remote.git';
        $seed = $this->workspace . '/seed';

        $this->git(['init', '--bare', '--initial-branch=main', $this->remote], $this->workspace, createCwd: true);
        $this->git(['clone', $this->remote, $seed], $this->workspace);
        $this->commitFile($seed, 'README.md', 'first');
        $this->git(['push', 'origin', 'HEAD:main'], $seed);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->workspace);
    }

    public function testCloneAndCheckoutClonesIntoMissingDirectory(): void
    {
        $checkout = $this->workspace . '/checkout';

        $repository = new GitService(new NullLogger())->cloneAndCheckout($checkout, $this->remote, 'main');

        $this->assertSame(realpath($checkout), realpath((string) $repository->getWorkingDir()));
        $this->assertStringEqualsFile($checkout . '/README.md', 'first');
    }

    public function testCloneAndCheckoutUpdatesExistingCheckout(): void
    {
        $checkout = $this->workspace . '/checkout';
        $gitService = new GitService(new NullLogger());
        $gitService->cloneAndCheckout($checkout, $this->remote, 'main');
        $this->commitFile($this->workspace . '/seed', 'README.md', 'second');
        $this->git(['push', 'origin', 'HEAD:main'], $this->workspace . '/seed');

        $gitService->cloneAndCheckout($checkout, $this->remote, 'main');

        $this->assertStringEqualsFile($checkout . '/README.md', 'second');
    }

    public function testPushToGerritReturnsReviewUrlWrittenToStderrByRemote(): void
    {
        file_put_contents(
            $this->remote . '/hooks/pre-receive',
            "#!/bin/sh\necho 'remote: https://review.typo3.org/c/Packages/TYPO3.CMS/+/12345' >&2\n"
        );
        chmod($this->remote . '/hooks/pre-receive', 0o755);
        $localCoreGitService = $this->createLocalCoreGitServiceWithLocalCommit();

        $output = $localCoreGitService->pushToGerrit($this->createPullRequest());

        $this->assertSame('https://review.typo3.org/c/Packages/TYPO3.CMS/+/12345', $output->reviewUrl);
    }

    public function testPushToGerritThrowsWithoutReviewUrl(): void
    {
        $localCoreGitService = $this->createLocalCoreGitServiceWithLocalCommit();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No review url found');

        $localCoreGitService->pushToGerrit($this->createPullRequest());
    }

    private function createLocalCoreGitServiceWithLocalCommit(): LocalCoreGitService
    {
        $checkout = $this->workspace . '/core/';
        $this->git(['clone', $this->remote, $checkout], $this->workspace);
        $this->commitFile($checkout, 'patch.txt', 'patch');

        return new LocalCoreGitService(new GitService(new NullLogger()), $checkout);
    }

    private function createPullRequest(): GithubCorePullRequest
    {
        return new GithubCorePullRequest(json_encode([
            'action' => 'opened',
            'pull_request' => [
                'base' => ['ref' => 'main'],
                'diff_url' => 'https://github.com/psychomieze/TYPO3.CMS/pull/1.diff',
                'user' => ['url' => 'https://api.github.com/users/psychomieze'],
                'issue_url' => 'https://api.github.com/repos/psychomieze/TYPO3.CMS/issues/1',
                'url' => 'https://api.github.com/repos/psychomieze/TYPO3.CMS/pulls/1',
                'comments_url' => 'https://api.github.com/repos/psychomieze/TYPO3.CMS/issues/1/comments',
            ],
        ], JSON_THROW_ON_ERROR));
    }

    private function commitFile(string $repository, string $file, string $content): void
    {
        file_put_contents($repository . '/' . $file, $content);
        $this->git(['add', $file], $repository);
        $this->git(['-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '-m', 'Change ' . $file], $repository);
    }

    /**
     * @param list<string> $arguments
     */
    private function git(array $arguments, string $cwd, bool $createCwd = false): void
    {
        if ($createCwd) {
            new Filesystem()->mkdir($cwd);
        }
        new Process(['git', ...$arguments], $cwd)->mustRun();
    }
}
