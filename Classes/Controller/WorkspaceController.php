<?php

declare(strict_types=1);

namespace CodeQ\WorkspaceReview\Controller;

/*
 * This file is part of the CodeQ.WorkspaceReview package.
 */

use CodeQ\WorkspaceReview\Review\ChangeHistory;
use CodeQ\WorkspaceReview\Review\ChangeHistoryFactory;
use CodeQ\WorkspaceReview\Review\ContentChangeRenderer;
use CodeQ\WorkspaceReview\Review\Labels;
use Neos\ContentRepository\Core\ContentRepository;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Dimension\ContentDimensionId;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindAncestorNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\Projection\ContentGraph\VisibilityConstraints;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\Workspace;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Routing\UriBuilder;
use Neos\Neos\Domain\Model\UserId;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\PendingChangesProjection\Change;
use Neos\Workspace\Ui\Controller\WorkspaceController as NeosWorkspaceController;

/**
 * Replaces the core workspace module controller (Objects.yaml) and only swaps
 * the review model: pages per site and dimension in page-tree order, changes in
 * page order, readable change entries and the URIs of the visual compare.
 */
class WorkspaceController extends NeosWorkspaceController
{
    #[Flow\Inject]
    protected ContentChangeRenderer $contentChangeRenderer;

    #[Flow\Inject]
    protected Labels $labels;

    #[Flow\InjectConfiguration(path: 'features.visualCompare', package: 'CodeQ.WorkspaceReview')]
    protected bool $visualCompareEnabled = true;

    /**
     * Sibling ids per subgraph and parent, the base of all page-order sorting.
     *
     * @var array<string, list<string>>
     */
    private array $childIdCache = [];

    /**
     * @var array<string, ?string>
     */
    private array $userLabelCache = [];

