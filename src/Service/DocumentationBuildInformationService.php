<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Service;

use App\Entity\DocumentationJar;
use App\Entity\DocumentationQuarantine;
use App\Enum\DocumentationStatus;
use App\Exception\Composer\DocsComposerDependencyException;
use App\Exception\Composer\DocsComposerMissingValueException;
use App\Exception\ComposerJsonInvalidException;
use App\Exception\ComposerJsonNotFoundException;
use App\Exception\DisallowedComposerJsonUrlException;
use App\Exception\DocsPackageDoNotCareBranch as DocsPackageDoNotCareBranchAlias;
use App\Exception\DocsPackageRegisteredWithDifferentRepositoryException;
use App\Exception\InvalidComposerJsonUrlException;
use App\Exception\UnknownComposerJsonUrlException;
use App\Extractor\ComposerJson;
use App\Extractor\DeploymentInformation;
use App\Extractor\PushEvent;
use App\Repository\DocumentationJarRepository;
use App\Repository\KnownRepositoryDomainRepository;
use App\Utility\RepositoryUrlUtility;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * This service class generates a `source`-able file that contains some deployment-related
 * environment variables based on the push event it receives.
 */
readonly class DocumentationBuildInformationService
{
    private const array DELETION_STATUSES = [DocumentationStatus::STATUS_DELETING, DocumentationStatus::STATUS_DELETED];

    public function __construct(
        private string $privateDir,
        private string $subDir,
        private DocumentationJarRepository $documentationJarRepository,
        private KnownRepositoryDomainRepository $knownRepositoryDomainsRepository,
        private EntityManagerInterface $entityManager,
        private Filesystem $fileSystem,
        private ClientInterface $generalClient,
        private SlackService $slackService,
        private MailService $mailService,
    ) {
    }

    public function updateLastHit(string $domain): void
    {
        $knownRepositoryDomain = $this->knownRepositoryDomainsRepository->findOneBy(['domain' => $domain]);
        if (null !== $knownRepositoryDomain) {
            $knownRepositoryDomain->setLastHit(new \DateTime());
            $this->entityManager->persist($knownRepositoryDomain);
            $this->entityManager->flush();
        }
    }

    /**
     * Fetch composer.json from a remote repository to get more package information.
     *
     * @throws ComposerJsonNotFoundException
     * @throws ComposerJsonInvalidException
     */
    public function fetchRemoteComposerJson(string $path): array
    {
        $this->assertUrlToComposerFileIsSafe($path);

        try {
            // The url is only known to be safe until the first redirect, so every
            // hop has to pass the same check. Without this an open redirect on an
            // allowed domain would be enough to reach an arbitrary target.
            $response = $this->generalClient->request('GET', $path, [
                'allow_redirects' => [
                    'max' => 5,
                    'protocols' => ['http', 'https'],
                    'strict' => false,
                    'referer' => false,
                    'on_redirect' => function (RequestInterface $request, ResponseInterface $response, UriInterface $uri): void {
                        $this->assertUrlToComposerFileIsSafe((string) $uri);
                    },
                ],
            ]);
        } catch (GuzzleException $e) {
            throw new ComposerJsonNotFoundException($e->getMessage(), $e->getCode());
        }
        $statusCode = $response->getStatusCode();
        if (200 !== $statusCode) {
            throw new ComposerJsonNotFoundException('Fetching composer.json did not return HTTP 200', 1557489013);
        }
        try {
            $json = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ComposerJsonInvalidException('Decoding ' . $path . ' did not return an object. Invalid json syntax?', 1558022442, $e);
        }

        return $json;
    }

    public function getComposerJsonObject(array $composerJson): ComposerJson
    {
        return new ComposerJson($composerJson);
    }

    /**
     * Create main deployment information from push event. This object will later be sanitized using
     * other methods of that service and dumped to disk for bamboo to fetch it again.
     *
     * @throws ComposerJsonInvalidException
     * @throws DocsPackageDoNotCareBranchAlias
     * @throws DocsComposerDependencyException
     * @throws DocsComposerMissingValueException
     */
    public function generateBuildInformation(PushEvent $pushEvent, ComposerJson $composerJson): DeploymentInformation
    {
        $this->assertComposerJsonContainsNecessaryData($composerJson);

        return new DeploymentInformation(
            $composerJson->getName(),
            $composerJson->getType(),
            $composerJson->getExtensionKey(),
            $pushEvent->getRepositoryUrl(),
            $pushEvent->getUrlToComposerFile(),
            $pushEvent->getVersionString(),
            $composerJson->getMinimumTypoVersion(),
            $composerJson->getMaximumTypoVersion(),
            $this->privateDir,
            $this->subDir
        );
    }

    /**
     * Create main deployment information from DocumentationJar entity. This object will later be sanitized using
     * other methods of that service and dumped to disk for bamboo to fetch it again.
     *
     * @throws DocsPackageDoNotCareBranchAlias
     * @throws ComposerJsonInvalidException
     */
    public function generateBuildInformationFromDocumentationJar(DocumentationJar $documentationJar): DeploymentInformation
    {
        return new DeploymentInformation(
            $documentationJar->getPackageName(),
            $documentationJar->getPackageType(),
            $documentationJar->getExtensionKey() ?? '',
            $documentationJar->getRepositoryUrl(),
            $documentationJar->getPublicComposerJsonUrl(),
            $documentationJar->getBranch(),
            $documentationJar->getMinimumTypoVersion(),
            $documentationJar->getMaximumTypoVersion(),
            $this->privateDir,
            $this->subDir
        );
    }

    /**
     * /**
     * Verify the build request for a given vendor/package name and a given repository url is not
     * already registered with a different repository url.
     *
     * @throws DocsPackageRegisteredWithDifferentRepositoryException
     */
    public function assertBuildWasTriggeredByRepositoryOwner(DeploymentInformation $deploymentInformation): void
    {
        $records = $this->documentationJarRepository->findBy([
            'packageName' => $deploymentInformation->packageName,
        ]);
        foreach ($records as $record) {
            if ($record->getRepositoryUrl() !== $deploymentInformation->repositoryUrl) {
                throw new DocsPackageRegisteredWithDifferentRepositoryException($deploymentInformation->packageName, 'Package ' . $deploymentInformation->packageName . ' from repository ' . $deploymentInformation->repositoryUrl . ' is already registered for repository ' . $record->getRepositoryUrl(), 1553090750);
            }
        }
    }

    /**
     * Get the address a package is registered with, if it differs from the one of the build
     * request. Null if there is nothing to move: the package is unknown, the address is the
     * same, the package has more than one address or one of its versions is deleted.
     */
    public function getFormerRepositoryUrl(DeploymentInformation $deploymentInformation): ?string
    {
        $formerUrl = null;
        foreach ($this->documentationJarRepository->findBy(['packageName' => $deploymentInformation->packageName]) as $record) {
            if (in_array($record->getStatus(), self::DELETION_STATUSES, true)
                || $record->getRepositoryUrl() === $deploymentInformation->repositoryUrl
                || (null !== $formerUrl && $record->getRepositoryUrl() !== $formerUrl)
            ) {
                return null;
            }
            $formerUrl = $record->getRepositoryUrl();
        }

        return $formerUrl;
    }

    /**
     * Register everything known for the former address with the repository of the build request.
     * Approval and blacklist apply to an address, so all packages of the repository move
     * together. A package with a version in deletion stays and moves with a later push. A
     * package that is registered for the new address too also stays. The caller has to make
     * sure that it is the same repository.
     *
     * @return bool False if the registration was changed in the meantime
     */
    public function moveToRepository(DeploymentInformation $deploymentInformation, string $formerUrl): bool
    {
        // Asking GitHub takes time, a maintainer may have deleted or blacklisted the package since
        $records = $this->documentationJarRepository->findBy(['packageName' => $deploymentInformation->packageName]);
        array_map($this->refresh(...), $records);
        if ($this->getFormerRepositoryUrl($deploymentInformation) !== $formerUrl) {
            // Another request may have moved the package while its versions were refreshed
            array_map($this->refresh(...), $records);

            return false;
        }

        $newUrl = $deploymentInformation->repositoryUrl;
        $formerRecords = $this->documentationJarRepository->findBy(['repositoryUrl' => $formerUrl]);
        // A push for the new address would render a version in deletion again. All versions of its
        // package stay with it, because a package with two addresses is declined on every push.
        $recordsInDeletion = array_filter(
            $formerRecords,
            static fn (DocumentationJar $record): bool => in_array($record->getStatus(), self::DELETION_STATUSES, true)
        );
        $stayingPackages = array_map(
            static fn (DocumentationJar $record): string => $record->getPackageName(),
            [...$recordsInDeletion, ...$this->documentationJarRepository->findBy(['repositoryUrl' => $newUrl])]
        );
        foreach ($formerRecords as $record) {
            if (in_array($record->getPackageName(), $stayingPackages, true)) {
                continue;
            }
            $record->setRepositoryUrl($newUrl);
            $record->setPublicComposerJsonUrl(RepositoryUrlUtility::resolveComposerJsonUrl($newUrl, $record->getBranch()));
        }
        $this->entityManager->flush();
        // Another request may have moved the package before the records were loaded
        array_map($this->refresh(...), $records);

        return true;
    }

    public function refresh(DocumentationJar $documentationJar): void
    {
        $this->entityManager->refresh($documentationJar);
    }

    /**
     * Dump the deployment information file to disk to be fetched from bamboo later.
     */
    public function dumpDeploymentInformationFile(DeploymentInformation $deploymentInformation): void
    {
        $absoluteDumpFile = $deploymentInformation->absoluteDumpFile;
        $fileContent = '#!/bin/bash' . PHP_EOL;
        foreach ($deploymentInformation->toArray() as $property => $value) {
            $fileContent .= $property . '=' . $value . PHP_EOL;
        }
        $this->fileSystem->dumpFile($absoluteDumpFile, $fileContent);
    }

    /**
     * Add / update a db entry for this docs deployment.
     */
    public function registerDocumentationRendering(DeploymentInformation $deploymentInformation): DocumentationJar
    {
        $record = $this->documentationJarRepository->findOneBy([
            'repositoryUrl' => $deploymentInformation->repositoryUrl,
            'packageName' => $deploymentInformation->packageName,
            'targetBranchDirectory' => $deploymentInformation->targetBranchDirectory,
        ]);
        if ($record instanceof DocumentationJar) {
            // Update source branch if needed. This way, that db entry always hold the latest tag the
            // documentation was rendered from, e.g. if first target dir '5.7' was rendered from tag '5.7.1'
            // and later overridden by tag '5.7.2'
            if ($record->getBranch() !== $deploymentInformation->sourceBranch) {
                $record->setBranch($deploymentInformation->sourceBranch);
            }
            // Update typeLong and typeShort if these are empty (mostly migration purposes when this fields were added)
            if (empty($record->getTypeLong())) {
                $record->setTypeLong($deploymentInformation->typeLong);
            }
            if (empty($record->getTypeShort())) {
                $record->setTypeShort($deploymentInformation->typeShort);
            }
            if (empty($record->getExtensionKey()) || $record->getExtensionKey() !== $deploymentInformation->extensionKey) {
                $record->setExtensionKey($deploymentInformation->extensionKey);
            }
            if (empty($record->getPublicComposerJsonUrl())) {
                $record->setPublicComposerJsonUrl($deploymentInformation->publicComposerJsonUrl);
            }
            if (empty($record->getVendor())) {
                $record->setVendor($deploymentInformation->vendor);
            }
            if (empty($record->getName())) {
                $record->setName($deploymentInformation->name);
            }
            if (empty($record->getMinimumTypoVersion()) || $record->getMinimumTypoVersion() !== $deploymentInformation->minimumTypoVersion) {
                $record->setMinimumTypoVersion($deploymentInformation->minimumTypoVersion);
            }
            if (empty($record->getMaximumTypoVersion()) || $record->getMaximumTypoVersion() !== $deploymentInformation->maximumTypoVersion) {
                $record->setMaximumTypoVersion($deploymentInformation->maximumTypoVersion);
            }
            // status is not updated at this point, this is done later by controllers
            $this->entityManager->flush();
        } else {
            $this->entityManager->beginTransaction();
            try {
                // No entry, yet - create one
                $documentationJar = new DocumentationJar()
                    ->setRepositoryUrl($deploymentInformation->repositoryUrl)
                    ->setPublicComposerJsonUrl($deploymentInformation->publicComposerJsonUrl)
                    ->setVendor($deploymentInformation->vendor)
                    ->setName($deploymentInformation->name)
                    ->setPackageName($deploymentInformation->packageName)
                    ->setPackageType($deploymentInformation->packageType)
                    ->setExtensionKey($deploymentInformation->extensionKey)
                    ->setBranch($deploymentInformation->sourceBranch)
                    ->setTargetBranchDirectory($deploymentInformation->targetBranchDirectory)
                    ->setTypeLong($deploymentInformation->typeLong)
                    ->setTypeShort($deploymentInformation->typeShort)
                    ->setMinimumTypoVersion($deploymentInformation->minimumTypoVersion)
                    ->setMaximumTypoVersion($deploymentInformation->maximumTypoVersion)
                    ->setReRenderNeeded(false)
                    // Set a new record to 'rendered' for now, this will be updated by controllers later on
                    ->setStatus(DocumentationStatus::STATUS_RENDERED)
                    ->setBuildKey('');
                // Check if this repository is entirely new (aka, no branches at all known)
                // And mark it as new if needed
                $branchExists = $this->documentationJarRepository->findOneBy([
                    'repositoryUrl' => $deploymentInformation->repositoryUrl,
                    'packageName' => $deploymentInformation->packageName,
                ]);
                if (null === $branchExists) {
                    $documentationJar->setNew(true);
                    $documentationJar->setApproved(false);
                    $this->slackService->sendRepositoryDiscoveryMessage($documentationJar);
                } else {
                    $documentationJar->setNew(false);
                    $documentationJar->setApproved($branchExists->isApproved());
                }

                if (!$documentationJar->isApproved()) {
                    $documentationJar->setStatus(DocumentationStatus::STATUS_AWAITING_APPROVAL);
                }

                $this->entityManager->persist($documentationJar);
                $this->entityManager->flush();
                $this->entityManager->commit();
            } catch (\Exception $e) {
                $this->entityManager->rollback();

                // We ran into an exception, re-attempt to fetch an existing documentation jar
                $documentationJar = $this->documentationJarRepository->findOneBy([
                    'repositoryUrl' => $deploymentInformation->repositoryUrl,
                    'packageName' => $deploymentInformation->packageName,
                    'targetBranchDirectory' => $deploymentInformation->targetBranchDirectory,
                ]);

                // Still no result, something else went wrong
                if (null === $documentationJar) {
                    throw $e;
                }
            }

            $record = $documentationJar;
        }

        return $record;
    }

    public function update(DocumentationJar $documentationJar, callable $callback): void
    {
        $callback($documentationJar);
        $this->entityManager->flush();
    }

    public function updateReRenderNeeded(DocumentationJar $documentationJar, bool $reRenderNeeded): void
    {
        $documentationJar->setReRenderNeeded($reRenderNeeded);
        $this->entityManager->flush();
    }

    /**
     * @throws DocsComposerDependencyException
     */
    public function assertComposerJsonContainsNecessaryData(ComposerJson $composerJson): void
    {
        if (null === $composerJson->getCoreRequirement() && (str_contains($composerJson->getType(), 'typo3-cms') && 'typo3/cms-core' !== $composerJson->getName())) {
            throw new DocsComposerDependencyException('Dependency typo3/cms-core is missing', 1557310527);
        }
    }

    public function notifyAboutUnknownRepositoryDomain(DocumentationQuarantine $documentationQuarantine): void
    {
        $this->mailService->sendDomainQuarantinedEmailToAdmins($documentationQuarantine);
    }

    private function assertUrlToComposerFileIsSafe(string $url): void
    {
        $uri = new Uri($url);

        if (!in_array($uri->getScheme(), ['http', 'https'], true)) {
            throw new InvalidComposerJsonUrlException('URL to composer.json contains disallowed scheme', 1781613532, null, $url);
        }

        // The url is assembled from payload fields, so a '#' or a '?' inside one of
        // them can push the intended '…/composer.json' suffix out of the path and
        // leave an arbitrary endpoint on the same host. Every format this
        // application builds ends in that suffix, so require it.
        if (!str_ends_with($uri->getPath(), '/composer.json')) {
            throw new InvalidComposerJsonUrlException('URL to composer.json does not point to a composer.json', 1785816000, null, $url);
        }

        $normalizedHost = RepositoryUrlUtility::getNormalizedDomain($uri);
        $allowedRepositoryDomain = $this->knownRepositoryDomainsRepository->findOneBy([
            'domain' => $normalizedHost,
        ]);

        if (null === $allowedRepositoryDomain) {
            throw new UnknownComposerJsonUrlException(sprintf('Fetching the composer.json file from domain "%s" is not allowed.', $normalizedHost), 1782290340, null, $url, $normalizedHost);
        }

        if (!$allowedRepositoryDomain->isAllowed()) {
            throw new DisallowedComposerJsonUrlException(sprintf('Fetching the composer.json file from domain "%s" is not allowed.', $normalizedHost), 1782290351, null, $url, $normalizedHost);
        }
    }
}
