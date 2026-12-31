<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Tests\Unit\Service;

use App\Entity\DocumentationJar;
use App\Entity\HistoryEntry;
use App\Entity\KnownRepositoryDomain;
use App\Enum\DocsRenderingHistoryStatus;
use App\Enum\DocumentationRenderingTrigger;
use App\Enum\DocumentationStatus;
use App\Enum\HistoryEntryTrigger;
use App\Enum\RepositoryDomainStatus;
use App\Exception\DocumentationRenderingRequestDeclinedException;
use App\Extractor\PushEvent;
use App\Repository\DocumentationJarRepository;
use App\Repository\KnownRepositoryDomainRepository;
use App\Repository\RepositoryBlacklistEntryRepository;
use App\Service\DocumentationBuildInformationService;
use App\Service\DocumentationQuarantineService;
use App\Service\GithubService;
use App\Service\HistoryService;
use App\Service\MailService;
use App\Service\RenderDocumentationService;
use App\Service\SlackService;
use App\Strategy\GithubRst\StrategyResolver;
use App\Utility\RepositoryUrlUtility;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Filesystem\Filesystem;

final class RenamedRepositoryTest extends TestCase
{
    private const string FORMER_URL = 'https://github.com/former/ext.git';
    private const string CURRENT_URL = 'https://github.com/current/ext.git';

    /** @var DocumentationJar[] */
    private array $jars = [];

    /** @var HistoryEntry[] */
    private array $history = [];

    private ?\Closure $onRefresh = null;

    private bool $movedByAnotherRequest = false;

    /** @var array<int, array{request: Request}> */
    private array $githubRequests = [];

    public function testAllVersionsMoveToTheCurrentAddress(): void
    {
        $this->jars = [$this->buildJar(self::FORMER_URL, 'main', 'main'), $this->buildJar(self::FORMER_URL, '1.2.3', '1.2')];

        $this->push(self::CURRENT_URL, [
            new Response(301, ['Location' => 'https://api.github.com/repositories/42']),
            $this->repositoryResponse(self::CURRENT_URL),
            new Response(204),
        ]);

        $this->assertSame([self::CURRENT_URL, self::CURRENT_URL], $this->registeredUrls());
        $this->assertSame('https://raw.githubusercontent.com/current/ext/main/composer.json', $this->jars[0]->getPublicComposerJsonUrl());
        $this->assertSame('https://raw.githubusercontent.com/current/ext/1.2.3/composer.json', $this->jars[1]->getPublicComposerJsonUrl());
        $this->assertSame('/repos/former/ext', $this->githubRequests[0]['request']->getUri()->getPath());
        $this->assertSame('/repos/TYPO3-Documentation/t3docs-ci-deploy/dispatches', $this->githubRequests[2]['request']->getUri()->getPath());

        $this->assertSame([DocsRenderingHistoryStatus::REPOSITORY_RENAMED, DocsRenderingHistoryStatus::TRIGGERED], $this->historyStatuses());
        $data = $this->history[0]->getData();
        $this->assertSame(self::FORMER_URL, $data['formerRepository']);
        $this->assertSame(self::CURRENT_URL, $data['repository']);
        $this->assertSame('Repository address changed from ' . self::FORMER_URL . ' to ' . self::CURRENT_URL . '.', $data['message']);
    }

    public function testAllPackagesOfTheRepositoryMoveTogether(): void
    {
        $this->jars = [
            $this->buildJar(self::FORMER_URL, 'main', 'main'),
            $this->buildJar(self::FORMER_URL, '1.2.3', '1.2')->setPackageName('acme/former-name'),
            $this->buildJar(self::FORMER_URL, '2.0.0', '2.0')->setPackageName('acme/registered-twice'),
            $this->buildJar(self::CURRENT_URL, '2.0.0', '2.0')->setPackageName('acme/registered-twice'),
            $this->buildJar(self::FORMER_URL, 'main', 'main')->setPackageName('acme/in-deletion')->setStatus(DocumentationStatus::STATUS_DELETING),
            $this->buildJar('https://github.com/other/ext.git', 'main', 'main')->setPackageName('other/ext'),
        ];

        $this->push(self::CURRENT_URL, [$this->repositoryResponse(self::CURRENT_URL), new Response(204)]);

        $this->assertSame(
            [self::CURRENT_URL, self::CURRENT_URL, self::FORMER_URL, self::CURRENT_URL, self::FORMER_URL, 'https://github.com/other/ext.git'],
            $this->registeredUrls()
        );
    }

