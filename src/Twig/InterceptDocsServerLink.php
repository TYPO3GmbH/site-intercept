<?php

declare(strict_types=1);

/*
 * This file is part of the package t3g/intercept.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace App\Twig;

use App\Service\DocsService;
use Twig\Attribute\AsTwigFilter;

/**
 * Twig filter that generates a link for a given documentation record.
 */
class InterceptDocsServerLink
{
    public function __construct(
        private readonly DocsService $docsService
    ) {
    }

    #[AsTwigFilter(name: 'intercept_docs_server_link', isSafe: ['html'])]
    public function render(string $value): string
    {
        $path = str_starts_with($value, '/') ? substr($value, 1) : $value;

        return $this->docsService->getDocsServer() . '/' . $path;
    }

    public function getName(): string
    {
        return 'intercept_docs_server_link';
    }
}
