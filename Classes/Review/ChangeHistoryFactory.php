<?php

declare(strict_types=1);

namespace CodeQ\WorkspaceReview\Review;

/*
 * This file is part of the CodeQ.WorkspaceReview package.
 */

use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceFactoryDependencies;
use Neos\Flow\Annotations as Flow;
use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceFactoryInterface;

/**
 * @implements ContentRepositoryServiceFactoryInterface<ChangeHistory>
 */
#[Flow\Proxy(false)]
final class ChangeHistoryFactory implements ContentRepositoryServiceFactoryInterface
{
    public function build(ContentRepositoryServiceFactoryDependencies $serviceFactoryDependencies): ChangeHistory
    {
        return new ChangeHistory($serviceFactoryDependencies->eventStore);
    }
}