    #[DataProvider('deletedStatusDataProvider')]
    public function testAllVersionsOfAPackageInDeletionMoveWithALaterPush(int $status): void
    {
        $this->jars = [
            $this->buildJar(self::FORMER_URL, 'main', 'main'),
            $this->buildJar(self::FORMER_URL, 'main', 'main')->setPackageName('acme/in-deletion'),
            $this->buildJar(self::FORMER_URL, '1.2.3', '1.2')->setPackageName('acme/in-deletion')->setStatus($status),
            $this->buildJar(self::FORMER_URL, '2.0.0', '2.0')->setPackageName('acme/in-deletion'),
        ];

        $this->push(self::CURRENT_URL, [$this->repositoryResponse(self::CURRENT_URL), new Response(204)]);

        $this->assertSame([self::CURRENT_URL, self::FORMER_URL, self::FORMER_URL, self::FORMER_URL], $this->registeredUrls());

        // The deletion failed and a maintainer renders the version again
        $this->buildService([new Response(204)])->renderDocumentationByDocumentationJar($this->jars[2], HistoryEntryTrigger::CLI);
        $this->push(self::CURRENT_URL, [$this->repositoryResponse(self::CURRENT_URL), new Response(204)], packageName: 'acme/in-deletion');

        $this->assertSame([self::CURRENT_URL, self::CURRENT_URL, self::CURRENT_URL, self::CURRENT_URL], $this->registeredUrls());
    }

    public function testDeletionDuringTheLookupIsRespected(): void
    {
        $this->jars = [$this->buildJar(self::FORMER_URL, 'main', 'main')];
        // A loaded entity only gets the change of another request when it is refreshed
        $this->onRefresh = static fn (DocumentationJar $jar) => $jar->setStatus(DocumentationStatus::STATUS_DELETING);

        $this->assertPushIsDeclined(self::CURRENT_URL, [$this->repositoryResponse(self::CURRENT_URL)]);

        $this->assertSame([self::FORMER_URL], $this->registeredUrls());
        $this->assertSame(DocumentationStatus::STATUS_DELETING, $this->jars[0]->getStatus());
    }

    public function testMoveByAnotherRequestDuringTheLookupIsAccepted(): void
    {
        $this->jars = [$this->buildJar(self::FORMER_URL, 'main', 'main'), $this->buildJar(self::FORMER_URL, '1.2.3', '1.2')];
        // The other request moves the package after the first version was refreshed here
        $refreshed = 0;
        $this->onRefresh = static function (DocumentationJar $jar) use (&$refreshed): void {
            if (++$refreshed > 1) {
                $jar->setRepositoryUrl(self::CURRENT_URL);
            }
        };

        $this->push(self::CURRENT_URL, [$this->repositoryResponse(self::CURRENT_URL), new Response(204)]);

        $this->assertSame([self::CURRENT_URL, self::CURRENT_URL], $this->registeredUrls());
        $this->assertSame([DocsRenderingHistoryStatus::TRIGGERED], $this->historyStatuses());
    }

    public function testMoveByAnotherRequestAfterTheRefreshIsAccepted(): void
    {
        $this->jars = [$this->buildJar(self::FORMER_URL, 'main', 'main')];
        // The database has no record with the former address anymore, the loaded entity still has it
        $this->onRefresh = function (DocumentationJar $jar): void {
            if ($this->movedByAnotherRequest) {
                $jar->setRepositoryUrl(self::CURRENT_URL);
            }
            $this->movedByAnotherRequest = true;
        };

        $this->push(self::CURRENT_URL, [$this->repositoryResponse(self::CURRENT_URL), new Response(204)]);

        $this->assertSame([self::CURRENT_URL], $this->registeredUrls());
    }

