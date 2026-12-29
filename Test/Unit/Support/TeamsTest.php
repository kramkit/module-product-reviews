<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Support;

use KramKit\ProductReviews\Model\Settings;
use KramKit\ProductReviews\Model\Support\Teams;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TeamsTest extends TestCase
{
    public function testSpecificRulesWinIndependentlyOfOrder(): void
    {
        $service = new Teams($this->createStub(Settings::class));
        $lines = [
            'manual | Fit questions | 9 |',
            'children | Junior range | 2, 9 | BAG-KIDS-,S-',
            'allbags | Bags | 3 | BAG-,袋',
            'service | Customer service | * | *',
        ];
        foreach ([$lines, array_reverse($lines)] as $input) {
            $teams = $service->parse(implode("\r\n", $input));
            self::assertSame('children', $service->match($teams, 'BAG-KIDS-S'));
            self::assertSame('children', $service->match($teams, 'S-45'));
            self::assertSame('allbags', $service->match($teams, '袋１２'));
            self::assertSame('allbags', $service->match($teams, 'BAG-01'));
            self::assertSame('service', $service->match($teams, 'bag-KIDS-S'));
            self::assertSame(['service'], $service->memberships($teams, 77));
            self::assertEqualsCanonicalizing(['children', 'service', 'manual'], $service->memberships($teams, 9));
            self::assertSame([], $service->memberships($teams, 0));
        }
        self::assertNull($service->match($service->parse($lines[0]), 'TEST'));
        self::assertNull($service->match($service->parse(''), 'TEST'));
    }

    public static function rejectedRules(): array
    {
        return [
            ['no closing separator | name | 4'],
            ['none | No team | 4 | *'],
            ['mine | Team | 4 | *'],
            ['all | Team | 4 | *'],
            ['team | | 4 | *'],
            ['team | Name | 1,invalid | *'],
            ['team | Name | 0 | *'],
            ["team | Name | 4 | *\nteam | Duplicate | 7 | CASE"],
            ["a | Team | 1 | CASE\nb | Team | 2 | CASE"],
            ["a | Team | 1 | *\nb | Team | 2 | *"],
            ['a | Web | 4 | CA*'],
            ['a | Web | 4 | A,,B'],
            ["a | Web | 4 | \xFF"],
            [implode("\n", array_map(static fn ($i) => "team$i | Web | 4 |", range(1, 33)))],
        ];
    }

    #[DataProvider('rejectedRules')]
    public function testInvalidSettingsAreRejectedInAdmin(string $input): void
    {
        $service = new Teams($this->createStub(Settings::class));
        $this->expectException(LocalizedException::class);
        $service->parse($input);
    }

    public function testMalformedStoreOverrideLeavesNewQuestionsUnrouted(): void
    {
        $settings = $this->createMock(Settings::class);
        $settings->expects(self::once())->method('value')->with('support_teams', 5)->willReturn('malformed');
        self::assertSame([], (new Teams($settings))->get(5));
    }
}
