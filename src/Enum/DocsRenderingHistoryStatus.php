<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Enum;

final class DocsRenderingHistoryStatus
{
    public const string BLACKLISTED = 'blacklisted';
    public const string RE_RENDER_NEEDED = 're-render-needed';
    public const string NO_COMPOSER_JSON = 'noComposerJson';
    public const string INVALID_COMPOSER_JSON = 'invalidComposerJson';
    public const string UNKNOWN_REPOSITORY_DOMAIN = 'unknownRepositoryDomain';
    public const string INVALID_COMPOSER_JSON_URL = 'invalidComposerJsonUrl';
    public const string PACKAGE_REGISTERED_WITH_DIFFERENT_REPOSITORY = 'packageRegisteredWithDifferentRepository';
    public const string NO_RELEVANT_BRANCH_OR_TAG = 'noRelevantBranchOrTag';
    public const string MISSING_VALUE_IN_COMPOSER_JSON = 'missingValueInComposerJson';
    public const string CORE_DEPENDENCY_NOT_SET = 'coreDependencyNotSet';
    public const string UNSUPPORTED_HOOK = 'unsupportedHook';
    public const string BRANCH_DELETED = 'branchDeleted';
    public const string BRANCH_NO_RST_CHANGES = 'branchNoRstChanges';
    public const string PACKAGE_DELETED = 'packageDeleted';
    public const string REPOSITORY_RENAMED = 'repositoryRenamed';
    public const string TRIGGERED = 'triggered';
    public const string GITHUB_PING = 'githubPing';
    public const string HOOK_INVALID_PAYLOAD = 'invalidPayload';
    public static array $warnings = [
        self::BLACKLISTED,
        self::RE_RENDER_NEEDED,
        self::NO_COMPOSER_JSON,
        self::INVALID_COMPOSER_JSON,
        self::UNKNOWN_REPOSITORY_DOMAIN,
        self::INVALID_COMPOSER_JSON_URL,
        self::PACKAGE_REGISTERED_WITH_DIFFERENT_REPOSITORY,
        self::NO_RELEVANT_BRANCH_OR_TAG,
        self::MISSING_VALUE_IN_COMPOSER_JSON,
        self::CORE_DEPENDENCY_NOT_SET,
        self::UNSUPPORTED_HOOK,
        self::BRANCH_DELETED,
        self::BRANCH_NO_RST_CHANGES,
        self::PACKAGE_DELETED,
        self::HOOK_INVALID_PAYLOAD,
    ];
    public static array $success = [
        self::REPOSITORY_RENAMED,
        self::TRIGGERED,
        self::GITHUB_PING,
    ];
    public static array $messages = [
        self::BLACKLISTED => 'Repository has been blacklisted.',
        self::RE_RENDER_NEEDED => 'Re-rendering needed.',
        self::NO_COMPOSER_JSON => 'No composer.json found.',
        self::INVALID_COMPOSER_JSON => 'Invalid composer.json.',
        self::UNKNOWN_REPOSITORY_DOMAIN => 'Unknown repository domain.',
        self::INVALID_COMPOSER_JSON_URL => 'The composer.json url can not be used.',
        self::PACKAGE_REGISTERED_WITH_DIFFERENT_REPOSITORY => 'Package registered with different repository.',
        self::NO_RELEVANT_BRANCH_OR_TAG => 'No relevant branch or tag found.',
        self::MISSING_VALUE_IN_COMPOSER_JSON => 'Missing value in composer.json.',
        self::CORE_DEPENDENCY_NOT_SET => 'Dependency to typo3/core not set.',
        self::UNSUPPORTED_HOOK => 'Unsupported hook format.',
        self::BRANCH_DELETED => 'Branch has been deleted.',
        self::BRANCH_NO_RST_CHANGES => 'Branch has no rst file changes.',
        self::PACKAGE_DELETED => 'Package has been deleted.',
        self::REPOSITORY_RENAMED => 'Repository address changed.',
        self::TRIGGERED => 'Rendering triggered.',
        self::GITHUB_PING => 'Github ping received.',
        self::HOOK_INVALID_PAYLOAD => 'Invalid payload in hook.',
    ];
}
