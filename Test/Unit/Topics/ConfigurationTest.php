<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Topics;

use KramKit\ProductReviews\Model\Settings;
use KramKit\ProductReviews\Model\Text;
use KramKit\ProductReviews\Model\Topics\Configuration;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConfigurationTest extends TestCase
{
    public function testReadsStoreConfigurationInMerchantOrder(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $value = "  Entretien | Café\t glacé  \r\n\t\r100%_!?'\"\u{2028}材質|ステンレス|鋼";
        $config->expects(self::once())->method('getValue')
            ->with('kramkit_reviews/general/topics', ScopeInterface::SCOPE_STORE, 3)->willReturn($value);

        self::assertSame([
            ['label' => 'Entretien', 'term' => 'Café glacé'],
            ['label' => '100%_!?\'"', 'term' => '100%_!?\'"'],
            ['label' => '材質', 'term' => 'ステンレス|鋼']
        ], (new Configuration(new Settings($config), new Text()))->get(3));
    }

    public function testAcceptsEightTopicsAtTheCharacterLimit(): void
    {
        $configuration = $this->configuration();
        $term = str_repeat('🌡', Text::SEARCH_LIMIT);
        $value = implode("\n", array_fill(0, Configuration::MAX_TOPICS, "$term | $term"));

        self::assertSame(
            array_fill(0, Configuration::MAX_TOPICS, ['label' => $term, 'term' => $term]),
            $configuration->parse($value)
        );
        self::assertSame([], $configuration->parse(null));
        self::assertSame([], $configuration->parse("\n\r\t\u{00A0}"));
    }

    public function testInvalidDeploymentConfigurationDoesNotExposePartialTopics(): void
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn("Care\nMissing phrase |");

        self::assertSame([], (new Configuration(new Settings($config), new Text()))->get(2));
    }

    public static function invalidConfiguration(): array
    {
        return [
            'invalid encoding' => ["Caf\xFF"],
            'invalid control character' => ["Cafe\x00"],
            'missing phrase' => ['Care | '],
            'missing label' => [' | Care'],
            'label too long' => [str_repeat('á', Text::SEARCH_LIMIT + 1) . ' | Care'],
            'phrase too long' => ['Care | ' . str_repeat('á', Text::SEARCH_LIMIT + 1)],
            'too many topics' => [str_repeat("Care\n", Configuration::MAX_TOPICS + 1)],
            'oversized configuration' => [str_repeat("\t", 9000)],
            'invalid value type' => [['Care']],
        ];
    }

    #[DataProvider('invalidConfiguration')]
    public function testRejectsInvalidConfiguration(mixed $value): void
    {
        $this->expectException(LocalizedException::class);
        $this->configuration()->parse($value);
    }

    private function configuration(): Configuration
    {
        return new Configuration(new Settings($this->createStub(ScopeConfigInterface::class)), new Text());
    }
}
