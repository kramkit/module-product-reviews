<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit;

use KramKit\ProductReviews\Model\Text;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TextTest extends TestCase
{
    public function testNormalizesWhitespaceWithoutChangingInternationalTextOrCase(): void
    {
        $text = new Text();

        self::assertSame('Does Café fit?', $text->question("  Does\tCafé\nfit?  "));
        self::assertSame('Oui, très bien.', $text->answer("Oui,\u{00A0}très  bien."));
        self::assertSame('ÉDITION', $text->search("  ÉDITION\r\n"));
        self::assertSame('', $text->search(" \t\n"));
    }

    public function testQuestionLengthUsesCharactersAndNormalizedText(): void
    {
        $text = new Text();
        self::assertSame('ééééé', $text->question('ééééé'));
        $maximum = str_repeat('é', Text::QUESTION_LIMIT);
        self::assertSame($maximum, $text->question("  $maximum  "));
    }

    public static function invalidQuestions(): array
    {
        return [
            'empty' => ['  '],
            'below minimum' => ['éééé'],
            'above maximum' => [str_repeat('é', Text::QUESTION_LIMIT + 1)],
            'malformed UTF-8' => ["Question \xC3\x28"],
            'control character' => ["Question\x00text"],
        ];
    }

    #[DataProvider('invalidQuestions')]
    public function testRejectsInvalidQuestions(string $input): void
    {
        $this->expectException(LocalizedException::class);
        (new Text())->question($input);
    }

    public function testAnswerAndSearchLengthBoundaries(): void
    {
        $text = new Text();
        $answer = str_repeat('界', Text::ANSWER_LIMIT);
        $search = str_repeat('界', Text::SEARCH_LIMIT);
        self::assertSame($answer, $text->answer($answer));
        self::assertSame($search, $text->search($search));
        self::assertSame('A', $text->answer(' A '));
    }

    public static function invalidAnswersAndSearches(): array
    {
        return [
            'blank answer' => ['answer', " \n"],
            'long answer' => ['answer', str_repeat('a', Text::ANSWER_LIMIT + 1)],
            'long search' => ['search', str_repeat('a', Text::SEARCH_LIMIT + 1)],
            'invalid search encoding' => ['search', "\xFF"],
            'invalid answer control' => ['answer', "yes\x7F"],
        ];
    }

    #[DataProvider('invalidAnswersAndSearches')]
    public function testRejectsInvalidAnswersAndSearches(string $method, string $input): void
    {
        $this->expectException(LocalizedException::class);
        (new Text())->{$method}($input);
    }

    public function testContainsEscapesOnlyLikeMetacharacters(): void
    {
        self::assertSame('%50!%!_!! café%', (new Text())->contains('50%_! café'));
        self::assertSame('%%', (new Text())->contains(''));
    }
}
