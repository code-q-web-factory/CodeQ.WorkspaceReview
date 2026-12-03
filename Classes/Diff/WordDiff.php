<?php

declare(strict_types=1);

namespace CodeQ\WorkspaceReview\Diff;

/*
 * This file is part of the CodeQ.WorkspaceReview package.
 */

use Neos\Diff\SequenceMatcher;
use Neos\Flow\Annotations as Flow;

/**
 * Word-level inline diff of two plain or rich-text values, rendered as safe
 * HTML with <ins>/<del> markers. Small edits mark only the changed words
 * instead of whole paragraphs.
 */
#[Flow\Proxy(false)]
final class WordDiff
{
    /**
     * Unchanged runs longer than this are collapsed to the words next to the
     * surrounding edits plus an ellipsis.
     */
    private const CONTEXT_COLLAPSE_THRESHOLD = 24;
    private const CONTEXT_WORDS_KEPT = 10;

    /**
     * Inserted/deleted runs longer than this are shortened in the middle, so
     * the full text of a new element cannot dominate the review.
     */
    private const EDITED_RUN_COLLAPSE_THRESHOLD = 50;

    private const ELLIPSIS = '<span class="codeq-review-ellipsis">…</span>';

    public function __construct(
        private readonly string $deletedLabel = 'deleted:',
        private readonly string $addedLabel = 'added:',
    ) {
    }

    /**
     * Returns null when both sides read the same after normalization.
     */
    public function render(string $original, string $changed, bool $collapse = true): ?string
    {
        $originalWords = self::tokenize($original);
        $changedWords = self::tokenize($changed);
        if ($originalWords === $changedWords) {
            return null;
        }

        $matcher = new SequenceMatcher($originalWords, $changedWords);
        $html = [];
        foreach ($matcher->getOpCodes() as [$tag, $i1, $i2, $j1, $j2]) {
            switch ($tag) {
                case 'equal':
                    $words = array_slice($originalWords, $i1, $i2 - $i1);
                    $html[] = $this->renderContextWords($words, $i1 === 0, $i2 === count($originalWords), $collapse);
                    break;
                case 'delete':
                    $html[] = $this->renderEditedRun('del', array_slice($originalWords, $i1, $i2 - $i1), $collapse);
                    break;
                case 'insert':
                    $html[] = $this->renderEditedRun('ins', array_slice($changedWords, $j1, $j2 - $j1), $collapse);
                    break;
                case 'replace':
                    $html[] = $this->renderEditedRun('del', array_slice($originalWords, $i1, $i2 - $i1), $collapse);
                    $html[] = $this->renderEditedRun('ins', array_slice($changedWords, $j1, $j2 - $j1), $collapse);
                    break;
            }
        }
        return implode(' ', array_filter($html, static fn ($fragment) => $fragment !== ''));
    }

    /**
     * Strips markup and decodes entities, so "&amp;" diffs as "&". Only a
     * block-level element ends a word: bolding "18 Uhr" in front of a comma
     * must not turn "Uhr," into "Uhr ,".
     *
     * @return string[]
     */
    public static function tokenize(string $value): array
    {
        $blockLevelTagNames = implode('|', RichTextDiffer::BLOCK_LEVEL_TAG_NAMES);
        // The lookahead keeps "<pre>" from being read as "<p>".
        $text = preg_replace('#</?(?:' . $blockLevelTagNames . ')(?=[\s/>])[^>]*>#i', ' ', $value) ?? '';
        $text = preg_replace('/<[^>]*>/', '', $text) ?? '';
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/[\x{00A0}\s]+/u', ' ', $text) ?? '');
        return $text === '' ? [] : explode(' ', $text);
    }

    public static function plainText(string $value): string
    {
        return implode(' ', self::tokenize($value));
    }

    /**
     * @param string[] $words
     */
    private function renderContextWords(array $words, bool $isStart, bool $isEnd, bool $collapse): string
    {
        if (!$collapse || count($words) <= self::CONTEXT_COLLAPSE_THRESHOLD || ($isStart && $isEnd)) {
            return self::escapeWords($words);
        }
        if ($isStart) {
            return self::ELLIPSIS . ' ' . self::escapeWords(array_slice($words, -self::CONTEXT_WORDS_KEPT));
        }
        if ($isEnd) {
            return self::escapeWords(array_slice($words, 0, self::CONTEXT_WORDS_KEPT)) . ' ' . self::ELLIPSIS;
        }
        return self::escapeWords(array_slice($words, 0, self::CONTEXT_WORDS_KEPT))
            . ' ' . self::ELLIPSIS . ' '
            . self::escapeWords(array_slice($words, -self::CONTEXT_WORDS_KEPT));
    }

    /**
     * Screen readers do not reliably announce <ins>/<del>, so each run starts
     * with a visually hidden "added:"/"deleted:" label.
     *
     * @param string[] $words
     */
    private function renderEditedRun(string $tagName, array $words, bool $collapse): string
    {
        $label = $tagName === 'del' ? $this->deletedLabel : $this->addedLabel;
        if ($collapse && count($words) > self::EDITED_RUN_COLLAPSE_THRESHOLD) {
            $kept = intdiv(self::EDITED_RUN_COLLAPSE_THRESHOLD, 2);
            $content = self::escapeWords(array_slice($words, 0, $kept))
                . ' ' . self::ELLIPSIS . ' '
                . self::escapeWords(array_slice($words, -$kept));
        } else {
            $content = self::escapeWords($words);
        }
        return '<' . $tagName . '>'
            . '<span class="codeq-review-sr-only">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ' </span>'
            . $content
            . '</' . $tagName . '>';
    }

    /**
     * @param string[] $words
     */
    private static function escapeWords(array $words): string
    {
        return htmlspecialchars(implode(' ', $words), ENT_QUOTES, 'UTF-8');
    }
}