    public function testRenderingAgainUsesTheAddressOfAMoveInTheMeantime(): void
    {
        $this->jars = [$this->buildJar(self::FORMER_URL, 'main', 'main')];
        $this->onRefresh = static fn (DocumentationJar $jar) => $jar->setRepositoryUrl(self::CURRENT_URL);

        $buildInformation = $this->buildService([new Response(204)])->renderDocumentationByDocumentationJar($this->jars[0], HistoryEntryTrigger::WEB);

        $this->assertSame(self::CURRENT_URL, $buildInformation->repositoryUrl);
        $this->assertSame([self::CURRENT_URL], $this->registeredUrls());
    }

    public function testRegisteredAddressIsNotLookedUp(): void
    {
        $this->jars = [$this->buildJar(self::CURRENT_URL, 'main', 'main')];

        $this->push(self::CURRENT_URL, [new Response(204)]);

        $this->assertSame([DocsRenderingHistoryStatus::TRIGGERED], $this->historyStatuses());
        $this->assertSame('/repos/TYPO3-Documentation/t3docs-ci-deploy/dispatches', $this->githubRequests[0]['request']->getUri()->getPath());
    }

    public function testOnlyTheAddressChanges(): void
    {
        $this->jars = [$this->buildJar(self::FORMER_URL, 'main', 'main')->setApproved(false)->setStatus(DocumentationStatus::STATUS_AWAITING_APPROVAL)];

        $this->push(self::CURRENT_URL, [$this->repositoryResponse(self::CURRENT_URL)]);

        $this->assertSame([self::CURRENT_URL], $this->registeredUrls());
        $this->assertFalse($this->jars[0]->isApproved());
        $this->assertSame(DocumentationStatus::STATUS_AWAITING_APPROVAL, $this->jars[0]->getStatus());
        $this->assertSame('acme/ext', $this->jars[0]->getPackageName());
        $this->assertSame('ext', $this->jars[0]->getExtensionKey());
        $this->assertCount(1, $this->githubRequests, 'An unapproved repository must not be rendered.');
    }

    /**
     * @return \Iterator<string, array{string, string, array<Response|ConnectException>}>
     */
    public static function unprovenAddressDataProvider(): \Iterator
    {
        yield 'another repository uses the former name' => [self::FORMER_URL, self::CURRENT_URL, [self::repositoryResponse(self::FORMER_URL)]];
        yield 'repository was renamed to something else' => [self::FORMER_URL, self::CURRENT_URL, [self::repositoryResponse('https://github.com/other/ext.git')]];
        yield 'forged payload names the former address' => [self::CURRENT_URL, self::FORMER_URL, [self::repositoryResponse(self::CURRENT_URL)]];
        yield 'former repository is gone' => [self::FORMER_URL, self::CURRENT_URL, [new Response(404)]];
        yield 'rate limit' => [self::FORMER_URL, self::CURRENT_URL, [new Response(403)]];
        yield 'timeout' => [self::FORMER_URL, self::CURRENT_URL, [new ConnectException('timeout', new Request('GET', '/repos/former/ext'))]];
        yield 'answer is not json' => [self::FORMER_URL, self::CURRENT_URL, [new Response(200, [], '<html>')]];
        yield 'answer has no address' => [self::FORMER_URL, self::CURRENT_URL, [new Response(200, [], '{"private": false}')]];
        yield 'repository is private' => [self::FORMER_URL, self::CURRENT_URL, [self::repositoryResponse(self::CURRENT_URL, true)]];
        yield 'registered elsewhere' => ['https://gitlab.com/former/ext.git', self::CURRENT_URL, []];
        yield 'registered address with a query' => ['https://github.com/former/ext?x=.git', self::CURRENT_URL, []];
    }

    /**
     * @param array<Response|ConnectException> $githubResponses
     */
    #[DataProvider('unprovenAddressDataProvider')]
    public function testUnprovenAddressIsDeclined(string $registeredUrl, string $pushedUrl, array $githubResponses): void
    {
        $this->jars = [$this->buildJar($registeredUrl, 'main', 'main')];

        $this->assertPushIsDeclined($pushedUrl, $githubResponses);

        $this->assertSame([$registeredUrl], $this->registeredUrls());
        $this->assertCount(count($githubResponses), $this->githubRequests);
    }

