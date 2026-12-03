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
     * @var array<string, array<string, list<array{timestamp: \DateTimeImmutable, userId: ?string, points: ?list<string>}>>>
     */
    private array $entriesByContentStream = [];

    public function __construct(
        private readonly EventStoreInterface $eventStore,
    ) {
    }

    /**
     * @return array{timestamp: \DateTimeImmutable, userId: ?string}|null the latest change of the node in that dimension
     */
    public function lastChange(ContentStreamId $contentStreamId, NodeAggregateId $nodeAggregateId, DimensionSpacePoint $dimensionSpacePoint): ?array
    {
        $entries = $this->entries($contentStreamId)[$nodeAggregateId->value] ?? [];
        $latest = null;
        foreach ($entries as $entry) {
            if ($entry['points'] !== null && !in_array($dimensionSpacePoint->hash, $entry['points'], true)) {
                continue;
            }
            if ($latest === null || $entry['timestamp'] >= $latest['timestamp']) {
                $latest = $entry;
            }
        }
        return $latest === null ? null : ['timestamp' => $latest['timestamp'], 'userId' => $latest['userId']];
    }

    /**
     * @return array<string, list<array{timestamp: \DateTimeImmutable, userId: ?string, points: ?list<string>}>>
     */
    private function entries(ContentStreamId $contentStreamId): array
    {
        if (isset($this->entriesByContentStream[$contentStreamId->value])) {
            return $this->entriesByContentStream[$contentStreamId->value];
        }
        $entries = [];
        try {
            $stream = $this->eventStore->load(ContentStreamEventStreamName::fromContentStreamId($contentStreamId)->getEventStreamName());
            foreach ($stream as $envelope) {
                $metadata = $envelope->event->metadata;
                $timestamp = $metadata === null ? null : InitiatingEventMetadata::getInitiatingTimestamp($metadata);
                if ($timestamp === null) {
                    continue;
                }
                $payload = json_decode($envelope->event->data->value, true);
                if (!is_array($payload) || !is_string($payload['nodeAggregateId'] ?? null)) {
                    continue;
                }
                $userId = $metadata->get(InitiatingEventMetadata::INITIATING_USER_ID);
                $entries[$payload['nodeAggregateId']][] = [
                    'timestamp' => $timestamp,
                    'userId' => is_string($userId) ? $userId : null,
                    'points' => self::dimensionSpacePointHashes($payload),
                ];
            }
        } catch (\Throwable) {
            $entries = [];
        }
        return $this->entriesByContentStream[$contentStreamId->value] = $entries;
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
