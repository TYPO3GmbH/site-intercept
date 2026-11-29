<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Tests\Functional\Service;

use App\Entity\DocumentationJar;
use App\Service\SlackService;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SlackServiceTest extends KernelTestCase
{
    public function testSendRepositoryDiscoveryMessageContainsExpectedPayload(): void
    {
        $capturedPayload = null;

        $mockClient = $this->createMock(ClientInterface::class);
        $mockClient
            ->expects($this->once())
            ->method('request')
            ->with(
                'POST',
                'http://localhost/slack',
                $this->callback(static function (array $options) use (&$capturedPayload): bool {
                    $capturedPayload = $options['json'] ?? null;

                    return true;
                })
            )
            ->willReturn(new Response());

        self::getContainer()->set('guzzle.client.slack', $mockClient);

        $jar = new DocumentationJar();
        $jar->setVendor('acme');
        $jar->setName('my-extension');
        $jar->setPackageName('acme/my-extension');
        $jar->setRepositoryUrl('https://github.com/acme/my-extension.git');
        $jar->setTypeShort('p');
        $jar->setTargetBranchDirectory('main');

        $service = self::getContainer()->get(SlackService::class);
        $service->sendRepositoryDiscoveryMessage($jar);

        $this->assertNotNull($capturedPayload, 'Slack message payload was not captured');

        // Verify channel and identity
        $this->assertSame('#typo3-documentation', $capturedPayload['channel']);
        $this->assertSame('Intercept', $capturedPayload['username']);

        $attachment = $capturedPayload['attachments'][0];

        // Title should indicate awaiting approval
        $this->assertStringContainsString('awaiting approval', strtolower($attachment['title']));

        // Title link must point to deployments admin
        $this->assertSame('https://localhost/admin/docs/deployments', $attachment['title_link']);

        // Fallback must mention package and deployments URL
        $this->assertStringContainsString('acme/my-extension', (string) $attachment['fallback']);
        $this->assertStringContainsString('localhost/admin/docs/deployments', (string) $attachment['fallback']);

        // Text must mention the package
        $this->assertStringContainsString('acme/my-extension', (string) $attachment['text']);

        // Text must explain what happens next
        $this->assertStringContainsString('maintainer', strtolower($attachment['text']));
        $this->assertStringContainsString('volunteer', strtolower($attachment['text']));

        // Must contain the specific docs link for this package
        $this->assertStringContainsString('localhost/docs/p/acme/my-extension/main/en-us', (string) $attachment['text']);

        // Must link to deployments admin for maintainers
        $this->assertStringContainsString('localhost/admin/docs/deployments', (string) $attachment['text']);

        // Must link to webhook docs for extension authors
        $this->assertStringContainsString('localhost/docs/permalink/h2document:webhook', (string) $attachment['text']);

        // Footer must contain source link to SlackService.php on GitHub
        $this->assertStringContainsString('github.com/TYPO3GmbH/site-intercept', (string) $attachment['footer']);
        $this->assertStringContainsString('SlackService.php', (string) $attachment['footer']);

        // Every link target must be a bare URL, `<{https://…}|label>` is rendered verbatim by Slack
        foreach (['text', 'footer'] as $field) {
            preg_match_all('/<([^|>]*)\|[^>]*>/', $attachment[$field], $links);
            $this->assertNotEmpty($links[1], sprintf('No Slack link found in attachment field "%s"', $field));
            foreach ($links[1] as $target) {
                $this->assertMatchesRegularExpression('#^https?://\S+$#', $target);
            }
        }

        // Must opt into mrkdwn rendering for the text field
        $this->assertContains('text', $attachment['mrkdwn_in']);

        $this->assertStringContainsString('<https://github.com/acme/my-extension.git|:git:', (string) $attachment['text']);
    }
}
