<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Integration;

use KramKit\ProductReviews\Model\Integration\Files;
use KramKit\ProductReviews\Model\Integration\Policy;
use KramKit\ProductReviews\Model\Integration\PublicContent;
use KramKit\ProductReviews\Model\Integration\Syndication;
use KramKit\ProductReviews\Model\Migration\PrivateFiles;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\TestCase;

class SyndicationTest extends TestCase
{
    private string $directory;
    private Files $files;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/review-exchange-' . bin2hex(random_bytes(10));
        mkdir($this->directory, 0700);
        $this->files = new Files(new PrivateFiles());
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public function testSnapshotReconcilesOnlyTheChosenProvider(): void
    {
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(1);
        $policy = $this->createMock(Policy::class);
        $policy->method('store')->willReturn($store);
        $policy->expects(self::exactly(2))->method('assertOptIn')->with($store, 'syndication', 'provider-a');
        $content = $this->createStub(PublicContent::class);
        $content->method('reviews')->willReturnOnConsecutiveCalls(
            (static function (): \Generator {
                yield ['review_id' => '10', 'title' => 'One'];
                yield ['review_id' => '20', 'title' => 'Two'];
            })(),
            (static function (): \Generator {
                yield ['review_id' => '20', 'title' => 'Two'];
            })()
        );

        $syndication = new Syndication($policy, $content, $this->files);
        $initial = $this->directory . '/initial.jsonl';
        $next = $this->directory . '/next.jsonl';
        self::assertSame(['exported' => 2, 'withdrawals' => 0], $syndication->snapshot('default', 'provider-a', $initial, null));
        self::assertSame(['exported' => 1, 'withdrawals' => 1], $syndication->snapshot('default', 'provider-a', $next, $initial));
        self::assertSame(['record' => 'withdrawal', 'review_id' => '10'], iterator_to_array($this->files->rows($next))[1]);
        self::assertSame(0600, fileperms($next) & 0777);

        $this->expectException(\InvalidArgumentException::class);
        $syndication->withdraw('default', 'provider-b', $this->directory . '/wrong.jsonl', $next);
    }

    public function testWithdrawalOfAnOffboardedProviderCarriesIdentifiersOnly(): void
    {
        $policy = $this->createMock(Policy::class);
        $policy->expects(self::never())->method('assertOptIn');
        $content = $this->createMock(PublicContent::class);
        $content->expects(self::never())->method('reviews');
        $syndication = new Syndication($policy, $content, $this->files);
        $initial = $this->directory . '/initial.jsonl';
        $output = $this->directory . '/withdraw.jsonl';
        $this->files->write($initial, function ($handle): array {
            $this->files->line($handle, [
                'record' => 'header', 'format' => 'kramkit-review-syndication-v1', 'provider' => 'provider-a',
                'store' => 'closed', 'store_id' => 3
            ]);
            $this->files->line($handle, ['record' => 'review', 'review_id' => '12', 'title' => 'Previously published']);
            $this->files->line($handle, ['record' => 'complete', 'exported' => 1, 'withdrawals' => 0]);
            return [];
        });

        self::assertSame(['exported' => 0, 'withdrawals' => 1], $syndication->withdraw('closed', 'provider-a', $output, $initial));
        self::assertStringNotContainsString('Previously published', file_get_contents($output));
    }

    public function testIncompletePreviousExchangeCannotProduceWithdrawalOutput(): void
    {
        $syndication = new Syndication($this->createStub(Policy::class), $this->createStub(PublicContent::class), $this->files);
        $initial = $this->directory . '/incomplete.jsonl';
        $output = $this->directory . '/withdraw.jsonl';
        $this->files->write($initial, function ($handle): array {
            $this->files->line($handle, [
                'record' => 'header', 'format' => 'kramkit-review-syndication-v1', 'provider' => 'provider-a',
                'store' => 'default', 'store_id' => 1
            ]);
            $this->files->line($handle, ['record' => 'review', 'review_id' => '12']);
            return [];
        });

        $this->expectException(\InvalidArgumentException::class);
        try {
            $syndication->withdraw('default', 'provider-a', $output, $initial);
        } finally {
            self::assertFileDoesNotExist($output);
        }
    }
}
