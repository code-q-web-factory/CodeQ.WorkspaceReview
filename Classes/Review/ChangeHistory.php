<?php

declare(strict_types=1);

namespace CodeQ\WorkspaceReview\Review;

/*
 * This file is part of the CodeQ.WorkspaceReview package.
 */

use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\EventStore\InitiatingEventMetadata;
use Neos\ContentRepository\Core\Factory\ContentRepositoryServiceInterface;
use Neos\ContentRepository\Core\Feature\ContentStreamEventStreamName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\EventStore\EventStoreInterface;
use Neos\EventStore\Model\Event\SequenceNumber;
use Neos\Flow\Annotations as Flow;

/**
 * When and by whom each node of a workspace was last changed, read from the
 * events of its content stream. The node's own timestamps miss moves, hiding
 * and removal, and an event's "recordedAt" is reset by every rebase; the
 * initiating metadata survives both.
 *
 * The payload format of the events is internal to the content repository, so
 * anything unreadable is skipped and the caller falls back to the node.
 */
#[Flow\Proxy(false)]
final class ChangeHistory implements ContentRepositoryServiceInterface
{
    /**
     * Dimension coordinates of an event, by the payload keys that name them.
     */
    private const SINGLE_POINT_KEYS = ['originDimensionSpacePoint', 'sourceOrigin', 'generalizationOrigin', 'peerOrigin', 'specializationOrigin'];
    private const POINT_SET_KEYS = ['affectedDimensionSpacePoints', 'affectedCoveredDimensionSpacePoints', 'affectedOccupiedDimensionSpacePoints', 'affectedSourceOriginDimensionSpacePoints', 'coveredDimensionSpacePoints'];

    /**
     * @param int $batchSize events per query; the store loads a whole query into memory
     */
    public function __construct(
        private readonly EventStoreInterface $eventStore,
        private readonly int $batchSize = 500,
    ) {
    }

    public static function key(NodeAggregateId $nodeAggregateId, DimensionSpacePoint $dimensionSpacePoint): string
    {
        return $nodeAggregateId->value . '@' . $dimensionSpacePoint->hash;
    }

    /**
     * The latest change of each given node in its dimension. The stream is read
     * from its end and only until every node is found.
     *
     * @param iterable<array{NodeAggregateId, DimensionSpacePoint}> $nodes
     * @return array<string, array{timestamp: \DateTimeImmutable, userId: ?string}> keyed by {@see self::key()}
     */
    public function lastChanges(ContentStreamId $contentStreamId, iterable $nodes): array
    {
        /** @var array<string, array<string, true>> $pending dimension space point hashes by node */
        $pending = [];
        $remaining = 0;
        foreach ($nodes as [$nodeAggregateId, $dimensionSpacePoint]) {
            if (!isset($pending[$nodeAggregateId->value][$dimensionSpacePoint->hash])) {
                $pending[$nodeAggregateId->value][$dimensionSpacePoint->hash] = true;
                $remaining++;
            }
        }

        $found = [];
        try {
            $stream = $this->eventStore->load(ContentStreamEventStreamName::fromContentStreamId($contentStreamId)->getEventStreamName())->backwards();
            $before = null;
            while ($remaining > 0) {
                $page = ($before === null ? $stream : $stream->withMaximumSequenceNumber($before))->limit($this->batchSize);
                $count = 0;
                $last = null;
                foreach ($page as $envelope) {
                    $count++;
                    $last = $envelope->sequenceNumber->value;
                    $payload = json_decode($envelope->event->data->value, true);
                    $nodeId = is_array($payload) ? ($payload['nodeAggregateId'] ?? null) : null;
                    if (!is_string($nodeId) || !isset($pending[$nodeId])) {
                        continue;
                    }
                    $metadata = $envelope->event->metadata;
                    $timestamp = $metadata === null ? null : InitiatingEventMetadata::getInitiatingTimestamp($metadata);
                    if ($timestamp === null) {
                        continue;
                    }
                    $userId = $metadata->get(InitiatingEventMetadata::INITIATING_USER_ID);
                    $points = self::dimensionSpacePointHashes($payload);
                    foreach (array_keys($pending[$nodeId]) as $hash) {
                        if ($points !== null && !in_array($hash, $points, true)) {
                            continue;
                        }
                        $found[$nodeId . '@' . $hash] = ['timestamp' => $timestamp, 'userId' => is_string($userId) ? $userId : null];
                        unset($pending[$nodeId][$hash]);
                        $remaining--;
                    }
                    if ($pending[$nodeId] === []) {
                        unset($pending[$nodeId]);
                    }
                    if ($remaining === 0) {
                        break;
                    }
                }
                if ($count < $this->batchSize || $last === null || $last <= 1) {
                    break;
                }
                $before = SequenceNumber::fromInteger($last - 1);
            }
        } catch (\Throwable) {
            // What was found so far stays valid; the rest falls back to the node.
        }
        return $found;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<string>|null null when the event names no dimension, i.e. applies to all
     */
    private static function dimensionSpacePointHashes(array $payload): ?array
    {
        $points = [];
        foreach (self::SINGLE_POINT_KEYS as $key) {
            if (is_array($payload[$key] ?? null)) {
                $points[] = $payload[$key];
            }
        }
        foreach (self::POINT_SET_KEYS as $key) {
            if (is_array($payload[$key] ?? null)) {
                array_push($points, ...array_values(array_filter($payload[$key], 'is_array')));
            }
        }
        // Moves list the dimensions they cover per succeeding sibling.
        foreach ((array)($payload['succeedingSiblingsForCoverage'] ?? []) as $sibling) {
            if (is_array($sibling['dimensionSpacePoint'] ?? null)) {
                $points[] = $sibling['dimensionSpacePoint'];
            }
        }
        if ($points === []) {
            return null;
        }
        $hashes = [];
        foreach ($points as $coordinates) {
            try {
                $hashes[] = DimensionSpacePoint::fromArray($coordinates)->hash;
            } catch (\Throwable) {
                return null;
            }
        }
        return array_values(array_unique($hashes));
    }
}
