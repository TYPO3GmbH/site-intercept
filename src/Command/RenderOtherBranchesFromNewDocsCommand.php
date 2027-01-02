<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Command;

use App\Exception\DisallowedComposerJsonUrlException;
use App\Exception\InvalidComposerJsonUrlException;
use App\Exception\UnknownComposerJsonUrlException;
use App\Repository\DocumentationJarRepository;
use App\Service\DocumentationService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

#[AsCommand(name: 'app:docs-render-new', description: 'Command to render missing branches from newly added repositories')]
class RenderOtherBranchesFromNewDocsCommand extends Command
{
    /**
     * Each package triggers a build for every version, so a backlog is spread over several runs.
     */
    private const int MAXIMUM_PACKAGES_PER_RUN = 5;

    public function __construct(
        private readonly DocumentationJarRepository $documentationJarRepository,
        private readonly DocumentationService $documentationService,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $newRepositories = $this->documentationJarRepository->findBy([
            'new' => true,
            'approved' => true,
        ]);

        if (0 === count($newRepositories)) {
            return Command::SUCCESS;
        }

        $handledPackages = 0;
        foreach ($newRepositories as $documentationJar) {
            try {
                $this->documentationService->handleNewRepository($documentationJar);
            } catch (
                ProcessFailedException|
                ProcessTimedOutException|
                InvalidComposerJsonUrlException|
                UnknownComposerJsonUrlException|
                DisallowedComposerJsonUrlException $e
            ) {
                // The record stays new and is tried again in the next run. It does not count
                // towards the limit, otherwise a few broken repositories would block all others
                $this->logger->warning('Cannot render missing versions: ' . $e->getMessage(), [
                    'type' => 'docsRendering',
                    'status' => 'commandFailed',
                    'triggeredBy' => 'CLI',
                    'exceptionCode' => $e->getCode(),
                    'exceptionMessage' => $e->getMessage(),
                    'repository' => $documentationJar->getRepositoryUrl(),
                    'package' => $documentationJar->getPackageName(),
                ]);
                continue;
            }

            ++$handledPackages;
            if (self::MAXIMUM_PACKAGES_PER_RUN === $handledPackages) {
                break;
            }
        }

        return Command::SUCCESS;
    }
}