    /**
     * @return array<string, array{label: string, dimensions: array<string, array{label: string, pages: list<array<string, mixed>>}>}>
     */
    protected function computeSiteChanges(Workspace $selectedWorkspace, ContentRepository $contentRepository): array
    {
        $contentGraph = $contentRepository->getContentGraph($selectedWorkspace->workspaceName);
        $baseWorkspaceName = $selectedWorkspace->baseWorkspaceName;
        $baseContentGraph = $baseWorkspaceName === null ? null : $contentRepository->getContentGraph($baseWorkspaceName);

        $changeHistory = $this->contentRepositoryRegistry->buildService($contentRepository->id, new ChangeHistoryFactory());

        /** @var array<string, array<string, mixed>> $groups keyed by site name and dimension space point */
        $groups = [];
        /** @var list<array{string, string, int, Node, DimensionSpacePoint}> $undated changes whose time is read below */
        $undated = [];
        foreach ($this->getChangesFromWorkspace($selectedWorkspace, $contentRepository) as $change) {
            $dimensionSpacePoint = $this->dimensionSpacePointOf($change, $contentRepository, $selectedWorkspace->workspaceName);
            if ($dimensionSpacePoint === null) {
                continue;
            }
            $subgraph = $contentGraph->getSubgraph($dimensionSpacePoint, VisibilityConstraints::createEmpty());
            $node = $subgraph->findNodeById($change->nodeAggregateId);
            if ($node === null) {
                continue;
            }
            $baseSubgraph = $baseContentGraph?->getSubgraph($dimensionSpacePoint, VisibilityConstraints::createEmpty());

            // Document chain from the site down to the closest document.
            $documentChain = [];
            $siteNode = null;
            $lineage = [$node, ...iterator_to_array($subgraph->findAncestorNodes($node->aggregateId, FindAncestorNodesFilter::create()))];
            foreach ($lineage as $ancestor) {
                $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($ancestor->nodeTypeName);
                if ($nodeType?->isOfType(NodeTypeNameFactory::NAME_DOCUMENT)) {
                    array_unshift($documentChain, $ancestor);
                }
                if ($nodeType?->isOfType(NodeTypeNameFactory::NAME_SITE)) {
                    $siteNode = $ancestor;
                    break;
                }
            }
            if ($siteNode === null || $documentChain === []) {
                continue;
            }
            $documentNode = $documentChain[count($documentChain) - 1];

            $groupKey = ($siteNode->name?->value ?? $siteNode->aggregateId->value) . '|' . $dimensionSpacePoint->hash;
            $groups[$groupKey] ??= [
                'siteName' => $siteNode->name?->value ?? $siteNode->aggregateId->value,
                'siteLabel' => Labels::clean($this->nodeLabelGenerator->getLabel($siteNode)),
                'dimensionSpacePoint' => $dimensionSpacePoint,
                'subgraph' => $subgraph,
                'documents' => [],
                'chains' => [],
            ];

            $documentId = $documentNode->aggregateId->value;
            $groups[$groupKey]['chains'][$documentId] = $documentChain;
            $groups[$groupKey]['documents'][$documentId] ??= $this->documentItem(
                $documentNode,
                $documentChain,
                $selectedWorkspace,
                $contentRepository,
            );
            if ($documentNode->equals($node)) {
                $groups[$groupKey]['documents'][$documentId] = array_merge(
                    $groups[$groupKey]['documents'][$documentId],
                    ['isNew' => $change->created, 'isMoved' => $change->moved, 'isRemoved' => $change->deleted],
                );
            }

            $originalNode = $baseSubgraph?->findNodeById($node->aggregateId);
            $undated[] = [$groupKey, $documentId, count($groups[$groupKey]['documents'][$documentId]['changes']), $node, $dimensionSpacePoint];
            $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($node->nodeTypeName);
            $groups[$groupKey]['documents'][$documentId]['changes'][] = [
                'aggregateId' => $node->aggregateId->value,
                'label' => Labels::clean($this->nodeLabelGenerator->getLabel($node)),
                'typeLabel' => $this->contentChangeRenderer->nodeTypeLabel($nodeType, $node->nodeTypeName->value),
                'icon' => Labels::iconClass($nodeType?->getFullConfiguration()['ui']['icon'] ?? null),
                'isNew' => $change->created,
                'isMoved' => $change->moved,
                'isRemoved' => $change->deleted,
                'isHidden' => $this->contentChangeRenderer->isHidden($node),
                'pagePosition' => $this->positionPath($subgraph, $node, $documentNode->aggregateId),
                'contentChanges' => $this->contentChangeRenderer->render(
                    $node,
                    $originalNode,
                    $subgraph,
                    $baseSubgraph,
                    $contentRepository->getNodeTypeManager(),
                    $change->deleted,
                    $change->moved,
                ),
            ];
        }

        // Read in one pass after the loop, so the history stops once every change is dated.
        $lastChanges = $changeHistory->lastChanges(
            $selectedWorkspace->currentContentStreamId,
            array_map(static fn (array $item) => [$item[3]->aggregateId, $item[4]], $undated),
        );
        foreach ($undated as [$groupKey, $documentId, $index, $node, $dimensionSpacePoint]) {
            $lastChange = $this->lastChange($lastChanges[ChangeHistory::key($node->aggregateId, $dimensionSpacePoint)] ?? null, $node);
            $groups[$groupKey]['documents'][$documentId]['changes'][$index] += [
                'lastModified' => $this->formatDateTime($lastChange['timestamp'], true),
                'lastModifiedFull' => $this->formatDateTime($lastChange['timestamp'], false),
                'lastModifiedTimestamp' => (string)$lastChange['timestamp']->getTimestamp(),
                'lastModifiedBy' => $lastChange['user'],
            ];
        }

        $siteChanges = [];
        foreach ($groups as $group) {
            $siteChanges[$group['siteName']] ??= ['label' => $group['siteLabel'], 'dimensions' => []];
            $siteChanges[$group['siteName']]['dimensions'][$group['dimensionSpacePoint']->hash] = [
                'label' => $this->dimensionLabel($group['dimensionSpacePoint'], $contentRepository),
                'pages' => $this->pageTree($group, $contentRepository),
            ];
        }
        ksort($siteChanges);
        return $siteChanges;
    }

    /**
     * Changes without an origin (renamed or retyped aggregates) are shown in an
     * arbitrary dimension the aggregate occupies, as the core does.
     */
    private function dimensionSpacePointOf(Change $change, ContentRepository $contentRepository, WorkspaceName $workspaceName): ?DimensionSpacePoint
    {
        if ($change->originDimensionSpacePoint !== null) {
            return $change->originDimensionSpacePoint->toDimensionSpacePoint();
        }
        $nodeAggregate = $contentRepository->getContentGraph($workspaceName)->findNodeAggregateById($change->nodeAggregateId);
        $points = $nodeAggregate?->occupiedDimensionSpacePoints->getPoints() ?? [];
        $point = reset($points);
        return $point === false ? null : $point->toDimensionSpacePoint();
    }

