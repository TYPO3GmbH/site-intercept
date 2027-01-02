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
use App\Extractor\BambooBuildTriggered;
use App\Extractor\DeploymentInformation;
use App\Repository\DocumentationJarRepository;
use App\Repository\KnownRepositoryDomainRepository;
use App\Service\DocumentationBuildInformationService;
use App\Service\DocumentationService;
use App\Service\GithubService;
use App\Service\MailService;
use App\Service\SlackService;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Reads the versions of a new repository from a local bare repository in a temporary directory.
 */
final class DocumentationServiceTest extends TestCase
{
    private string $workspace;
    private string $remote;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir() . '/intercept-docs-' . bin2hex(random_bytes(6));
        $this->remote = $this->workspace . '/remote.git';
        $seed = $this->workspace . '/seed';

        new Filesystem()->mkdir($this->workspace);
        $this->git(['init', '--bare', '--initial-branch=main', $this->remote], $this->workspace);
        $this->git(['clone', $this->remote, $seed], $this->workspace);
        $this->git(['-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '--allow-empty', '-m', 'first'], $seed);
        foreach (['v1.0.0', 'v2.0.0', 'v3.0.0'] as $tag) {
            $this->git(['tag', $tag], $seed);
        }
        $this->git(['push', '--tags', 'origin', 'HEAD:main'], $seed);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->workspace);
    }

    public function testMissingVersionsOfAnApprovedPackageAreRendered(): void
    {
        $rendered = $this->renderNewRepository(['main' => 'acme/ext', 'v1.0.0' => 'acme/ext', 'v2.0.0' => 'acme/ext', 'v3.0.0' => 'acme/ext']);

        $this->assertSame(['acme/ext 1.0', 'acme/ext 2.0', 'acme/ext 3.0'], $rendered);
    }

    public static function anotherPackageDataProvider(): \Iterator
    {
        yield 'other vendor and name' => ['other/package'];
        yield 'other vendor' => ['other/ext'];
        yield 'other name' => ['acme/other'];
    }

    #[DataProvider('anotherPackageDataProvider')]
    public function testVersionsOfAnotherPackageAreSkipped(string $anotherPackage): void
    {
        $rendered = $this->renderNewRepository(['main' => 'acme/ext', 'v1.0.0' => 'acme/ext', 'v2.0.0' => $anotherPackage, 'v3.0.0' => 'acme/ext']);

        $this->assertSame(['acme/ext 1.0', 'acme/ext 3.0'], $rendered);
    }

    /**
     * @param array<string, string> $packageNames Package name in the composer.json of each branch and tag
     *
     * @return list<string> Package name and target directory of each triggered rendering
     */
    private function renderNewRepository(array $packageNames): array
    {
        $approved = new DocumentationJar()
            ->setRepositoryUrl($this->remote)
            ->setPackageName('acme/ext')
            ->setBranch('main')
            ->setTargetBranchDirectory('main')
            ->setApproved(true)
            ->setNew(true);

        $documentationJarRepository = $this->createStub(DocumentationJarRepository::class);
        $documentationJarRepository->method('findBy')->willReturnCallback(
            static fn (array $criteria): array => 'main' === ($criteria['targetBranchDirectory'] ?? null) ? [$approved] : []
        );

        $buildInformationService = $this->getMockBuilder(DocumentationBuildInformationService::class)
            ->setConstructorArgs([
                '/tmp',
                'sub',
                $documentationJarRepository,
                $this->createStub(KnownRepositoryDomainRepository::class),
                $this->createStub(EntityManagerInterface::class),
                $this->createStub(Filesystem::class),
                $this->createStub(ClientInterface::class),
                $this->createStub(SlackService::class),
                $this->createStub(MailService::class),
            ])
            ->onlyMethods(['fetchRemoteComposerJson'])
            ->getMock();
        $buildInformationService->expects($this->exactly(count($packageNames)))->method('fetchRemoteComposerJson')->willReturnCallback(
            static function (string $url) use ($packageNames): array {
                foreach ($packageNames as $version => $packageName) {
                    if (str_ends_with($url, $version)) {
                        return ['name' => $packageName, 'type' => 'typo3-cms-extension', 'require' => ['typo3/cms-core' => '^14.3']];
                    }
                }
                self::fail('Unexpected url ' . $url);
            }
        );

        $rendered = [];
        $githubService = $this->createStub(GithubService::class);
        $githubService->method('triggerDocumentationPlan')->willReturnCallback(
            static function (DeploymentInformation $deploymentInformation) use (&$rendered): BambooBuildTriggered {
                $rendered[] = $deploymentInformation->packageName . ' ' . $deploymentInformation->targetBranchDirectory;

                return new BambooBuildTriggered('{"buildResultKey": "key"}');
            }
        );

        $stored = [];
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('persist')->willReturnCallback(
            static function (DocumentationJar $documentationJar) use (&$stored): void {
                $stored[] = $documentationJar->getPackageName() . ' ' . $documentationJar->getTargetBranchDirectory();
            }
        );

        new DocumentationService(
            $documentationJarRepository,
            $entityManager,
            $buildInformationService,
            $githubService,
            new NullLogger(),
            $this->createStub(SlackService::class),
        )->handleNewRepository($approved);

        $this->assertFalse($approved->isNew());
        $this->assertSame([...$rendered, 'acme/ext main'], $stored);

        return $rendered;
    }

    /**
     * @param list<string> $arguments
     */
    private function git(array $arguments, string $cwd): void
    {
        new Process(['git', ...$arguments], $cwd)->mustRun();
    }
}
