<?php

declare(strict_types=1);

namespace CodeQ\WorkspaceReview\Review;

/*
 * This file is part of the CodeQ.WorkspaceReview package.
 */

use CodeQ\WorkspaceReview\Diff\RichTextDiffer;
use CodeQ\WorkspaceReview\Diff\WordDiff;
use Neos\ContentRepository\Core\NodeType\NodeType;
use Neos\ContentRepository\Core\NodeType\NodeTypeManager;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\Flow\Annotations as Flow;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Media\Domain\Model\ImageInterface;
use Neos\Media\Domain\Repository\AssetRepository;
use Neos\Neos\Domain\NodeLabel\NodeLabelGeneratorInterface;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\SubtreeTagging\NeosSubtreeTag;

/**
 * Turns the difference between a changed node and its published counterpart
 * into review entries: word diffs, editor labels instead of raw values,
 * link and formatting findings, visibility, position and reference changes.
 *
 * Every entry is a plain array with a "type" (text, value, link, formatting,
 * image, asset, visibility, note) and a translated "propertyLabel".
 */
#[Flow\Scope('singleton')]
class ContentChangeRenderer
{
    private const DATE_FORMAT = 'd.m.Y H:i';

    #[Flow\Inject]
    protected Labels $labels;

    #[Flow\Inject]
    protected RichTextDiffer $richTextDiffer;

    #[Flow\Inject]
    protected AssetRepository $assetRepository;

    #[Flow\Inject]
    protected NodeLabelGeneratorInterface $nodeLabelGenerator;

    private ?WordDiff $wordDiff = null;

    /**
     * @return list<array<string, mixed>>
     */
    public function render(
        Node $changedNode,
        ?Node $originalNode,
        ContentSubgraphInterface $subgraph,
        ?ContentSubgraphInterface $baseSubgraph,
        NodeTypeManager $nodeTypeManager,
        bool $isRemoved,
        bool $isMoved,
    ): array {
        $nodeType = $nodeTypeManager->getNodeType($changedNode->nodeTypeName);
        $defaults = $nodeType?->getDefaultValuesForProperties() ?? [];
        $entries = [];
        $hasScalarDifference = false;

        $changedProperties = $this->readProperties($changedNode);
        $originalProperties = $originalNode === null ? [] : $this->readProperties($originalNode);
        foreach (array_keys($changedProperties + $originalProperties) as $propertyName) {
            $changedValue = $changedProperties[$propertyName] ?? null;
            $originalValue = $originalProperties[$propertyName] ?? null;
            $isDefault = array_key_exists($propertyName, $defaults) && $changedValue === $defaults[$propertyName];
            if ($originalNode === null && (empty($changedValue) || $isDefault)) {
                // A new node's empty and default properties carry no review information.
                continue;
            }
            if ($isRemoved && ($isDefault || $originalValue === null)) {
                continue;
            }
            if (!$isRemoved && $this->valuesAreEqual($originalValue, $changedValue)) {
                continue;
            }
            if (!$this->carriesObjectIdentity($originalValue) && !$this->carriesObjectIdentity($changedValue)) {
                $hasScalarDifference = true;
            }
            foreach ($this->renderPropertyChange($propertyName, $originalValue, $changedValue, $nodeType, $subgraph, $isRemoved) as $index => $entry) {
                if ($index > 0) {
                    // Further findings describe the same field; repeating its name would read as another field.
                    $entry['propertyLabel'] = '';
                }
                $entries[] = $entry;
            }
        }

        if ($originalNode !== null && $baseSubgraph !== null && !$isRemoved) {
            $referenceEntries = $this->renderReferenceChanges($changedNode, $nodeType, $subgraph, $baseSubgraph);
            $hasScalarDifference = $hasScalarDifference || $referenceEntries !== [];
            array_push($entries, ...$referenceEntries);
        }

        if ($originalNode !== null && !$isRemoved) {
            array_push($entries, ...$this->renderTagChanges($originalNode, $changedNode));
            if (!$originalNode->nodeTypeName->equals($changedNode->nodeTypeName)) {
                $entries[] = $this->valueEntry(
                    $this->labels->own('system.nodeType'),
                    $this->nodeTypeLabel($nodeTypeManager->getNodeType($originalNode->nodeTypeName), $originalNode->nodeTypeName->value),
                    $this->nodeTypeLabel($nodeType, $changedNode->nodeTypeName->value),
                );
            }
            if ($isMoved && $baseSubgraph !== null) {
                $moveEntry = $this->renderMoveChange($changedNode, $nodeType, $subgraph, $baseSubgraph);
                if ($moveEntry !== null) {
                    $entries[] = $moveEntry;
                }
            }
        }

        // Every listed node gets an explanation, even an edit that was reverted.
        if ($entries === [] && $originalNode !== null && !$isRemoved && !$isMoved) {
            $entries[] = $this->noteEntry('', $this->labels->own($hasScalarDifference ? 'change.noVisibleChanges' : 'change.identicalToOriginal'));
        }

        return $entries;
    }