    /**
     * @param list<Node> $documentChain
     * @return array<string, mixed>
     */
    private function documentItem(Node $documentNode, array $documentChain, Workspace $workspace, ContentRepository $contentRepository): array
    {
        $nodeTypeManager = $contentRepository->getNodeTypeManager();
        $address = NodeAddress::create(
            $contentRepository->id,
            $workspace->workspaceName,
            $documentNode->dimensionSpacePoint,
            $documentNode->aggregateId,
        );
        $breadcrumb = [];
        foreach ($documentChain as $ancestor) {
            $nodeType = $nodeTypeManager->getNodeType($ancestor->nodeTypeName);
            $breadcrumb[] = [
                'label' => Labels::clean($this->nodeLabelGenerator->getLabel($ancestor)),
                'icon' => Labels::iconClass($nodeType?->getFullConfiguration()['ui']['icon'] ?? null),
                'typeLabel' => $this->contentChangeRenderer->nodeTypeLabel($nodeType, $ancestor->nodeTypeName->value),
            ];
        }
        return [
            'aggregateId' => $documentNode->aggregateId->value,
            'nodeAddress' => $address->toJson(),
            'label' => Labels::clean($this->nodeLabelGenerator->getLabel($documentNode)),
            'breadcrumb' => $breadcrumb,
            'isNew' => false,
            'isMoved' => false,
            'isRemoved' => false,
            'isHidden' => $this->contentChangeRenderer->isHidden($documentNode),
            'previewUri' => $this->visualCompareEnabled ? $this->previewUri($address) : null,
            'livePreviewUri' => !$this->visualCompareEnabled || $workspace->baseWorkspaceName === null
                ? null
                : $this->previewUri(NodeAddress::create($contentRepository->id, $workspace->baseWorkspaceName, $documentNode->dimensionSpacePoint, $documentNode->aggregateId)),
            'changes' => [],
        ];
    }

    /**
     * Flattens the changed documents of one site and dimension into page-tree
     * order. Unchanged pages between the site and a changed page are listed
     * without a document, so the index reads as a tree.
     *
     * @param array<string, mixed> $group
     * @return list<array<string, mixed>>
     */
    private function pageTree(array $group, ContentRepository $contentRepository): array
    {
        /** @var ContentSubgraphInterface $subgraph */
        $subgraph = $group['subgraph'];
        $siteId = $group['chains'][array_key_first($group['chains'])][0]->aggregateId;
        $hash = $group['dimensionSpacePoint']->hash;

        $entries = [];
        foreach ($group['chains'] as $documentId => $chain) {
            foreach ($chain as $depth => $chainNode) {
                $id = $chainNode->aggregateId->value;
                $isChanged = isset($group['documents'][$id]);
                // The site itself is only listed when it carries changes.
                if (isset($entries[$id]) || ($depth === 0 && !$isChanged)) {
                    continue;
                }
                $document = null;
                if ($isChanged) {
                    $document = $group['documents'][$id];
                    usort($document['changes'], fn (array $a, array $b): int => $this->comparePositions($a['pagePosition'], $b['pagePosition']));
                    $document['signature'] = implode('|', array_map(
                        static fn (array $change): string => $change['aggregateId'] . '@' . $change['lastModifiedTimestamp'],
                        $document['changes'],
                    ));
                }
                $nodeType = $contentRepository->getNodeTypeManager()->getNodeType($chainNode->nodeTypeName);
                $entries[$id] = [
                    'aggregateId' => $id,
                    'anchor' => 'review-page-' . $id . '-' . $hash,
                    'label' => Labels::clean($this->nodeLabelGenerator->getLabel($chainNode)),
                    'icon' => Labels::iconClass($nodeType?->getFullConfiguration()['ui']['icon'] ?? null),
                    'depth' => $depth,
                    'position' => $this->positionPath($subgraph, $chainNode, $siteId),
                    'ancestorIds' => array_map(static fn (Node $ancestor): string => $ancestor->aggregateId->value, array_slice($chain, 0, $depth)),
                    'document' => $document,
                ];
            }
        }

        $entries = array_values($entries);
        usort($entries, fn (array $a, array $b): int => $this->comparePositions($a['position'], $b['position']));
        foreach ($entries as $index => $entry) {
            $entries[$index]['hasChildren'] = isset($entries[$index + 1]) && $entries[$index + 1]['depth'] > $entry['depth'];
        }
        return $entries;
    }

