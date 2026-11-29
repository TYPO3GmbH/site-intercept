<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Tests\Functional;

use App\Entity\DocumentationJar;
use App\Entity\KnownRepositoryDomain;
use App\Enum\DocumentationStatus;
use App\Enum\RepositoryDomainStatus;
use App\Extractor\DeploymentInformation;
use App\Repository\DocumentationJarRepository;
use App\Service\GithubService;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use T3G\LibTestHelper\Database\DatabasePrimer;
use T3G\LibTestHelper\Request\AssertRequestTrait;
use T3G\LibTestHelper\Request\MockRequest;
use T3G\LibTestHelper\Request\RequestExpectation;
use T3G\LibTestHelper\Request\RequestPool;

final class DocsRenderingControllerTest extends AbstractFunctionalWebTestCase
{
    use DatabasePrimer;
    use AssertRequestTrait;
    private DocumentationJarRepository $documentationJarRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->prime();
        $this->documentationJarRepository = $this->getEntityManager()->getRepository(DocumentationJar::class);

        ClockMock::register(DeploymentInformation::class);
        ClockMock::register(GithubService::class);
        ClockMock::withClockMock(155309515.6937);
    }

    public function testGithubBuildIsNotTriggeredWithUnknownDomain(): void
    {
        $githubClient = $this->createMock(Client::class);
        $githubClient->expects($this->never())->method('request');
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $generalClient = $this->createMock(Client::class);
        $generalClient->expects($this->never())->method('request');

        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->never())->method('request');

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequest.php');
        $this->assertSame(SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testGithubBuildIsNotTriggeredWithNewRepo(): void
    {
        $githubClient = $this->createMock(Client::class);
        $githubClient->expects($this->never())->method('request');
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $requestPool = new RequestPool(
            new RequestExpectation(
                'GET',
                'https://raw.githubusercontent.com/TYPO3-Documentation/TYPO3CMS-Reference-CoreApi/latest/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooGoodRequestComposer.json'))
            ),
        );
        $generalClient = $this->createMock(Client::class);
        $this->assertRequests($generalClient, $requestPool);

        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->once())->method('request')->with('POST', $this->anything())->willReturn(new Response(SymfonyResponse::HTTP_OK));

        $knownRepositoryDomain = new KnownRepositoryDomain()
            ->setDomain('raw.githubusercontent.com')
            ->setStatus(RepositoryDomainStatus::ALLOWED);
        $this->getEntityManager()->persist($knownRepositoryDomain);
        $this->getEntityManager()->flush();

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequest.php');
        $this->assertSame(SymfonyResponse::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testGithubBuildIsTriggered(): void
    {
        $githubClient = $this->createMock(Client::class);
        $githubClient
            ->expects($this->once())
            ->method('request')
            ->with('POST', '/repos/TYPO3-Documentation/t3docs-ci-deploy/dispatches', $this->anything())
            ->willReturn(new Response());
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $requestPool = new RequestPool(
            new RequestExpectation(
                'GET',
                'https://raw.githubusercontent.com/TYPO3-Documentation/TYPO3CMS-Reference-CoreApi/latest/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooGoodRequestComposer.json'))
            ),
        );
        $generalClient = $this->createMock(Client::class);
        $this->assertRequests($generalClient, $requestPool);

        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->once())->method('request')->with('POST', $this->anything())->willReturn(new Response(SymfonyResponse::HTTP_OK));

        $knownRepositoryDomain = new KnownRepositoryDomain()
            ->setDomain('raw.githubusercontent.com')
            ->setStatus(RepositoryDomainStatus::ALLOWED);
        $this->getEntityManager()->persist($knownRepositoryDomain);
        $this->getEntityManager()->flush();

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequest.php');
        $this->assertSame(SymfonyResponse::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());

        $this->rebootState();

        self::getContainer()->set('guzzle.client.github', $githubClient);

        $jar = $this->documentationJarRepository->findOneBy(['packageName' => 'johndoe/make-good']);
        $this->assertInstanceOf(DocumentationJar::class, $jar);
        $jar->setApproved(true);
        $this->getEntityManager()->persist($jar);
        $this->getEntityManager()->flush();

        $requestPool = new RequestPool(
            new RequestExpectation(
                'GET',
                'https://raw.githubusercontent.com/TYPO3-Documentation/TYPO3CMS-Reference-CoreApi/latest/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooGoodRequestComposer.json'))
            ),
        );
        $generalClient = $this->createMock(Client::class);
        $this->assertRequests($generalClient, $requestPool);

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequest.php');
        $this->assertSame(SymfonyResponse::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testGithubBuildForMultipleBranchesIsTriggered(): void
    {
        $githubClient = $this->createStub(Client::class);
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $requestPool = new RequestPool(
            new RequestExpectation(
                'GET',
                'https://bitbucket.org/pathfindermediagroup/eso-export-addon/raw/main/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooGoodMultiBranchRequestComposer.json'))
            ),
            new RequestExpectation(
                'GET',
                'https://bitbucket.org/pathfindermediagroup/eso-export-addon/raw/v1.1/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooGoodMultiBranchRequestComposer.json'))
            )
        );
        $generalClient = $this->createMock(Client::class);
        $this->assertRequests($generalClient, $requestPool);

        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->once())->method('request')->with('POST', $this->anything())->willReturn(new Response(SymfonyResponse::HTTP_OK));

        $knownRepositoryDomain = new KnownRepositoryDomain()
            ->setDomain('bitbucket.org')
            ->setStatus(RepositoryDomainStatus::ALLOWED);
        $this->getEntityManager()->persist($knownRepositoryDomain);
        $this->getEntityManager()->flush();

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequestMultiBranch.php');
        $this->assertSame(SymfonyResponse::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());

        $this->rebootState();

        self::getContainer()->set('guzzle.client.github', $githubClient);

        $jars = $this->documentationJarRepository->findBy(['packageName' => 'bla/yay']);
        foreach ($jars as $jar) {
            $jar->setApproved(true);
            $this->entityManager->persist($jar);
        }
        $this->entityManager->flush();

        $requestPool = new RequestPool(
            new RequestExpectation(
                'GET',
                'https://bitbucket.org/pathfindermediagroup/eso-export-addon/raw/main/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooGoodMultiBranchRequestComposer.json'))
            ),
            new RequestExpectation(
                'GET',
                'https://bitbucket.org/pathfindermediagroup/eso-export-addon/raw/v1.1/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooGoodMultiBranchRequestComposer.json'))
            )
        );
        $generalClient = $this->createMock(Client::class);
        $this->assertRequests($generalClient, $requestPool);

        $requestPool = new RequestPool(
            new RequestExpectation(
                'POST',
                '/repos/TYPO3-Documentation/t3docs-ci-deploy/dispatches',
                new Response(SymfonyResponse::HTTP_OK)
            ),
            new RequestExpectation(
                'POST',
                '/repos/TYPO3-Documentation/t3docs-ci-deploy/dispatches',
                new Response(SymfonyResponse::HTTP_OK)
            )
        );

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequestMultiBranch.php');
        $this->assertSame(SymfonyResponse::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * A repository whose documentation is complete when the hook is added pushes
     * no documentation changes, it must still be registered and await approval.
     */
    public function testGithubPushWithoutDocChangesRegistersNewRepo(): void
    {
        $githubClient = $this->createMock(Client::class);
        $githubClient->expects($this->never())->method('request');
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $requestPool = new RequestPool(
            new RequestExpectation(
                'GET',
                'https://raw.githubusercontent.com/TYPO3-Documentation/TYPO3CMS-Reference-CoreApi/latest/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooGoodRequestComposer.json'))
            ),
        );
        $generalClient = $this->createMock(Client::class);
        $this->assertRequests($generalClient, $requestPool);

        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->once())->method('request')->with('POST', $this->anything())->willReturn(new Response(SymfonyResponse::HTTP_OK));

        $knownRepositoryDomain = new KnownRepositoryDomain()
            ->setDomain('raw.githubusercontent.com')
            ->setStatus(RepositoryDomainStatus::ALLOWED);
        $this->getEntityManager()->persist($knownRepositoryDomain);
        $this->getEntityManager()->flush();

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequestNoDocsChanges.php');
        $this->assertSame(SymfonyResponse::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());

        $this->rebootState();

        $jar = $this->documentationJarRepository->findOneBy(['packageName' => 'johndoe/make-good']);
        $this->assertInstanceOf(DocumentationJar::class, $jar);
        $this->assertSame('https://github.com/TYPO3-Documentation/TYPO3CMS-Reference-CoreApi.git', $jar->getRepositoryUrl());
        $this->assertFalse($jar->isApproved());
        $this->assertSame(DocumentationStatus::STATUS_AWAITING_APPROVAL, $jar->getStatus());
    }

    public function testGithubPushWithoutDocChangesIsDroppedForKnownRepo(): void
    {
        $githubClient = $this->createMock(Client::class);
        $githubClient->expects($this->never())->method('request');
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $requestPool = new RequestPool(
            new RequestExpectation(
                'GET',
                'https://raw.githubusercontent.com/TYPO3-Documentation/TYPO3CMS-Reference-CoreApi/latest/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooGoodRequestComposer.json'))
            ),
        );
        $generalClient = $this->createMock(Client::class);
        $this->assertRequests($generalClient, $requestPool);

        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->once())->method('request')->with('POST', $this->anything())->willReturn(new Response(SymfonyResponse::HTTP_OK));

        $knownRepositoryDomain = new KnownRepositoryDomain()
            ->setDomain('raw.githubusercontent.com')
            ->setStatus(RepositoryDomainStatus::ALLOWED);
        $this->getEntityManager()->persist($knownRepositoryDomain);
        $this->getEntityManager()->flush();

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequest.php');
        $this->assertSame(SymfonyResponse::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());

        $this->rebootState();

        self::getContainer()->set('guzzle.client.github', $githubClient);

        $jar = $this->documentationJarRepository->findOneBy(['packageName' => 'johndoe/make-good']);
        $this->assertInstanceOf(DocumentationJar::class, $jar);
        $jar->setApproved(true);
        $this->getEntityManager()->persist($jar);
        $this->getEntityManager()->flush();

        // The push is dropped before composer.json is fetched
        $generalClient = $this->createMock(Client::class);
        $generalClient->expects($this->never())->method('request');

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequestNoDocsChanges.php');
        $this->assertSame(SymfonyResponse::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testGithubBuildIsNotTriggered(): void
    {
        $githubClient = $this->createMock(Client::class);
        $githubClient->expects($this->never())->method('request');
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->never())->method('request')->with('POST', $this->anything());

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooBadRequest.php');
        $this->assertSame(SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testGithubBuildIsNotTriggeredDueToMissingDependency(): void
    {
        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->never())->method('request')->with('POST', $this->anything());

        $requestPool = new RequestPool(
            new RequestExpectation(
                'GET',
                'https://raw.githubusercontent.com/TYPO3-Documentation/TYPO3CMS-Reference-CoreApi/latest/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooBadRequestComposerWithoutDependency.json'))
            ),
        );
        $generalClient = $this->createMock(Client::class);
        $this->assertRequests($generalClient, $requestPool);

        $knownRepositoryDomain = new KnownRepositoryDomain()
            ->setDomain('raw.githubusercontent.com')
            ->setStatus(RepositoryDomainStatus::ALLOWED);
        $this->getEntityManager()->persist($knownRepositoryDomain);
        $this->getEntityManager()->flush();

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequest.php');

        $this->assertSame('Dependencies are not fulfilled. See https://intercept.typo3.com for more information.', $response->getContent());
        $this->assertSame(SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * cms-core can not require cms-core in its composer.json.
     */
    public function testGithubBuildIsTriggeredForPackageThatCanNotRequireItself(): void
    {
        $githubClient = $this->createMock(Client::class);
        $githubClient
            ->expects($this->once())
            ->method('request')
            ->with('POST', '/repos/TYPO3-Documentation/t3docs-ci-deploy/dispatches', $this->anything())
            ->willReturn(new Response());
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->once())->method('request')->with('POST', $this->anything())->willReturn(new Response(SymfonyResponse::HTTP_OK, [], ''));

        $requestPool = new RequestPool(
            new RequestExpectation(
                'GET',
                'https://raw.githubusercontent.com/TYPO3-Documentation/TYPO3CMS-Reference-CoreApi/latest/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooGoodRequestComposerWithoutDependencyForSamePackage.json'))
            ),
        );
        $generalClient = $this->createMock(Client::class);
        $this->assertRequests($generalClient, $requestPool);

        $knownRepositoryDomain = new KnownRepositoryDomain()
            ->setDomain('raw.githubusercontent.com')
            ->setStatus(RepositoryDomainStatus::ALLOWED);
        $this->getEntityManager()->persist($knownRepositoryDomain);
        $this->getEntityManager()->flush();

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequest.php');

        $this->assertSame(SymfonyResponse::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());

        $this->rebootState();

        self::getContainer()->set('guzzle.client.github', $githubClient);

        $jar = $this->documentationJarRepository->findOneBy(['packageName' => 'typo3/cms-core']);
        $this->assertInstanceOf(DocumentationJar::class, $jar);
        $jar->setApproved(true);
        $this->getEntityManager()->persist($jar);
        $this->getEntityManager()->flush();

        $requestPool = new RequestPool(
            new RequestExpectation(
                'GET',
                'https://raw.githubusercontent.com/TYPO3-Documentation/TYPO3CMS-Reference-CoreApi/latest/composer.json',
                new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__ . '/Fixtures/DocsToBambooGoodRequestComposerWithoutDependencyForSamePackage.json'))
            ),
        );
        $generalClient = $this->createMock(Client::class);
        $this->assertRequests($generalClient, $requestPool);

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->withMock('guzzle.client.general', $generalClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGoodRequest.php');

        $this->assertSame(SymfonyResponse::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testGithubBuildIsNotTriggeredDueToDeletedBranch(): void
    {
        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->never())->method('request')->with('POST', $this->anything());

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGithubDeletedBranchRequest.php');

        $this->assertSame('The branch in this push event has been deleted.', $response->getContent());
        $this->assertSame(SymfonyResponse::HTTP_NOT_FOUND, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testForgejoBuildIsNotTriggeredDueToDeletedTag(): void
    {
        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->never())->method('request')->with('POST', $this->anything());

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooForgejoDeletedTagRequest.php');

        $this->assertSame('The branch in this push event has been deleted.', $response->getContent());
        $this->assertSame(SymfonyResponse::HTTP_NOT_FOUND, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testGithubPingIsHandled(): void
    {
        $slackClient = $this->createMock(Client::class);
        $slackClient->expects($this->never())->method('request')->with('POST', $this->anything());

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.slack', $slackClient)
            ->execute(require __DIR__ . '/Fixtures/DocsToBambooGithubPingRequest.php');

        $this->assertSame(SymfonyResponse::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStringContainsString('github ping', (string) $response->getContent());
    }
}
