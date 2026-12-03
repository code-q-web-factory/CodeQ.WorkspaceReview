<?php

declare(strict_types=1);

namespace CodeQ\WorkspaceReview\Tests\Unit\Diff;

use CodeQ\WorkspaceReview\Diff\WordDiff;
use PHPUnit\Framework\TestCase;

class WordDiffTest extends TestCase
{
    public function testIdenticalWordingYieldsNoDiff(): void
    {
        self::assertNull((new WordDiff())->render('<p>Hello <b>world</b></p>', 'Hello world'));
    }

    public function testOnlyChangedWordsAreMarked(): void
    {
        $html = (new WordDiff('deleted:', 'added:'))->render('Tickets cost 12 Euro', 'Tickets cost 14 Euro');
        self::assertSame(
            'Tickets cost <del><span class="codeq-review-sr-only">deleted: </span>12</del> <ins><span class="codeq-review-sr-only">added: </span>14</ins> Euro',
            $html
        );
    }

    public function testInlineMarkupDoesNotSplitWords(): void
    {
        self::assertSame(['18', 'Uhr,', 'Tür'], WordDiff::tokenize('<p>18 <strong>Uhr</strong>,</p><p>T&uuml;r</p>'));
    }
}