    public function testBlacklistedFormerAddressIsDeclined(): void
    {
        $this->jars = [$this->buildJar(self::FORMER_URL, 'main', 'main')];

        $this->assertPushIsDeclined(self::CURRENT_URL, [], self::FORMER_URL);

        $this->assertSame([self::FORMER_URL], $this->registeredUrls());
        $this->assertCount(0, $this->githubRequests);
    }

    /**
     * @return \Iterator<string, array{int}>
     */
    public static function deletedStatusDataProvider(): \Iterator
    {
        yield 'deleting' => [DocumentationStatus::STATUS_DELETING];
        yield 'deleted' => [DocumentationStatus::STATUS_DELETED];
    }

    #[DataProvider('deletedStatusDataProvider')]
    public function testDeletedRegistrationIsDeclined(int $status): void
    {
        $this->jars = [
            $this->buildJar(self::FORMER_URL, 'main', 'main'),
            $this->buildJar(self::FORMER_URL, '1.2.3', '1.2')->setStatus($status),
        ];

        $this->assertPushIsDeclined(self::CURRENT_URL, []);

        $this->assertSame([self::FORMER_URL, self::FORMER_URL], $this->registeredUrls());
        $this->assertSame($status, $this->jars[1]->getStatus());
        $this->assertCount(0, $this->githubRequests);
    }

    public function testPackageWithSeveralAddressesIsDeclined(): void
    {
        $this->jars = [
            $this->buildJar(self::FORMER_URL, 'main', 'main'),
            $this->buildJar('https://github.com/other/ext.git', '1.2.3', '1.2'),
        ];

        $this->assertPushIsDeclined(self::CURRENT_URL, []);

        $this->assertSame([self::FORMER_URL, 'https://github.com/other/ext.git'], $this->registeredUrls());
        $this->assertCount(0, $this->githubRequests);
    }

    /**
     * @param array<Response|ConnectException> $githubResponses
     */
    private function assertPushIsDeclined(string $pushedUrl, array $githubResponses, ?string $blacklistedUrl = null): void
    {
        try {
            $this->push($pushedUrl, $githubResponses, $blacklistedUrl);
            $this->fail('The rendering request has to be declined.');
        } catch (DocumentationRenderingRequestDeclinedException $e) {
            $this->assertSame(1782294378, $e->getCode());
        }
        $this->assertSame([DocsRenderingHistoryStatus::PACKAGE_REGISTERED_WITH_DIFFERENT_REPOSITORY], $this->historyStatuses());
    }

    /**
     * @param array<Response|ConnectException> $githubResponses
     */
    private function push(string $pushedUrl, array $githubResponses, ?string $blacklistedUrl = null, string $packageName = 'acme/ext'): void
    {
        $this->buildService($githubResponses, $blacklistedUrl, $packageName)->requestDocumentationRendering(
            new PushEvent($pushedUrl, 'main', RepositoryUrlUtility::resolveComposerJsonUrl($pushedUrl, 'main'), '{}'),
            DocumentationRenderingTrigger::API
        );
    }