    public function nodeTypeLabel(?NodeType $nodeType, string $fallback): string
    {
        $label = $nodeType?->getLabel() ?? '';
        return $label === '' ? $fallback : $this->labels->shorthand($label);
    }

    public function isHidden(Node $node): bool
    {
        return $node->tags->withoutInherited()->contain(NeosSubtreeTag::disabled());
    }

    /**
     * @return array<string, mixed>
     */
    private function readProperties(Node $node): array
    {
        $properties = [];
        foreach ($node->properties->serialized() as $propertyName => $_) {
            try {
                $properties[$propertyName] = $node->properties->offsetGet($propertyName);
            } catch (\Throwable) {
                // An undeserializable value (e.g. a deleted asset) must not break the review.
                $properties[$propertyName] = null;
            }
        }
        return $properties;
    }

    private function valuesAreEqual(mixed $original, mixed $changed): bool
    {
        if ($original === $changed) {
            return true;
        }
        if ($original instanceof \DateTimeInterface && $changed instanceof \DateTimeInterface) {
            return $original->getTimestamp() === $changed->getTimestamp();
        }
        if ($original instanceof AssetInterface && $changed instanceof AssetInterface) {
            return $original->getIdentifier() === $changed->getIdentifier();
        }
        if (is_object($original) && is_object($changed) && get_class($original) === get_class($changed)) {
            // Value objects are rebuilt per read; equal serializations mean equal values.
            return json_encode($original) === json_encode($changed);
        }
        return false;
    }

