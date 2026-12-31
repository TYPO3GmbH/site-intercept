<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Tests\Functional\AdminInterface\Docs;

use App\Entity\RepositoryBlacklistEntry;
use App\Extractor\DeploymentInformation;
use App\Service\GithubService;
use App\Tests\Functional\AbstractFunctionalWebTestCase;
use App\Tests\Functional\Fixtures\AdminInterface\Docs\DeploymentsControllerTestData;
use GuzzleHttp\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response;
use T3G\LibTestHelper\Database\DatabasePrimer;
use T3G\LibTestHelper\Request\MockRequest;

final class DeploymentsControllerTest extends AbstractFunctionalWebTestCase
{
    use DatabasePrimer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->prime();
        new DeploymentsControllerTestData()->load(
            self::$kernel->getContainer()->get('doctrine')->getManager()
        );

        ClockMock::register(DeploymentInformation::class);
        ClockMock::register(GithubService::class);
        ClockMock::withClockMock(155309515.6937);
    }

    public function testIndexRenderTableWithEntries(): void
    {
        $this->logInAsDocumentationMaintainer($this->client);
        $this->client->request('GET', '/admin/docs/deployments');
        $content = $this->client->getResponse()->getContent();
        $this->assertStringContainsString('<table class="datatable-table">', (string) $content);
        $this->assertStringContainsString('typo3/docs-homepage', (string) $content);
    }

    public function testDeleteRenderTableEntries(): void
    {
        $githubClient = $this->createMock(Client::class);
        $githubClient
            ->expects($this->once())
            ->method('request')
            ->with('POST', '/repos/TYPO3-Documentation/t3docs-ci-deploy/dispatches', $this->anything());
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $this->logInAsDocumentationMaintainer($this->client);

        $response = new MockRequest($this->client)
            ->setMethod('GET')
            ->setEndPoint('/admin/docs/deployments')
            ->execute();
        $this->assertStringContainsString('typo3/docs-homepage', (string) $response->getContent());

        $response = new MockRequest($this->client)
            ->setMethod('DELETE')
            ->setEndPoint('/admin/docs/deployments/delete/1')
            ->setBody([
                'delete_deployment' => [
                    'delete' => '',
                ],
            ])
            ->execute();
        $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode(), (string) $response->getContent());

        $this->logInAsDocumentationMaintainer($this->client);

        $response = new MockRequest($this->client)
            ->setMethod('GET')
            ->setEndPoint('/admin/docs/deployments')
            ->execute();
        $this->assertStringContainsString('Deleting', (string) $response->getContent());
    }

    public function testApproveEntry(): void
    {
        $githubClient = $this->createMock(Client::class);
        $githubClient
            ->expects($this->once())
            ->method('request')
            ->with('POST', '/repos/TYPO3-Documentation/t3docs-ci-deploy/dispatches', $this->anything());
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $this->logInAsDocumentationMaintainer($this->client);

        $response = new MockRequest($this->client)
            ->setMethod('GET')
            ->setEndPoint('/admin/docs/deployments')
            ->execute();
        $this->assertStringContainsString('Approve documentation', (string) $response->getContent());

        $response = $this->pressButton($response, 'Approve documentation');
        $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode(), (string) $response->getContent());

        $this->logInAsDocumentationMaintainer($this->client);

        $response = new MockRequest($this->client)
            ->setMethod('GET')
            ->setEndPoint('/admin/docs/deployments')
            ->execute();
        $this->assertStringNotContainsString('Approve documentation', (string) $response->getContent());
    }

    public function testRenderEntry(): void
    {
        $githubClient = $this->createMock(Client::class);
        $githubClient
            ->expects($this->once())
            ->method('request')
            ->with('POST', '/repos/TYPO3-Documentation/t3docs-ci-deploy/dispatches', $this->anything());
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $this->logInAsDocumentationMaintainer($this->client);

        $response = $this->requestPage('/admin/docs/deployments');
        $response = $this->pressButton($response, 'Re-render documentation');
        $this->assertSame('/admin/docs/deployments', $response->headers->get('Location'));
    }

    public function testBlacklistEntryAndDeleteBlacklistEntry(): void
    {
        $this->logInAsDocumentationMaintainer($this->client);

        $response = $this->requestPage('/admin/docs/deployments');
        $response = $this->pressButton($response, 'Blacklist repository');
        $this->assertSame('/admin/docs/deployments', $response->headers->get('Location'));

        $response = $this->requestPage('/admin/docs/deployments/blacklist');
        $this->assertStringContainsString('https://github.com/georgringer/news.git', (string) $response->getContent());

        $response = $this->pressButton($response, 'Delete');
        $this->assertSame('/admin/docs/deployments/blacklist', $response->headers->get('Location'));

        $response = $this->requestPage('/admin/docs/deployments/blacklist');
        $this->assertStringNotContainsString('https://github.com/georgringer/news.git', (string) $response->getContent());
    }

    public function testResetStatus(): void
    {
        $this->logInAsAdmin($this->client);

        $response = $this->requestPage('/admin/docs/deployments');
        $this->assertStringContainsString('Reset rendering status', (string) $response->getContent());

        $response = $this->pressButton($response, 'Reset rendering status');
        $this->assertSame('/admin/docs/deployments', $response->headers->get('Location'));

        $response = $this->requestPage('/admin/docs/deployments');
        $this->assertStringNotContainsString('Reset rendering status', (string) $response->getContent());
    }

    public static function actionDataProvider(): \Generator
    {
        yield 'approve' => ['/admin/docs/deployments/approve/10'];
        yield 'render' => ['/admin/docs/render?documentation=1'];
        yield 'reset' => ['/admin/docs/deployments/reset/5'];
        yield 'blacklist' => ['/admin/docs/deployments/blacklist/10'];
        yield 'delete blacklist entry' => ['/admin/docs/deployments/blacklist/delete/1'];
    }

    #[DataProvider('actionDataProvider')]
    public function testActionIsNotAvailableWithGet(string $url): void
    {
        $this->logInAsAdmin($this->client);

        $response = $this->requestPage($url);
        $this->assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $response->getStatusCode());
    }

    #[DataProvider('actionDataProvider')]
    public function testActionWithoutValidTokenIsDeclined(string $url): void
    {
        $githubClient = $this->createMock(Client::class);
        $githubClient->expects($this->never())->method('request');
        self::getContainer()->set('guzzle.client.github', $githubClient);

        $entityManager = self::getContainer()->get('doctrine')->getManager();
        $entityManager->persist(new RepositoryBlacklistEntry()->setRepositoryUrl('https://github.com/acme/blacklisted.git'));
        $entityManager->flush();
        $before = $this->fetchStoredData();

        $this->logInAsAdmin($this->client);
        new MockRequest($this->client)
            ->setMethod('POST')
            ->setEndPoint($url)
            ->setBody(['_token' => 'invalid'])
            ->execute();

        $this->assertSame($before, $this->fetchStoredData());
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function fetchStoredData(): array
    {
        $connection = self::getContainer()->get('doctrine')->getConnection();

        return [
            'documentations' => $connection->fetchAllAssociative('SELECT * FROM documentation_jar ORDER BY id'),
            'blacklist' => $connection->fetchAllAssociative('SELECT * FROM repository_blacklist_entry ORDER BY id'),
        ];
    }

    private function requestPage(string $url): Response
    {
        return new MockRequest($this->client)
            ->setMethod('GET')
            ->setEndPoint($url)
            ->execute();
    }

    private function pressButton(Response $response, string $title): Response
    {
        $form = new Crawler((string) $response->getContent(), 'http://localhost/')->filter('button[title="' . $title . '"]')->form();

        return new MockRequest($this->client)
            ->setMethod($form->getMethod())
            ->setEndPoint(substr($form->getUri(), strlen('http://localhost')))
            ->setBody($form->getPhpValues())
            ->execute();
    }
}
