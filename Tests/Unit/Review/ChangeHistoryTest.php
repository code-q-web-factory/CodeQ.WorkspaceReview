<?php

declare(strict_types=1);

namespace CodeQ\WorkspaceReview\Tests\Unit\Review;

use CodeQ\WorkspaceReview\Review\ChangeHistory;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\ContentStreamEventStreamName;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Workspace\ContentStreamId;
use Neos\EventStore\Adapter\InMemoryEventStore;
use Neos\EventStore\Model\Event;
use Neos\EventStore\Model\Event\EventData;
use Neos\EventStore\Model\Event\EventId;
use Neos\EventStore\Model\Event\EventMetadata;
use Neos\EventStore\Model\Event\EventType;
use Neos\EventStore\Model\Events;
use Neos\EventStore\Model\EventStream\ExpectedVersion;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

class ChangeHistoryTest extends TestCase
{
    private ContentStreamId $contentStreamId;

    private InMemoryEventStore $eventStore;

    protected function setUp(): void
    {
        $this->contentStreamId = ContentStreamId::fromString('cs');
        // "recordedAt" comes from this clock; the history must ignore it.
        $this->eventStore = new InMemoryEventStore(new class () implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2030-01-01T00:00:00+00:00');
            }
        });
    }

    public function testLatestEventOfTheNodeInTheDimensionWins(): void
    {
        $this->append('NodePropertiesWereSet', ['nodeAggregateId' => 'a', 'originDimensionSpacePoint' => ['language' => 'de']], '2026-12-01T10:00:00+00:00', 'user-1');
        $this->append('NodePropertiesWereSet', ['nodeAggregateId' => 'a', 'originDimensionSpacePoint' => ['language' => 'fr']], '2026-12-02T10:00:00+00:00', 'user-2');
        $this->append('NodeAggregateWasMoved', [
            'nodeAggregateId' => 'a',
            'succeedingSiblingsForCoverage' => [['dimensionSpacePoint' => ['language' => 'de'], 'nodeAggregateId' => null]],
        ], '2026-12-03T10:00:00+00:00', 'system');

        $german = $this->lastChange('a', 'de');
        $french = $this->lastChange('a', 'fr');

        self::assertSame(['2026-12-03T10:00:00+00:00', 'system'], [$german['timestamp']->format(DATE_ATOM), $german['userId']]);
        self::assertSame(['2026-12-02T10:00:00+00:00', 'user-2'], [$french['timestamp']->format(DATE_ATOM), $french['userId']]);
    }

    public function testEventWithoutDimensionAppliesToAllDimensions(): void
    {
        $this->append('NodeAggregateNameWasChanged', ['nodeAggregateId' => 'a'], '2026-12-01T10:00:00+00:00', 'user-1');

        self::assertSame('user-1', $this->lastChange('a', 'it')['userId']);
    }

    public function testUnknownNodeAndUnreadableEventsYieldNothing(): void
    {
        $this->append('SomethingElse', ['foo' => 'bar'], '2026-12-01T10:00:00+00:00', 'user-1');

        self::assertNull($this->lastChange('a', 'de'));
    }

    public function testNodesAreFoundAcrossPages(): void
    {
        $this->append('NodePropertiesWereSet', ['nodeAggregateId' => 'a', 'originDimensionSpacePoint' => ['language' => 'de']], '2026-12-01T10:00:00+00:00', 'user-1');
        for ($i = 0; $i < 5; $i++) {
            $this->append('NodePropertiesWereSet', ['nodeAggregateId' => 'b', 'originDimensionSpacePoint' => ['language' => 'de']], '2026-12-02T10:0' . $i . ':00+00:00', 'user-2');
        }

        $changes = (new ChangeHistory($this->eventStore, 2))->lastChanges($this->contentStreamId, [
            [NodeAggregateId::fromString('a'), DimensionSpacePoint::fromArray(['language' => 'de'])],
            [NodeAggregateId::fromString('b'), DimensionSpacePoint::fromArray(['language' => 'de'])],
        ]);

        self::assertSame('user-1', $changes['a@' . DimensionSpacePoint::fromArray(['language' => 'de'])->hash]['userId']);
        self::assertSame('2026-12-02T10:04:00+00:00', $changes['b@' . DimensionSpacePoint::fromArray(['language' => 'de'])->hash]['timestamp']->format(DATE_ATOM));
    }

    /**
     * @return array{timestamp: \DateTimeImmutable, userId: ?string}|null
     */
    private function lastChange(string $nodeAggregateId, string $language): ?array
    {
        $node = NodeAggregateId::fromString($nodeAggregateId);
        $dimensionSpacePoint = DimensionSpacePoint::fromArray(['language' => $language]);
        $changes = (new ChangeHistory($this->eventStore))->lastChanges($this->contentStreamId, [[$node, $dimensionSpacePoint]]);
        return $changes[ChangeHistory::key($node, $dimensionSpacePoint)] ?? null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(string $type, array $payload, string $timestamp, string $userId): void
    {
        $this->eventStore->commit(
            ContentStreamEventStreamName::fromContentStreamId($this->contentStreamId)->getEventStreamName(),
            Events::with(new Event(
                EventId::create(),
                EventType::fromString($type),
                EventData::fromString(json_encode($payload, JSON_THROW_ON_ERROR)),
                EventMetadata::fromArray(['initiatingTimestamp' => $timestamp, 'initiatingUserId' => $userId]),
            )),
            ExpectedVersion::ANY(),
        );
    }
}
