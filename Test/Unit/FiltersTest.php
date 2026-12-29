<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit;

use KramKit\ProductReviews\Model\Filters;
use KramKit\ProductReviews\Model\Text;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FiltersTest extends TestCase
{
    public function testDefaultsAndIndependentPages(): void
    {
        $filters = new Filters(new Text());

        self::assertSame(Filters::DEFAULTS, $filters->parse([]));
        self::assertSame([
            'term' => 'Café cup',
            'stars' => 5,
            'questions_page' => 2,
            'reviews_page' => 7,
        ] + Filters::DEFAULTS, $filters->parse([
            'term' => " Café\t cup ",
            'stars' => '5',
            'questions_page' => '2',
            'reviews_page' => '7',
        ]));
        self::assertSame(1, $filters->parse(['questions_page' => '3'])['reviews_page']);
        self::assertSame(1, $filters->parse(['reviews_page' => '3'])['questions_page']);
    }

    public function testAcceptsNumericBoundaries(): void
    {
        $filters = new Filters(new Text());
        $criteria = $filters->parse(['stars' => '0', 'questions_page' => '1', 'reviews_page' => '100000']);
        self::assertSame(0, $criteria['stars']);
        self::assertSame(1, $criteria['questions_page']);
        self::assertSame(100000, $criteria['reviews_page']);
    }

    public static function invalidCriteria(): array
    {
        return [
            'array term' => [['term' => ['cup']]],
            'invalid encoding' => [['term' => "\xFF"]],
            'negative rating' => [['stars' => '-1']],
            'rating too high' => [['stars' => '6']],
            'fractional rating' => [['stars' => '2.5']],
            'array page' => [['questions_page' => ['2']]],
            'zero page' => [['reviews_page' => '0']],
            'page too high' => [['questions_page' => '100001']],
            'non-numeric page' => [['reviews_page' => 'two']],
        ];
    }

    #[DataProvider('invalidCriteria')]
    public function testRejectsInvalidCriteria(array $input): void
    {
        $this->expectException(LocalizedException::class);
        (new Filters(new Text()))->parse($input);
    }
}