    /**
     * @param array<Response|ConnectException> $githubResponses
     */
    private function buildService(array $githubResponses, ?string $blacklistedUrl = null, string $packageName = 'acme/ext'): RenderDocumentationService
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof HistoryEntry) {
                $this->history[] = $entity;
            }
        });

        // Only a flushed change survives a refresh
        $store = fn (): array => array_map(static fn (DocumentationJar $jar): array => [$jar->getRepositoryUrl(), $jar->getPublicComposerJsonUrl()], $this->jars);
        $stored = $store();
        $entityManager->method('flush')->willReturnCallback(static function () use ($store, &$stored): void {
            $stored = $store();
        });
        $entityManager->method('refresh')->willReturnCallback(function (DocumentationJar $entity) use (&$stored): void {
            [$repositoryUrl, $composerJsonUrl] = $stored[array_search($entity, $this->jars, true)];
            $entity->setRepositoryUrl($repositoryUrl)->setPublicComposerJsonUrl($composerJsonUrl);
            if (null !== $this->onRefresh) {
                ($this->onRefresh)($entity);
            }
        });

        $jarRepository = $this->createStub(DocumentationJarRepository::class);
        $jarRepository->method('findBy')->willReturnCallback(fn (array $criteria): array => $this->findJars($criteria));
        $jarRepository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?DocumentationJar => $this->findJars($criteria)[0] ?? null);

        $domainRepository = $this->createStub(KnownRepositoryDomainRepository::class);
        $domainRepository->method('findOneBy')->willReturn(new KnownRepositoryDomain()->setDomain('raw.githubusercontent.com')->setStatus(RepositoryDomainStatus::ALLOWED));

        $blacklistRepository = $this->createStub(RepositoryBlacklistEntryRepository::class);
        $blacklistRepository->method('isBlacklisted')->willReturnCallback(static fn (string $url): bool => $url === $blacklistedUrl);

        $composerJson = json_encode([
            'name' => $packageName,
            'type' => 'typo3-cms-extension',
            'require' => ['typo3/cms-core' => '^13.4'],
            'extra' => ['typo3/cms' => ['extension-key' => 'ext']],
        ], JSON_THROW_ON_ERROR);

        $githubStack = HandlerStack::create(new MockHandler($githubResponses));
        $githubStack->push(Middleware::history($this->githubRequests), 'history');
        // The history has to see every hop of a redirect
        $githubStack->remove('allow_redirects');
        $githubStack->unshift(Middleware::redirect(), 'allow_redirects');

        return new RenderDocumentationService(
            new DocumentationBuildInformationService(
                '/tmp',
                'sub',
                $jarRepository,
                $domainRepository,
                $entityManager,
                $this->createStub(Filesystem::class),
                new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $composerJson)]))]),
                $this->createStub(SlackService::class),
                $this->createStub(MailService::class),
            ),
            new GithubService(
                '/tmp',
                new Client(['handler' => HandlerStack::create(new MockHandler())]),
                new Client(['handler' => $githubStack, 'base_uri' => 'https://api.github.com/']),
                new StrategyResolver([]),
                '',
            ),
            new HistoryService($entityManager),
            new NullLogger(),
            $this->createStub(DocumentationQuarantineService::class),
            $blacklistRepository,
            $this->createStub(MailService::class),
            $this->createStub(Security::class),
        );
    }

    /**
     * @return DocumentationJar[]
     */
    private function findJars(array $criteria): array
    {
        if ($this->movedByAnotherRequest && self::FORMER_URL === ($criteria['repositoryUrl'] ?? null)) {
            return [];
        }

        return array_values(array_filter($this->jars, static function (DocumentationJar $jar) use ($criteria): bool {
            foreach ($criteria as $property => $value) {
                if ($jar->{'get' . ucfirst((string) $property)}() !== $value) {
                    return false;
                }
            }

            return true;
        }));
    }

    private function buildJar(string $repositoryUrl, string $branch, string $targetBranchDirectory): DocumentationJar
    {
        return new DocumentationJar()
            ->setRepositoryUrl($repositoryUrl)
            ->setPublicComposerJsonUrl('https://raw.githubusercontent.com/former/ext/' . $branch . '/composer.json')
            ->setVendor('acme')
            ->setName('ext')
            ->setPackageName('acme/ext')
            ->setPackageType('typo3-cms-extension')
            ->setExtensionKey('ext')
            ->setBranch($branch)
            ->setTargetBranchDirectory($targetBranchDirectory)
            ->setTypeLong('extension')
            ->setTypeShort('p')
            ->setMinimumTypoVersion('13.4')
            ->setMaximumTypoVersion('13.4')
            ->setReRenderNeeded(false)
            ->setNew(false)
            ->setApproved(true)
            ->setStatus(DocumentationStatus::STATUS_RENDERED)
            ->setBuildKey('');
    }

    /**
     * @return string[]
     */
    private function registeredUrls(): array
    {
        return array_map(static fn (DocumentationJar $jar): string => $jar->getRepositoryUrl(), $this->jars);
    }

    /**
     * @return string[]
     */
    private function historyStatuses(): array
    {
        return array_map(static fn (HistoryEntry $entry): string => (string) $entry->getStatus(), $this->history);
    }

    private static function repositoryResponse(string $cloneUrl, bool $private = false): Response
    {
        return new Response(200, [], json_encode(['id' => 42, 'private' => $private, 'clone_url' => $cloneUrl], JSON_THROW_ON_ERROR));
    }
}
