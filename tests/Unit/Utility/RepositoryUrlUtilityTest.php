<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Tests\Unit\Utility;

use App\Utility\RepositoryUrlUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RepositoryUrlUtilityTest extends TestCase
{
    public static function extractRepositoryNameFromCloneUrlDataProvider(): \Iterator
    {
        yield ['git@github.com:typo3/typo3.git', 'typo3/typo3'];
        yield ['git@github.com:TYPO3GmbH/elts-9.5-release.git', 'TYPO3GmbH/elts-9.5-release'];
        yield ['git@github.com:TYPO3GmbH/elts-8.7-release.git', 'TYPO3GmbH/elts-8.7-release'];
    }

    #[DataProvider('extractRepositoryNameFromCloneUrlDataProvider')]
    public function testExtractRepositoryNameFromCloneUrlReturnsName(string $url, string $expectedName): void
    {
        $this->assertSame($expectedName, RepositoryUrlUtility::extractRepositoryNameFromCloneUrl($url));
    }

    public function testComposerJsonUrlKeepsGitInsideTheRepositoryName(): void
    {
        $this->assertSame(
            'https://raw.githubusercontent.com/acme/acme.github.io/main/composer.json',
            RepositoryUrlUtility::resolveComposerJsonUrl('https://github.com/acme/acme.github.io.git', 'main')
        );
    }

    public function testExtractRepositoryNameFromCloneUrlThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot extract repository from clone URL typo3/typo3');
        $this->expectExceptionCode(1632320303);

        RepositoryUrlUtility::extractRepositoryNameFromCloneUrl('typo3/typo3');
    }

    public static function composerJsonUrlOfRepositoryDataProvider(): \Iterator
    {
        yield 'GitHub' => ['https://raw.githubusercontent.com/acme/ext/main/composer.json', 'https://github.com/acme/ext.git'];
        yield 'GitHub, other case' => ['https://raw.githubusercontent.com/Acme/Ext/v1.0.0/composer.json', 'https://github.com/acme/ext.git', 'v1.0.0'];
        yield 'GitHub, other case in the repository url' => ['https://raw.githubusercontent.com/acme/ext/main/composer.json', 'https://github.com/Acme/Ext.git'];
        yield 'GitHub, dot in the name' => ['https://raw.githubusercontent.com/acme/ext.github.io/main/composer.json', 'https://github.com/acme/ext.github.io.git'];
        yield 'GitLab' => ['https://gitlab.com/acme/group/ext/raw/main/composer.json', 'https://gitlab.com/acme/group/ext.git'];
        yield 'GitLab, other server in a subdirectory' => ['http://example.com/gitlab/acme/ext/raw/v1.0.0/composer.json', 'http://example.com/gitlab/acme/ext.git', 'v1.0.0'];
        yield 'GitLab, upper case in the version' => ['https://gitlab.com/acme/ext/raw/TASK-123/composer.json', 'https://gitlab.com/acme/ext.git', 'TASK-123'];
        yield 'Bitbucket Cloud' => ['https://bitbucket.org/acme/ext/raw/main/composer.json', 'https://bitbucket.org/acme/ext'];
        yield 'Bitbucket Server' => ['https://bitbucket.example.com/projects/ACME/repos/ext/raw/composer.json?at=refs%2Fheads%2Fmain', 'https://bitbucket.example.com/scm/acme/ext.git'];
        yield 'Bitbucket Server, tag' => ['https://bitbucket.example.com/projects/ACME/repos/ext/raw/composer.json?at=refs%2Ftags%2Fv1.0.0', 'https://bitbucket.example.com/scm/acme/ext.git', 'v1.0.0'];
        yield 'Forgejo' => ['https://forgejo.example.com/acme/ext/raw/branch/main/composer.json', 'https://forgejo.example.com/acme/ext.git'];
        yield 'Forgejo, tag' => ['https://forgejo.example.com/acme/ext/raw/tag/v1.0.0/composer.json', 'https://forgejo.example.com/acme/ext.git', 'v1.0.0'];
    }

    #[DataProvider('composerJsonUrlOfRepositoryDataProvider')]
    public function testComposerJsonUrlOfTheRepositoryIsRecognized(string $composerJsonUrl, string $repositoryUrl, string $version = 'main'): void
    {
        $this->assertTrue(RepositoryUrlUtility::isComposerJsonUrlOfRepository($composerJsonUrl, $repositoryUrl, $version));
    }

    public static function composerJsonUrlOfAnotherRepositoryDataProvider(): \Iterator
    {
        yield 'other owner' => ['https://raw.githubusercontent.com/other/ext/main/composer.json', 'https://github.com/acme/ext.git'];
        yield 'other host' => ['https://gitlab.com/acme/ext/raw/main/composer.json', 'https://github.com/acme/ext.git'];
        yield 'name starts with the repository name' => ['https://gitlab.com/acme/ext-two/raw/main/composer.json', 'https://gitlab.com/acme/ext.git'];
        yield 'repository path further down' => ['https://gitlab.com/other/acme/ext/raw/main/composer.json', 'https://gitlab.com/acme/ext.git'];
        yield 'other project on Bitbucket Server' => ['https://bitbucket.example.com/projects/OTHER/repos/ext/raw/composer.json?at=refs%2Fheads%2Fmain', 'https://bitbucket.example.com/scm/acme/ext.git'];
        yield 'dot segments' => ['https://gitlab.com/acme/ext/../../other/ext/raw/main/composer.json', 'https://gitlab.com/acme/ext.git'];
        yield 'encoded dot segments' => ['https://gitlab.com/acme/ext/%2e%2e/%2E%2E/other/ext/raw/main/composer.json', 'https://gitlab.com/acme/ext.git'];
        yield 'other package on Bitbucket Server' => ['https://bitbucket.example.com/projects/ACME/repos/other/raw/composer.json?at=refs%2Fheads%2Fmain', 'https://bitbucket.example.com/scm/acme/ext.git'];
        yield 'other version' => ['https://gitlab.com/acme/ext/raw/other/composer.json', 'https://gitlab.com/acme/ext.git'];
        yield 'other version on Bitbucket Server' => ['https://bitbucket.example.com/projects/ACME/repos/ext/raw/composer.json?at=other', 'https://bitbucket.example.com/scm/acme/ext.git'];
        yield 'format of Bitbucket Server on another provider' => ['https://forgejo.example.com/acme/ext/raw/composer.json?at=refs%2Fheads%2Fmain', 'https://forgejo.example.com/acme/ext.git'];
        yield 'path of Bitbucket Server on another provider' => ['https://raw.githubusercontent.com/projects/acme/repos/ext/raw/composer.json?at=refs%2Fheads%2Fmain', 'https://github.com/acme/ext.git'];
        yield 'broken repository url' => ['https://gitlab.com/acme/ext/raw/main/composer.json', 'https:///acme/ext.git'];
        yield 'repository url without a path' => ['https://gitlab.com/other/ext/raw/main/composer.json', 'https://gitlab.com/'];
    }

    #[DataProvider('composerJsonUrlOfAnotherRepositoryDataProvider')]
    public function testComposerJsonUrlOfAnotherRepositoryIsRejected(string $composerJsonUrl, string $repositoryUrl, string $version = 'main'): void
    {
        $this->assertFalse(RepositoryUrlUtility::isComposerJsonUrlOfRepository($composerJsonUrl, $repositoryUrl, $version));
    }
}
