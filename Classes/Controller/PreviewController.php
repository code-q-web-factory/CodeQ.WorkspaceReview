<?php

declare(strict_types=1);

namespace CodeQ\WorkspaceReview\Controller;

/*
 * This file is part of the CodeQ.WorkspaceReview package.
 */

use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindClosestNodeFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Flow\Security\Context as SecurityContext;
use Neos\Flow\Security\Exception\AccessDeniedException;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\Service\UserService;
use Neos\Neos\FrontendRouting\Exception\NodeNotFoundException;
use Neos\Neos\Security\Authorization\ContentRepositoryAuthorizationService;
use Neos\Neos\View\FusionView;

/**
 * Renders a document for the visual compare, in the reviewed workspace or in
 * its base workspace. Root.fusion marks every content element with its node id
 * while this controller renders. The content cache stays off: the marked-up
 * output must never reach visitors, and a cached plain rendering has no marks.
 */
class PreviewController extends ActionController
{
    protected $defaultViewObjectName = FusionView::class;

    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    #[Flow\Inject]
    protected ContentRepositoryAuthorizationService $authorizationService;

    #[Flow\Inject]
    protected SecurityContext $securityContext;

    #[Flow\Inject]
    protected UserService $userService;

    #[Flow\InjectConfiguration(path: 'features.visualCompare')]
    protected bool $visualCompareEnabled = true;

    public function showAction(string $node): void
    {
        if (!$this->visualCompareEnabled) {
            $this->throwStatus(404);
        }
        $nodeAddress = NodeAddress::fromJsonString($node);
        $permissions = $this->authorizationService->getWorkspacePermissions(
            $nodeAddress->contentRepositoryId,
            $nodeAddress->workspaceName,
            $this->securityContext->getRoles(),
            $this->userService->getCurrentUser()?->getId(),
        );
        if (!$permissions->read) {
            throw new AccessDeniedException(sprintf('The current user may not read workspace "%s".', $nodeAddress->workspaceName->value), 1757600000);
        }

        $contentRepository = $this->contentRepositoryRegistry->get($nodeAddress->contentRepositoryId);
        // Hidden and deleted elements stay in the rendering so the review can mark them in place.
        $subgraph = $contentRepository->getContentGraph($nodeAddress->workspaceName)->getSubgraph(
            $nodeAddress->dimensionSpacePoint,
            VisibilityConstraints::createEmpty(),
        );
        $documentNode = $subgraph->findNodeById($nodeAddress->aggregateId);
        $siteNode = $documentNode === null
            ? null
            : $subgraph->findClosestNode($documentNode->aggregateId, FindClosestNodeFilter::create(nodeTypes: NodeTypeNameFactory::NAME_SITE));
        if ($documentNode === null || $siteNode === null) {
            throw new NodeNotFoundException(sprintf('Node "%s" cannot be rendered.', $nodeAddress->toJson()), 1757600001);
        }

        $this->response->setHttpHeader('Cache-Control', 'no-store');
        $this->view->setOption('enableContentCache', false);
        $this->view->assignMultiple([
            'value' => $documentNode,
            'site' => $siteNode,
        ]);
    }
}
