<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Recommendations;

use KramKit\ProductReviews\Model\Recommendations\Ranker;
use KramKit\ProductReviews\Model\Recommendations\Vocabulary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RankerTest extends TestCase
{
    public static function merchantTasks(): array
    {
        return [
            'fit' => ['en_GB', 'laptop sleeve', [
                ['review', 'Laptop sleeve', 'The laptop sleeve holds my notebook.'],
                ['review', 'Carries easily', 'My laptop sleeve fits the frame.'],
                ['answer', 'Can the laptop sleeve close?', 'The zipper closes around a notebook.'],
                ['review', 'Great product', 'Nice. Thank you! Great product works well.'],
            ]],
            'compatibility and technical spellings' => ['en_US', 'usb-c', [
                ['review', 'USB-C works', 'Uses a connector.'],
                ['review', 'USB C', 'Charging via the connector.'],
                ['answer', 'Is USBC supported?', 'Yes, it uses USB‑C.'],
                ['answer', 'What about USB-C?', 'USB-C is supported.'],
            ]],
            'short technical code' => ['en_US', '4k', [
                ['review', '4K', 'Works really well.'],
                ['answer', 'Can it display 4K?', 'Yes, at a resolution of 3840 × 2160.'],
            ]],
            'wireless compatibility' => ['en_US', 'wi-fi', [
                ['review', 'Wi-Fi pairing', 'Quick setup with the app.'],
                ['review', 'Connected to WiFi', 'The router is upstairs.'],
                ['answer', 'Does it need Wi-Fi?', 'A cable also works.'],
            ]],
            'maintenance schedule' => ['en_US', 'filter cartridge', [
                ['review', 'Filter cartridge', 'Replacing it takes a minute.'],
                ['answer', 'When should I replace the filter cartridge?', 'Check after six months.'],
                ['review', 'Water pressure', 'Standard tap.'],
                ['review', 'Water supply', 'Easy adjustment.'],
            ]],
            'fit without a merchant answer' => ['en_GB', 'ankle support', [
                ['review', 'Ankle support', 'Comfortable on long hills.'],
                ['review', 'Trail running', 'The ankle support works on uneven ground.'],
                ['review', 'Great shoes', 'Lightweight.'],
            ]],
            'German maintenance' => ['de_DE', 'entkalkung', [
                ['review', 'Entkalkung', 'Einfach mit Wasser spülen.'],
                ['answer', 'Wie oft ist eine Entkalkung nötig?', 'Alle drei Monate.'],
            ]],
            'French maintenance' => ['fr_FR', 'nettoyage', [
                ['review', 'Nettoyage', 'Un nettoyage rapide.'],
                ['answer', 'Le nettoyage est-il simple ?', 'Un chiffon humide suffit.'],
                ['review', 'Bon produit', 'Merci pour cette commande.'],
                ['review', 'Bon produit', 'Merci pour ce produit.'],
            ]],
            'Polish source phrase' => ['pl_PL', 'żarówka led', [
                ['review', 'Żarówka LED pasuje.', 'Światło jest ciepłe.'],
                ['answer', 'Żarówka LED?', 'W zestawie.'],
            ]],
        ];
    }

    #[DataProvider('merchantTasks')]
    public function testFindsLabeledTopicInTopThree(string $locale, string $expected, array $rows): void
    {
        $results = $this->rank($rows, $locale);
        $three = array_map(
            static fn (string $term): string => mb_strtolower($term, 'UTF-8'),
            array_column(array_slice($results, 0, 3), 'term')
        );
        self::assertContains($expected, $three);
        $topic = $results[array_search($expected, $three, true)];
        $examples = implode(' ', array_column($topic['excerpts'], 'text'));
        self::assertStringContainsString($expected, mb_strtolower($examples, 'UTF-8'));
        self::assertGreaterThanOrEqual(2, $topic['reviews'] + $topic['answers']);
        self::assertCount(count(array_unique(array_column($results, 'id'))), $results);
    }

    public function testMergesObservedSpellingVariantsAndCountsEachSourceOnce(): void
    {
        $topics = $this->rank([
            ['review', 'Colour', 'My colour looks bright.'],
            ['review', 'Color', 'I chose the color.'],
            ['answer', 'Colour?', 'The colour option is available.'],
        ], 'en_GB');

        self::assertSame('Colour', $topics[0]['term']);
        self::assertSame(['Color'], $topics[0]['variants']);
        self::assertSame(2, $topics[0]['reviews']);
        self::assertSame(1, $topics[0]['answers']);
        self::assertSame(['review', 'answer'], array_column($topics[0]['excerpts'], 'kind'));
        self::assertSame([], $this->rank([
            ['review', 'Colour', 'Looks bright.'],
            ['answer', 'Color?', 'Available.'],
        ], 'en_GB', [['label' => 'Finish', 'term' => 'color']]));
    }

    public function testSuppressesFillerAndTermsWithNoIndependentSupport(): void
    {
        self::assertSame([], $this->rank([
            ['review', 'Great product!', 'Excellent, thank you. Two is fine; feels great.'],
            ['review', 'Great product!', 'Thank you. Feels excellent. Two nice products.'],
            ['answer', 'Filter housing?', 'The filter housing is replaceable.'],
        ], 'en_US'));
    }

    public function testSkipsSensitiveFieldsAndKeepsOtherEvidence(): void
    {
        $topics = $this->rank([
            ['review', 'Voltage switch', 'Contact me at shopper@example.test for brown finish.'],
            ['review', 'Voltage switch', 'Order ORD-483719 had the brown finish.'],
            ['answer', 'Brown finish?', 'Call +33 6 12 34 56 78 for the brown finish.'],
            ['review', 'Brown finish', 'Visit https://example.test/order/brown-finish.'],
            ['review', 'Voltage switch', 'Test this with shopper&#64;example.test and code ZZQ-555555.'],
            ['review', 'Brown finish details', 'My address is 13 Fictional Road.'],
        ], 'en_US');
        $serialized = json_encode($topics, JSON_THROW_ON_ERROR);
        $byTerm = array_column($topics, null, 'term');
        self::assertSame(3, $byTerm['Voltage switch']['reviews']);
        self::assertSame(2, $byTerm['Brown finish']['reviews']);
        self::assertSame(1, $byTerm['Brown finish']['answers']);
        foreach (['shopper', '483719', '12 34', '555555', 'Fictional Road', 'http'] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $serialized);
        }
    }

    private function rank(array $rows, string $locale, array $configured = []): array
    {
        $sources = [];
        foreach ($rows as $id => [$kind, $first, $second]) {
            $sources[] = compact('id', 'kind', 'first', 'second');
        }
        return (new Ranker(new Vocabulary()))->rank($sources, $configured, $locale);
    }
}