    private function carriesObjectIdentity(mixed $value): bool
    {
        if (is_object($value)) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $entry) {
                if (is_object($entry)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function renderPropertyChange(
        string $propertyName,
        mixed $originalValue,
        mixed $changedValue,
        ?NodeType $nodeType,
        ContentSubgraphInterface $subgraph,
        bool $isRemoved,
    ): array {
        $propertyLabel = $this->propertyLabel($propertyName, $nodeType);
        $changedValue = $isRemoved ? null : $changedValue;

        if (
            ($originalValue instanceof ImageInterface || $originalValue === null)
            && ($changedValue instanceof ImageInterface || $changedValue === null)
            && ($originalValue !== null || $changedValue !== null)
        ) {
            return [['type' => 'image', 'propertyLabel' => $propertyLabel, 'original' => $originalValue, 'changed' => $changedValue]];
        }
        if ($originalValue instanceof AssetInterface || $changedValue instanceof AssetInterface) {
            return [['type' => 'asset', 'propertyLabel' => $propertyLabel, 'original' => $originalValue, 'changed' => $changedValue]];
        }

        $editorValues = $this->editorValues($propertyName, $nodeType);
        $isTextual = (is_string($originalValue) || $originalValue === null) && (is_string($changedValue) || $changedValue === null);
        if ($editorValues !== null || !$isTextual) {
            $originalLabel = $this->valueLabel($originalValue, $editorValues);
            $changedLabel = $this->valueLabel($changedValue, $editorValues);
            if ($originalLabel === $changedLabel) {
                if ((is_scalar($originalValue) || $originalValue === null) && (is_scalar($changedValue) || $changedValue === null)) {
                    return $this->technicalOnlyNote($propertyLabel, $originalValue, $changedValue, $isRemoved);
                }
                return [];
            }
            return [$this->valueEntry($propertyLabel, $originalLabel, $changedLabel)];
        }

        $entries = [];
        $originalText = (string)($originalValue ?? '');
        $changedText = (string)($changedValue ?? '');
        $diffHtml = $this->wordDiff()->render($originalText, $changedText);
        if ($diffHtml !== null) {
            $entries[] = [
                'type' => 'text',
                'propertyLabel' => $propertyLabel,
                'diffHtml' => $diffHtml,
                // The visual compare replaces the text on the page, where nothing may be left out.
                'diffHtmlFull' => $this->wordDiff()->render($originalText, $changedText, false),
                'changedText' => WordDiff::plainText($changedText),
            ];
        }
        if (is_string($originalValue) && is_string($changedValue)) {
            // The word diff strips all tags, so link and formatting edits are compared on the markup.
            foreach ($this->richTextDiffer->compare($originalValue, $changedValue) as $finding) {
                $entries[] = $this->renderRichTextFinding($finding, $propertyLabel, $subgraph);
            }
        }
        return $entries === [] ? $this->technicalOnlyNote($propertyLabel, $originalValue, $changedValue, $isRemoved) : $entries;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function technicalOnlyNote(string $propertyLabel, mixed $originalValue, mixed $changedValue, bool $isRemoved): array
    {
        if ($isRemoved || $originalValue === null || (string)$originalValue === (string)($changedValue ?? '')) {
            return [];
        }
        return [$this->noteEntry($propertyLabel, $this->labels->own('change.technicalOnly'))];
    }

    /**
     * @param array<string, mixed> $finding
     * @return array<string, mixed>
     */
    private function renderRichTextFinding(array $finding, string $propertyLabel, ContentSubgraphInterface $subgraph): array
    {
        return match ($finding['kind']) {
            'linkTarget' => $this->renderLinkTargetChange($finding, $propertyLabel, $subgraph),
            'linkAttribute' => $this->valueEntry(
                $propertyLabel,
                $this->linkAttributeValue($finding['attribute'], $finding['original']),
                $this->linkAttributeValue($finding['attribute'], $finding['changed']),
                'link',
                $this->labels->own('link.detailAttribute', [$finding['linkText'], $this->labels->own('link.attribute.' . $finding['attribute'])]),
            ),
            'linkAdded' => $this->valueEntry(
                $propertyLabel,
                $this->labels->own('link.none'),
                $this->linkTargetLabel($finding['href'], $subgraph),
                'link',
                $this->labels->own('link.detail', [$finding['linkText']]),
            ),
            'linkRemoved' => $this->valueEntry(
                $propertyLabel,
                $this->linkTargetLabel($finding['href'], $subgraph),
                $this->labels->own('link.none'),
                'link',
                $this->labels->own('link.detail', [$finding['linkText']]),
            ),
            'formatting' => $this->valueEntry(
                $propertyLabel,
                $this->markList($finding['originalMarks']),
                $this->markList($finding['changedMarks']),
                'formatting',
                $this->labels->own('formatting.detail', [$finding['text']]),
            ),
        };
    }

    /**
     * @param array<string, mixed> $finding
     * @return array<string, mixed>
     */
    private function renderLinkTargetChange(array $finding, string $propertyLabel, ContentSubgraphInterface $subgraph): array
    {
        $original = $this->linkTargetLabel($finding['original'], $subgraph);
        $changed = $this->linkTargetLabel($finding['changed'], $subgraph);
        if ($original === $changed) {
            // Two targets with the same title would read "X → X"; the raw hrefs do differ.
            $original = $finding['original'];
            $changed = $finding['changed'];
        }
        return $this->valueEntry($propertyLabel, $original, $changed, 'link', $this->labels->own('link.detail', [$finding['linkText']]));
    }

    private function linkTargetLabel(string $href, ContentSubgraphInterface $subgraph): string
    {
        try {
            if (preg_match('#^node://([^/?\#]+)#', $href, $matches) === 1) {
                $node = $subgraph->findNodeById(NodeAggregateId::fromString($matches[1]));
                return $node === null ? $href : $this->orRaw(Labels::clean($this->nodeLabelGenerator->getLabel($node)), $href);
            }
            if (preg_match('#^asset://([^/?\#]+)#', $href, $matches) === 1) {
                $asset = $this->assetRepository->findByIdentifier($matches[1]);
                if (!$asset instanceof AssetInterface) {
                    return $href;
                }
                $title = Labels::clean((string)$asset->getTitle());
                return $title !== '' ? $title : $this->orRaw(Labels::clean($asset->getResource()->getFilename()), $href);
            }
        } catch (\Throwable) {
            return $href;
        }
        return $href;
    }

    private function orRaw(string $label, string $href): string
    {
        return $label === '' ? $href : $label;
    }

    private function linkAttributeValue(string $attribute, ?string $value): string
    {
        if ($attribute === 'target') {
            if ($value === null || $value === '') {
                return $this->labels->own('link.target.sameTab');
            }
            return strtolower($value) === '_blank' ? $this->labels->own('link.target.newTab') : $value;
        }
        return $value === null || $value === '' ? $this->labels->own('value.empty') : $value;
    }

    /**
     * @param string[] $marks
     */
    private function markList(array $marks): string
    {
        if ($marks === []) {
            return $this->labels->own('value.formatNone');
        }
        return implode(', ', array_map(function (string $mark): string {
            if (preg_match('/^heading(\d)$/', $mark, $matches) === 1) {
                return $this->labels->own('format.heading', [$matches[1]]);
            }
            return $this->labels->own('format.' . $mark);
        }, $marks));
    }

    /**
     * References are no properties in Neos 9; they are compared per reference name.
     *
     * @return list<array<string, mixed>>
     */
    private function renderReferenceChanges(Node $changedNode, ?NodeType $nodeType, ContentSubgraphInterface $subgraph, ContentSubgraphInterface $baseSubgraph): array
    {
        $entries = [];
        foreach (array_keys($nodeType?->getReferences() ?? []) as $referenceName) {
            $changed = $this->referencedNodes($subgraph, $changedNode->aggregateId, (string)$referenceName);
            $original = $this->referencedNodes($baseSubgraph, $changedNode->aggregateId, (string)$referenceName);
            if (array_keys($changed) === array_keys($original)) {
                continue;
            }
            $configuration = $nodeType->getReferences()[$referenceName] ?? [];
            $label = isset($configuration['ui']['label'])
                ? $this->labels->shorthand((string)$configuration['ui']['label'])
                : $this->humanize((string)$referenceName);
            $entries[] = $this->valueEntry(
                $label,
                $original === [] ? $this->labels->own('value.empty') : implode(', ', $original),
                $changed === [] ? $this->labels->own('value.empty') : implode(', ', $changed),
            );
        }
        return $entries;
    }

    /**
     * @return array<string, string> labels keyed by aggregate id, in reference order
     */
    private function referencedNodes(ContentSubgraphInterface $subgraph, NodeAggregateId $nodeId, string $referenceName): array
    {
        $nodes = [];
        try {
            foreach ($subgraph->findReferences($nodeId, FindReferencesFilter::create(referenceName: $referenceName)) as $reference) {
                $nodes[$reference->node->aggregateId->value] = Labels::clean($this->nodeLabelGenerator->getLabel($reference->node));
            }
        } catch (\Throwable) {
            return [];
        }
        return $nodes;
    }

    /**
     * Hiding is reported as its own entry; other explicit tags as a value.
     *
     * @return list<array<string, mixed>>
     */
    private function renderTagChanges(Node $originalNode, Node $changedNode): array
    {
        $entries = [];
        if ($this->isHidden($originalNode) !== $this->isHidden($changedNode)) {
            $hidden = $this->isHidden($changedNode);
            $entries[] = [
                'type' => 'visibility',
                'propertyLabel' => $this->labels->own('visibility.label'),
                'hidden' => $hidden,
                'message' => $this->labels->own($hidden ? 'visibility.hidden' : 'visibility.shown'),
            ];
        }
        $ignored = [NeosSubtreeTag::disabled()->value, NeosSubtreeTag::removed()->value];
        $originalTags = array_values(array_diff($originalNode->tags->withoutInherited()->toStringArray(), $ignored));
        $changedTags = array_values(array_diff($changedNode->tags->withoutInherited()->toStringArray(), $ignored));
        sort($originalTags);
        sort($changedTags);
        if ($originalTags !== $changedTags) {
            $entries[] = $this->valueEntry(
                $this->labels->own('system.tags'),
                $originalTags === [] ? $this->labels->own('value.empty') : implode(', ', $originalTags),
                $changedTags === [] ? $this->labels->own('value.empty') : implode(', ', $changedTags),
            );
        }
        return $entries;
    }

    /**
     * A move within the same parent shows the position among the siblings both
     * sides share ("3 of 3 → 1 of 3"); a move elsewhere names the old and the new parent.
     *
     * @return array<string, mixed>|null
     */
    private function renderMoveChange(Node $changedNode, ?NodeType $nodeType, ContentSubgraphInterface $subgraph, ContentSubgraphInterface $baseSubgraph): ?array
    {
        $changedParent = $subgraph->findParentNode($changedNode->aggregateId);
        $originalParent = $baseSubgraph->findParentNode($changedNode->aggregateId);
        if ($changedParent === null || $originalParent === null) {
            return null;
        }
        if (!$changedParent->aggregateId->equals($originalParent->aggregateId)) {
            return $this->valueEntry(
                $this->labels->own('system.parent'),
                Labels::clean($this->nodeLabelGenerator->getLabel($originalParent)),
                Labels::clean($this->nodeLabelGenerator->getLabel($changedParent)),
            );
        }

        $filter = $nodeType?->isOfType(NodeTypeNameFactory::NAME_DOCUMENT)
            ? FindChildNodesFilter::create(nodeTypes: NodeTypeNameFactory::NAME_DOCUMENT)
            : FindChildNodesFilter::create(nodeTypes: '!' . NodeTypeNameFactory::NAME_DOCUMENT);
        $changedSiblings = $this->childIds($subgraph, $changedParent->aggregateId, $filter);
        $originalSiblings = $this->childIds($baseSubgraph, $originalParent->aggregateId, $filter);
        // Siblings created or deleted in the workspace would shift the ordinal without a move.
        $shared = array_values(array_intersect($originalSiblings, $changedSiblings));
        $originalPosition = $this->ordinal(array_values(array_intersect($originalSiblings, $shared)), $changedNode->aggregateId->value);
        $changedPosition = $this->ordinal(array_values(array_intersect($changedSiblings, $shared)), $changedNode->aggregateId->value);
        if ($originalPosition === null || $changedPosition === null) {
            return null;
        }

        $label = $this->labels->own('system.position');
        if ($originalPosition === $changedPosition) {
            return $this->noteEntry($label, $this->labels->own('position.internalOnly'));
        }
        $total = count($shared);
        return $this->valueEntry(
            $label,
            $this->labels->own('position.ordinalOfTotal', [$originalPosition, $total]),
            $this->labels->own('position.ordinalOfTotal', [$changedPosition, $total]),
        );
    }

    /**
     * @return list<string>
     */
    private function childIds(ContentSubgraphInterface $subgraph, NodeAggregateId $parentId, FindChildNodesFilter $filter): array
    {
        $ids = [];
        foreach ($subgraph->findChildNodes($parentId, $filter) as $child) {
            $ids[] = $child->aggregateId->value;
        }
        return $ids;
    }

    /**
     * @param list<string> $ids
     */
    private function ordinal(array $ids, string $id): ?int
    {
        $index = array_search($id, $ids, true);
        return $index === false ? null : $index + 1;
    }

    /**
     * @param array<string, mixed>|null $editorValues
     */
    private function valueLabel(mixed $value, ?array $editorValues): string
    {
        if ($value === null || $value === '' || $value === []) {
            return $this->labels->own('value.empty');
        }
        if (is_bool($value)) {
            return $this->labels->own($value ? 'value.yes' : 'value.no');
        }
        if ($value instanceof Node) {
            return Labels::clean($this->nodeLabelGenerator->getLabel($value));
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(self::DATE_FORMAT);
        }
        if (is_array($value)) {
            return implode(', ', array_map(fn ($entry) => $this->valueLabel($entry, $editorValues), $value));
        }
        if (is_scalar($value)) {
            // Toggle editors may only define a description instead of a label.
            $valueLabel = $editorValues[(string)$value]['label'] ?? $editorValues[(string)$value]['description'] ?? null;
            return $valueLabel !== null ? $this->labels->shorthand((string)$valueLabel) : Labels::clean((string)$value);
        }
        if ($value instanceof \Stringable) {
            return Labels::clean((string)$value);
        }
        if ($value instanceof \JsonSerializable) {
            return Labels::clean((string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        return get_class($value);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function editorValues(string $propertyName, ?NodeType $nodeType): ?array
    {
        $values = $nodeType?->getProperties()[$propertyName]['ui']['inspector']['editorOptions']['values'] ?? null;
        return is_array($values) && $values !== [] ? $values : null;
    }

    private function propertyLabel(string $propertyName, ?NodeType $nodeType): string
    {
        $label = $nodeType?->getProperties()[$propertyName]['ui']['label'] ?? null;
        if (!is_string($label) || $label === '') {
            return $this->humanize($propertyName);
        }
        return $this->labels->shorthand($label);
    }

    /**
     * "subtitleColor" becomes "Subtitle color".
     */
    private function humanize(string $name): string
    {
        return ucfirst(strtolower(preg_replace('/(?<!^)[A-Z]/', ' $0', ltrim($name, '_')) ?? $name));
    }

    /**
     * @return array<string, mixed>
     */
    private function valueEntry(string $propertyLabel, string $original, string $changed, string $type = 'value', string $detail = ''): array
    {
        return ['type' => $type, 'propertyLabel' => $propertyLabel, 'detail' => $detail, 'original' => $original, 'changed' => $changed];
    }

    /**
     * @return array<string, mixed>
     */
    private function noteEntry(string $propertyLabel, string $message): array
    {
        return ['type' => 'note', 'propertyLabel' => $propertyLabel, 'message' => $message];
    }

    private function wordDiff(): WordDiff
    {
        return $this->wordDiff ??= new WordDiff($this->labels->own('diff.deleted'), $this->labels->own('diff.added'));
    }
}
