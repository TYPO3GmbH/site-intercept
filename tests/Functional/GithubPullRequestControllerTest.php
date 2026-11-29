<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Tests\Functional;

use App\Extractor\GitPushOutput;
use App\Service\LocalCoreGitService;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Redmine\Api\Issue;
use Redmine\Client\Client as RedmineClient;
use Redmine\Http\HttpClient;
use Redmine\Http\HttpFactory;
use Redmine\Http\Request;
use Redmine\Http\Response as RedmineResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use T3G\LibTestHelper\Request\AssertRequestTrait;
use T3G\LibTestHelper\Request\MockRequest;
use T3G\LibTestHelper\Request\RequestExpectation;
use T3G\LibTestHelper\Request\RequestPool;

final class GithubPullRequestControllerTest extends AbstractFunctionalWebTestCase
{
    use AssertRequestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
    }

    public function testPullRequestIsTransformed(): void
    {
        $generalClientRequestPool = new RequestPool(
            new RequestExpectation(
                'GET',
                'https://api.github.com/repos/psychomieze/TYPO3.CMS/issues/1',
                require __DIR__ . '/Fixtures/GithubPullRequestIssueDetailsResponse.php'
            ),
            new RequestExpectation(
                'GET',
                'https://api.github.com/users/psychomieze',
                require __DIR__ . '/Fixtures/GithubPullRequestUserDetailsResponse.php'
            ),
            new RequestExpectation(
                'GET',
                'https://github.com/psychomieze/TYPO3.CMS/pull/1.diff',
                require __DIR__ . '/Fixtures/GithubPullRequestPatchResponse.php'
            ),
            new RequestExpectation(
                'PATCH',
                'https://api.github.com/repos/psychomieze/TYPO3.CMS/pulls/1',
                new Response(SymfonyResponse::HTTP_OK)
            )->withPayload([
                'headers' => [
                    'Authorization' => 'token 4711',
                ],
                'json' => [
                    'state' => 'closed',
                ],
            ]),
            new RequestExpectation(
                'POST',
                'https://api.github.com/repos/psychomieze/TYPO3.CMS/issues/1/comments',
                new Response(SymfonyResponse::HTTP_OK)
            )->withPayload([
                'headers' => [
                    'Authorization' => 'token 4711',
                ],
                'json' => [
                    'body' => "Thank you for your contribution to TYPO3. We are using Gerrit Code Review for our contributions and took the liberty to convert your pull request to a review in our review system.\nYou can find your patch at: https://review.typo3.org/c/Packages/TYPO3.CMS/+/12345\nFor further information on how to contribute have a look at https://docs.typo3.org/typo3cms/ContributionWorkflowGuide/",
                ],
            ]),
            new RequestExpectation(
                'PUT',
                'https://api.github.com/repos/psychomieze/TYPO3.CMS/issues/1/lock',
                new Response(SymfonyResponse::HTTP_OK)
            )->withPayload([
                'headers' => [
                    'Authorization' => 'token 4711',
                ],
            ]),
        );
        $generalClient = $this->createMock(Client::class);
        $this->assertRequests($generalClient, $generalClientRequestPool);

        // The Redmine API classes are final, the issue API sends its request through the mocked HTTP client
        $forgeClient = $this->createMockForIntersectionOfInterfaces([RedmineClient::class, HttpClient::class]);
        $forgeClient->expects($this->once())->method('getApi')->with('issue')->willReturn(Issue::fromHttpClient($forgeClient));
        $forgeClient->expects($this->once())->method('request')->willReturnCallback(function (Request $request): RedmineResponse {
            $this->assertSame('POST', $request->getMethod());
            $this->assertSame('/issues.xml', $request->getPath());
            $issue = new \SimpleXMLElement($request->getContent());
            $this->assertSame('27', (string) $issue->project_id);
            $this->assertSame('4', (string) $issue->tracker_id);
            $this->assertSame('issue title', (string) $issue->subject);
            $this->assertSame("updated body\n\nThis issue was automatically created from https://github.com/psychomieze/TYPO3.CMS/pull/1", (string) $issue->description);
            $this->assertSame('4', (string) $issue->custom_fields->custom_field['id']);
            $this->assertSame('12', (string) $issue->custom_fields->custom_field->value);

            return HttpFactory::makeResponse(SymfonyResponse::HTTP_CREATED, 'application/xml', '<?xml version="1.0"?><issue><id>42</id></issue>');
        });

        $gitService = $this->createMock(LocalCoreGitService::class);
        $gitService->expects($this->once())->method('commitPatchAsUser');
        $gitService->expects($this->once())->method('pushToGerrit')->willReturn(new GitPushOutput('https://review.typo3.org/c/Packages/TYPO3.CMS/+/12345'));

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.general', $generalClient)
            ->withMock('redmine.client.forge', $forgeClient)
            ->withMock(LocalCoreGitService::class, $gitService)
            ->setHeaders([
                'x-hub-signature-256' => 'sha256=3ac11a43862e90936d0a83f4e6730a8826420db8f6e3cd9f776f225aefe2fd40',
            ])
            ->execute(require __DIR__ . '/Fixtures/GithubPullRequestGoodRequest.php');
        $this->assertSame(SymfonyResponse::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testPullRequestIsNotTransformed(): void
    {
        $generalClient = $this->createMock(Client::class);
        $generalClient->expects($this->never())->method('request');

        $response = new MockRequest($this->client)
            ->withMock('guzzle.client.general', $generalClient)
            ->setHeaders([
                'x-hub-signature-256' => 'sha256=7ec7a50231f4a1361e7704183ebcc544ea7b9b1f952ee2b6179833f71e937870',
            ])
            ->execute(require __DIR__ . '/Fixtures/GithubPullRequestBadRequest.php');
        $this->assertSame(SymfonyResponse::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
    }
}
