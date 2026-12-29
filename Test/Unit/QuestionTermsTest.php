<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit;

use KramKit\ProductReviews\Model\QuestionTerms;
use PHPUnit\Framework\TestCase;

class QuestionTermsTest extends TestCase
{
    public function testIgnoresRepeatedWordsAndGeneralQuestionWords(): void
    {
        $terms = new QuestionTerms();
        self::assertSame(['laptop', 'sleeve', 'fit', 'a4'], $terms->extract('Does the laptop sleeve fit A4? Laptop.'));
        self::assertSame([], $terms->extract('Can you? 100%'));
    }

    public function testSupportsUnicodeAndLimitsQueryWork(): void
    {
        $terms = new QuestionTerms();
        self::assertSame(['café', '尺寸', 'tamaño', 'maß'], $terms->extract('CAFÉ · 尺寸 · tamaño Maß'));
        self::assertSame(['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight'], $terms->extract(
            str_repeat('x', 49) . ' one two three four five six seven eight nine'
        ));
    }
}
