<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Tests\Unit\Service;

use App\Entity\DocumentationQuarantine;
use App\Entity\HistoryEntry;
use App\Enum\DocsRenderingHistoryStatus;
use App\Enum\DocumentationRenderingTrigger;
use App\Exception\DocumentationRenderingRequestDeclinedException;
use App\Exception\UnknownComposerJsonUrlException;
use App\Extractor\PushEvent;
use App\Repository\RepositoryBlacklistEntryRepository;
use App\Service\DocumentationBuildInformationService;
use App\Service\DocumentationQuarantineService;
use App\Service\GithubService;
use App\Service\HistoryService;
use App\Service\MailService;
use App\Service\RenderDocumentationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;

final class RenderDocumentationServiceTest extends TestCase
{
    /**
     * The quarantined domain is what an admin later allowlists, so it has to be
     * the host the request was blocked on. That is the host of the composer.json
     * url, which for Github is never the host of the clone url.
     */
    public function testTheBlockedDomainIsHandedToTheQuarantine(): void
    {
        $pushEvent = new PushEvent(
            'https://github.com/acme/coolextension.git',
            'main',
            'https://raw.githubusercontent.com/acme/coolextension/main/composer.json',
            '{}'
        );

        $buildInformationService = $this->createStub(DocumentationBuildInformationService::class);
        $buildInformationService->method('fetchRemoteComposerJson')->willThrowException(
            new UnknownComposerJsonUrlException('', 1782290340, null, $pushEvent->getUrlToComposerFile(), 'raw.githubusercontent.com')
        );

        $lastHitDomain = null;
        $buildInformationService->method('updateLastHit')->willReturnCallback(
            static function (string $domain) use (&$lastHitDomain): void {
                $lastHitDomain = $domain;
            }
        );

        $quarantinedDomain = null;
        $quarantineService = $this->createStub(DocumentationQuarantineService::class);
        $quarantineService->method('isQuarantined')->willReturn(false);
        $quarantineService->method('quarantine')->willReturnCallback(
            static function (PushEvent $event, string $domain) use (&$quarantinedDomain): DocumentationQuarantine {
                $quarantinedDomain = $domain;

                return new DocumentationQuarantine();
            }
        );

        $subject = new RenderDocumentationService(
            $buildInformationService,
            $this->createStub(GithubService::class),
            new HistoryService($this->createStub(EntityManagerInterface::class)),
            new NullLogger(),
            $quarantineService,
            $this->createStub(RepositoryBlacklistEntryRepository::class),
            $this->createStub(MailService::class),
            $this->createStub(Security::class),
        );

        try {
            $subject->requestDocumentationRendering($pushEvent, DocumentationRenderingTrigger::API);
            $this->fail('An unknown domain has to decline the rendering request.');
        } catch (DocumentationRenderingRequestDeclinedException) {
            // expected, the assertions below are what this test is about
        }

        $this->assertSame('raw.githubusercontent.com', $quarantinedDomain, 'The quarantine has to record the host the request was blocked on.');
        $this->assertSame('raw.githubusercontent.com', $lastHitDomain, 'The last hit belongs to the domain row the check looks up.');
    }

    public static function foreignComposerJsonUrlDataProvider(): \Iterator
    {
        yield 'other repository' => ['https://raw.githubusercontent.com/other/coolextension/main/composer.json'];
        yield 'other version' => ['https://raw.githubusercontent.com/acme/coolextension/other/composer.json'];
    }

    /**
     * Both addresses come from separate fields of the payload. The owner check only
     * sees the repository, so the composer.json has to come from the same push.
     */
    #[DataProvider('foreignComposerJsonUrlDataProvider')]
    public function testComposerJsonOfAnotherPushIsDeclined(string $urlToComposerFile): void
    {
        $pushEvent = new PushEvent('https://github.com/acme/coolextension.git', 'main', $urlToComposerFile, '{}');

        $buildInformationService = $this->createMock(DocumentationBuildInformationService::class);
        $buildInformationService->expects($this->never())->method('fetchRemoteComposerJson');
        $buildInformationService->expects($this->never())->method('registerDocumentationRendering');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->once())->method('persist')->with($this->callback(
            static fn (HistoryEntry $historyEntry): bool => DocsRenderingHistoryStatus::INVALID_COMPOSER_JSON_URL === $historyEntry->getStatus()
        ));

        $subject = new RenderDocumentationService(
            $buildInformationService,
            $this->createStub(GithubService::class),
            new HistoryService($entityManager),
            new NullLogger(),
            $this->createStub(DocumentationQuarantineService::class),
            $this->createStub(RepositoryBlacklistEntryRepository::class),
            $this->createStub(MailService::class),
            $this->createStub(Security::class),
        );

        $this->expectException(DocumentationRenderingRequestDeclinedException::class);

        $subject->requestDocumentationRendering($pushEvent, DocumentationRenderingTrigger::API);
    }
}
