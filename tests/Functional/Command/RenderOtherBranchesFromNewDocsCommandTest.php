<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Tests\Functional\Command;

use App\Entity\DocumentationJar;
use App\Entity\KnownRepositoryDomain;
use App\Enum\DocumentationStatus;
use App\Enum\RepositoryDomainStatus;
use App\Repository\DocumentationJarRepository;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use T3G\LibTestHelper\Database\DatabasePrimer;

/**
 * Git reads https://github.com/acme/ and https://gitlab.com/acme/ from a temporary directory with local repositories.
 */
final class RenderOtherBranchesFromNewDocsCommandTest extends KernelTestCase
{
    use DatabasePrimer;

    private string $workspace;

    /**
     * @var list<string> Package name, source branch and target directory of each triggered rendering
     */
    private array $rendered = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->prime();

        $this->workspace = sys_get_temp_dir() . '/intercept-docs-' . bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->workspace);
        $_ENV['GIT_CONFIG_COUNT'] = '2';
        $_ENV['GIT_CONFIG_KEY_0'] = $_ENV['GIT_CONFIG_KEY_1'] = 'url.' . $this->workspace . '/.insteadOf';
        $_ENV['GIT_CONFIG_VALUE_0'] = 'https://github.com/acme/';
        $_ENV['GIT_CONFIG_VALUE_1'] = 'https://gitlab.com/acme/';

        $this->getEntityManager()->persist(
            new KnownRepositoryDomain()->setDomain('raw.githubusercontent.com')->setStatus(RepositoryDomainStatus::ALLOWED)
        );
        $this->getEntityManager()->flush();

        $generalClient = $this->createStub(Client::class);
        $generalClient->method('request')->willReturnCallback(
            // https://raw.githubusercontent.com/acme/{name}/{version}/composer.json
            static fn (string $method, string $url): Response => new Response(200, [], json_encode([
                'name' => 'acme/' . explode('/', $url)[4],
                'type' => 'typo3-cms-extension',
                'require' => ['typo3/cms-core' => '^14.3'],
            ], JSON_THROW_ON_ERROR))
        );
        self::getContainer()->set('guzzle.client.general', $generalClient);

        $githubClient = $this->createStub(Client::class);
        $githubClient->method('request')->willReturnCallback(
            function (string $method, string $url, array $options): Response {
                $payload = $options['json']['client_payload'];
                $this->rendered[] = $payload['name'] . ' ' . $payload['source_branch'] . ' ' . $payload['target_branch_directory'];

                return new Response(204);
            }
        );
        self::getContainer()->set('guzzle.client.github', $githubClient);
    }

    protected function tearDown(): void
    {
        unset(
            $_ENV['GIT_CONFIG_COUNT'],
            $_ENV['GIT_CONFIG_KEY_0'],
            $_ENV['GIT_CONFIG_KEY_1'],
            $_ENV['GIT_CONFIG_VALUE_0'],
            $_ENV['GIT_CONFIG_VALUE_1']
        );
        new Filesystem()->remove($this->workspace);

        parent::tearDown();
    }

    public static function branchWithDifferentTargetDirectoryDataProvider(): \Iterator
    {
        yield 'master' => ['master', 'main'];
        yield 'documentation-draft' => ['documentation-draft', 'draft'];
    }

    #[DataProvider('branchWithDifferentTargetDirectoryDataProvider')]
    public function testOnlyMissingVersionsAreRendered(string $branch, string $targetDirectory): void
    {
        $this->createRepository('ext', [$branch, 'v1.0.0']);
        $this->addNewRecord('ext', $branch, $targetDirectory);

        $this->executeCommand();

        $this->assertSame(['ext v1.0.0 1.0'], $this->rendered);
        $this->assertSame(['ext 1.0', 'ext ' . $targetDirectory], $this->getStoredVersions());
        $this->assertSame(0, $this->countNewRecords());
    }

    public function testTargetDirectoryOfAnotherPackageInTheRepositoryIsNotTakenAsExisting(): void
    {
        $this->createRepository('ext', ['main', 'v1.0.0']);
        $this->addNewRecord('ext', 'main', 'main');
        $this->addNewRecord('former', 'v1.0.0', '1.0', 'https://github.com/acme/ext.git', false);

        $this->executeCommand();

        $this->assertSame(['ext v1.0.0 1.0'], $this->rendered);
    }

    public static function brokenRepositoryDataProvider(): \Iterator
    {
        yield 'deleted repository' => ['https://github.com/acme/deleted.git'];
        yield 'domain that is not allowed' => ['https://gitlab.com/acme/broken.git'];
    }

    #[DataProvider('brokenRepositoryDataProvider')]
    public function testBrokenRepositoryDoesNotBlockTheOthers(string $repositoryUrl): void
    {
        $this->createRepository('broken', ['main', 'v1.0.0']);
        $this->addNewRecord('broken', 'main', 'main', $repositoryUrl);
        $this->createRepository('ext', ['main', 'v1.0.0']);
        $this->addNewRecord('ext', 'main', 'main');

        $this->executeCommand();

        $this->assertSame(['ext v1.0.0 1.0'], $this->rendered);
        $this->assertSame(1, $this->countNewRecords());
    }

    public function testBacklogIsSpreadOverSeveralRuns(): void
    {
        foreach (range(1, 6) as $number) {
            $this->createRepository('ext' . $number, ['main', 'v1.0.0']);
            $this->addNewRecord('ext' . $number, 'main', 'main');
        }

        $this->executeCommand();
        $this->assertCount(5, $this->rendered);
        $this->assertSame(1, $this->countNewRecords());

        $this->executeCommand();
        $this->assertCount(6, array_unique($this->rendered));
        $this->assertSame(0, $this->countNewRecords());
    }

    private function executeCommand(): void
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:docs-render-new'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
    }

    /**
     * @param list<string> $versions The first one is a branch, the others are tags
     */
    private function createRepository(string $name, array $versions): void
    {
        $repository = $this->workspace . '/' . $name . '.git';
        $this->git(['init', '--initial-branch=' . array_shift($versions), $repository], $this->workspace);
        $this->git(['-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '--allow-empty', '-m', 'first'], $repository);
        foreach ($versions as $tag) {
            $this->git(['tag', $tag], $repository);
        }
    }

    private function addNewRecord(string $name, string $branch, string $targetDirectory, ?string $repositoryUrl = null, bool $isNew = true): void
    {
        $this->getEntityManager()->persist(
            new DocumentationJar()
                ->setRepositoryUrl($repositoryUrl ?? 'https://github.com/acme/' . $name . '.git')
                ->setPublicComposerJsonUrl('https://raw.githubusercontent.com/acme/' . $name . '/' . $branch . '/composer.json')
                ->setVendor('acme')
                ->setName($name)
                ->setPackageName('acme/' . $name)
                ->setPackageType('typo3-cms-extension')
                ->setExtensionKey($name)
                ->setBranch($branch)
                ->setTargetBranchDirectory($targetDirectory)
                ->setTypeLong('extension')
                ->setTypeShort('p')
                ->setMinimumTypoVersion('14.3')
                ->setMaximumTypoVersion('14.3')
                ->setStatus(DocumentationStatus::STATUS_RENDERED)
                ->setBuildKey('')
                ->setReRenderNeeded(false)
                ->setNew($isNew)
                ->setApproved(true)
        );
        $this->getEntityManager()->flush();
    }

    /**
     * @return list<string> Package name and target directory of each record
     */
    private function getStoredVersions(): array
    {
        $versions = array_map(
            static fn (DocumentationJar $documentationJar): string => $documentationJar->getName() . ' ' . $documentationJar->getTargetBranchDirectory(),
            self::getContainer()->get(DocumentationJarRepository::class)->findAll()
        );
        sort($versions);

        return $versions;
    }

    private function countNewRecords(): int
    {
        return self::getContainer()->get(DocumentationJarRepository::class)->count(['new' => true]);
    }

    /**
     * @param list<string> $arguments
     */
    private function git(array $arguments, string $cwd): void
    {
        new Process(['git', ...$arguments], $cwd)->mustRun();
    }
}