    /**
     * Sibling indices from the given ancestor down to the node; comparing two
     * such lists yields the order in which the nodes appear in the tree.
     *
     * @return list<int>
     */
    private function positionPath(ContentSubgraphInterface $subgraph, Node $node, NodeAggregateId $stopAt): array
    {
        $indices = [];
        $current = $node;
        while (!$current->aggregateId->equals($stopAt)) {
            $parent = $subgraph->findParentNode($current->aggregateId);
            if ($parent === null) {
                break;
            }
            $cacheKey = $subgraph->getWorkspaceName()->value . '|' . $subgraph->getDimensionSpacePoint()->hash . '|' . $parent->aggregateId->value;
            $this->childIdCache[$cacheKey] ??= array_map(
                static fn (Node $child): string => $child->aggregateId->value,
                iterator_to_array($subgraph->findChildNodes($parent->aggregateId, FindChildNodesFilter::create()), false),
            );
            $index = array_search($current->aggregateId->value, $this->childIdCache[$cacheKey], true);
            $indices[] = $index === false ? PHP_INT_MAX : $index;
            $current = $parent;
        }
        return array_reverse($indices);
    }

    /**
     * Lexicographic, so a deep element stays below its own container.
     *
     * @param list<int> $a
     * @param list<int> $b
     */
    private function comparePositions(array $a, array $b): int
    {
        $length = min(count($a), count($b));
        for ($i = 0; $i < $length; $i++) {
            if ($a[$i] !== $b[$i]) {
                return $a[$i] <=> $b[$i];
            }
        }
        return count($a) <=> count($b);
    }

    /**
     * The latest event on the node in this workspace; the node's own
     * timestamps are the fallback when no event can be read.
     *
     * @return array{timestamp: \DateTimeImmutable, user: ?string}
     */
    /**
     * @param array{timestamp: \DateTimeImmutable, userId: ?string}|null $change
     */
    private function lastChange(?array $change, Node $node): array
    {
        if ($change === null) {
            return ['timestamp' => $node->timestamps->lastModified ?? $node->timestamps->created, 'user' => null];
        }
        return ['timestamp' => $change['timestamp'], 'user' => $change['userId'] === null ? null : $this->userLabel($change['userId'])];
    }

    private function userLabel(string $userId): ?string
    {
        // Commands run from the CLI are recorded with this id instead of a user's.
        if ($userId === 'system') {
            return $this->labels->own('user.system');
        }
        if (!array_key_exists($userId, $this->userLabelCache)) {
            try {
                $user = $this->userService->findUserById(UserId::fromString($userId));
            } catch (\Throwable) {
                $user = null;
            }
            $this->userLabelCache[$userId] = $user === null ? null : Labels::clean((string)$user->getLabel());
        }
        return $this->userLabelCache[$userId];
    }

    /**
     * Timestamps are stored in UTC and shown in the server's timezone. With
     * $omitTodaysDate a change from today shows only its time.
     */
    private function formatDateTime(?\DateTimeImmutable $dateTime, bool $omitTodaysDate): ?string
    {
        if ($dateTime === null) {
            return null;
        }
        $local = $dateTime->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $isToday = $local->format('Y-m-d') === (new \DateTimeImmutable('now'))->format('Y-m-d');
        return $local->format($omitTodaysDate && $isToday ? 'H:i' : 'd.m.Y H:i');
    }

    private function dimensionLabel(DimensionSpacePoint $dimensionSpacePoint, ContentRepository $contentRepository): string
    {
        $labels = [];
        foreach ($dimensionSpacePoint->coordinates as $id => $coordinate) {
            $labels[] = $contentRepository->getContentDimensionSource()
                ->getDimension(new ContentDimensionId($id))
                ?->getValue($coordinate)
                ?->configuration['label'] ?? $coordinate;
        }
        return implode(', ', $labels);
    }

    /**
     * Built against the main request: module URIs would point into the module.
     */
    private function previewUri(NodeAddress $address): string
    {
        $uriBuilder = new UriBuilder();
        $uriBuilder->setRequest($this->request->getMainRequest());
        return $uriBuilder->reset()
            ->setCreateAbsoluteUri(false)
            ->uriFor('show', ['node' => $address->toJson()], 'Preview', 'CodeQ.WorkspaceReview');
    }
}
