<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Utility;

use App\Service\GitRepositoryService;
use GuzzleHttp\Psr7\Exception\MalformedUriException;
use GuzzleHttp\Psr7\Uri;

class RepositoryUrlUtility
{
    public static function resolveComposerJsonUrl(string $repositoryUrl, string $branch, ?string $repositoryType = null): string
    {
        $url = self::extractComposerJsonUrlFromRepositoryUrl($repositoryUrl, $branch);
        if ('' === $url || GitRepositoryService::SERVICE_BITBUCKET_SERVER === $repositoryType) {
            $url = self::extractFromSelfHostedBitBucket($repositoryUrl, $branch);
        }

        return $url;
    }

    public static function extractRepositoryNameFromCloneUrl(string $url): string
    {
        $repositoryNameRegex = '/^.+:(.*)\.git$/';

        if (preg_match($repositoryNameRegex, $url, $matches)) {
            return $matches[1];
        }

        throw new \InvalidArgumentException(sprintf('Cannot extract repository from clone URL %s', $url), 1632320303);
    }

    public static function getNormalizedDomain(string|Uri $url): string
    {
        $uri = is_string($url) ? new Uri($url) : $url;
        $normalizedHost = $uri->getHost();
        $normalizedHost = preg_replace('/^www\./', '', $normalizedHost);

        return $normalizedHost;
    }

    /**
     * A hook payload holds the repository url and the parts of the composer.json url in
     * separate fields, so nothing but this comparison ties the two urls together. The
     * version is a part of it, because the composer.json has to describe that version.
     */
    public static function isComposerJsonUrlOfRepository(string $composerJsonUrl, string $repositoryUrl, string $version): bool
    {
        try {
            $composerJsonUri = new Uri($composerJsonUrl);
            $repositoryUri = new Uri($repositoryUrl);
        } catch (MalformedUriException) {
            return false;
        }

        $composerJsonHost = self::getNormalizedDomain($composerJsonUri);
        if ('raw.githubusercontent.com' === $composerJsonHost) {
            $composerJsonHost = 'github.com';
        }

        if ($composerJsonHost !== self::getNormalizedDomain($repositoryUri)) {
            return false;
        }

        // Owner and repository names are not case-sensitive, so the whole address is compared in lower case
        $composerJsonPath = strtolower($composerJsonUri->getPath());
        $composerJsonQuery = strtolower(rawurldecode($composerJsonUri->getQuery()));
        $repositoryPath = strtolower((string) preg_replace('/\.git$/', '', rtrim($repositoryUri->getPath(), '/')));
        $version = strtolower($version);

        // The formats of GitRepositoryService
        $formats = [
            $repositoryPath . '/' . $version . '/composer.json',
            $repositoryPath . '/raw/' . $version . '/composer.json',
            $repositoryPath . '/raw/branch/' . $version . '/composer.json',
            $repositoryPath . '/raw/tag/' . $version . '/composer.json',
        ];
        // Bitbucket Server clones from /scm/{project}/{package}, but serves files from another path
        if (1 === preg_match('#^/scm/([^/]+)/([^/]+)$#', $repositoryPath, $matches)) {
            $format = '/projects/' . $matches[1] . '/repos/' . $matches[2] . '/raw/composer.json?at=refs/';
            $formats[] = $format . 'heads/' . $version;
            $formats[] = $format . 'tags/' . $version;
        }

        return in_array($composerJsonPath . ('' === $composerJsonQuery ? '' : '?' . $composerJsonQuery), $formats, true);
    }

    private static function extractComposerJsonUrlFromRepositoryUrl(string $repositoryUrl, string $branch): string
    {
        if (str_starts_with($repositoryUrl, 'https://github.com')) {
            return self::extractFromGithub($repositoryUrl, $branch);
        }
        if (str_starts_with($repositoryUrl, 'https://gitlab.com')) {
            return self::extractFromGitlab($repositoryUrl, $branch);
        }
        if (str_starts_with($repositoryUrl, 'https://bitbucket.org')) {
            return self::extractFromBitbucket($repositoryUrl, $branch);
        }

        return '';
    }

    private static function extractFromBitbucket(string $repositoryUrl, string $branch): string
    {
        $repoService = GitRepositoryService::SERVICE_BITBUCKET_CLOUD;
        $packageParts = explode('/', str_replace('https://bitbucket.org/', '', $repositoryUrl));
        $parameters = [
            '{baseUrl}' => 'https://bitbucket.org',
            '{repoName}' => $packageParts[0] . '/' . str_replace('.git', '', $packageParts[1]),
            '{version}' => $branch,
        ];

        return new GitRepositoryService()->resolvePublicComposerJsonUrl($repoService, $parameters);
    }

    private static function extractFromGithub(string $repositoryUrl, string $branch): string
    {
        $repoService = GitRepositoryService::SERVICE_GITHUB;
        $packageParts = explode('/', preg_replace('/\.git$/', '', str_replace('https://github.com/', '', $repositoryUrl)));
        $parameters = [
            '{repoName}' => $packageParts[0] . '/' . $packageParts[1],
            '{version}' => $branch,
        ];

        return new GitRepositoryService()->resolvePublicComposerJsonUrl($repoService, $parameters);
    }

    private static function extractFromGitlab(string $repositoryUrl, string $branch): string
    {
        $repoService = GitRepositoryService::SERVICE_GITLAB;
        $parameters = [
            '{baseUrl}' => str_replace('.git', '', $repositoryUrl),
            '{version}' => $branch,
        ];

        return new GitRepositoryService()->resolvePublicComposerJsonUrl($repoService, $parameters);
    }

    private static function extractFromSelfHostedBitBucket(string $repositoryUrl, string $branch): string
    {
        $repoService = GitRepositoryService::SERVICE_BITBUCKET_SERVER;
        $repositoryUrl = str_replace('.git', '', $repositoryUrl);
        $packageParts = explode('/', $repositoryUrl);
        $package = array_pop($packageParts);
        $project = array_pop($packageParts);
        $tag = false;
        if (preg_match('/^v?(\d+.\d+.\d+)$/', $branch)) {
            $tag = true;
        }
        $parameters = [
            '{baseUrl}' => 'https://' . explode('/', str_replace('https://', '', $repositoryUrl))[0],
            '{package}' => $package,
            '{project}' => $project,
            '{version}' => $branch,
            '{type}' => $tag ? 'tags' : 'heads',
        ];

        return new GitRepositoryService()->resolvePublicComposerJsonUrl($repoService, $parameters);
    }
}
