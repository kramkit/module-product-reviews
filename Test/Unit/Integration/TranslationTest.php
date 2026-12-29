<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Integration;

use KramKit\ProductReviews\Model\Integration\Files;
use KramKit\ProductReviews\Model\Integration\Policy;
use KramKit\ProductReviews\Model\Integration\PublicContent;
use KramKit\ProductReviews\Model\Integration\Translation;
use KramKit\ProductReviews\Model\Migration\PrivateFiles;
use KramKit\ProductReviews\Model\Text;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\TestCase;

class TranslationTest extends TestCase
{
    public function testExactPublishedSourceIsRecheckedBeforeHumanApproval(): void
    {
        $directory = sys_get_temp_dir() . '/review-translation-' . bin2hex(random_bytes(10));
        mkdir($directory, 0700);
        $files = new Files(new PrivateFiles());
        try {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn(1);
            $store->method('getCode')->willReturn('default');
            $policy = $this->createMock(Policy::class);
            $policy->method('store')->willReturn($store);
            $policy->expects(self::exactly(2))->method('assertOptIn')->with($store, 'translation', 'provider-a');
            $policy->expects(self::once())->method('assertApprover')->with(1, $store);
            $original = [
                'question_id' => 3, 'product_id' => 19, 'revision' => 1, 'locale' => 'en_US',
                'question' => 'How large is the sleeve?', 'answer' => 'It measures 32 cm across.'
            ];
            $content = $this->createStub(PublicContent::class);
            $content->method('answer')->willReturnOnConsecutiveCalls($original, ['revision' => 2] + $original);
            $service = new Translation($policy, $content, $files, new Text());
            $request = $directory . '/request.json';
            self::assertSame(['requested' => 1, 'source_revision' => 1], $service->request('default', 'provider-a', 3, 'fr_CA', $request));
            $candidate = $directory . '/candidate.json';
            $data = $files->document($request);
            $files->write($candidate, static function ($handle) use ($files, $data): array {
                $files->line($handle, [
                    'source_digest' => $data['source_digest'], 'target_locale' => 'fr_CA',
                    'question' => 'Quelle est la largeur du compartiment?',
                    'answer' => 'Le compartiment mesure 32 cm de large.'
                ]);
                return [];
            });

            $this->expectException(\InvalidArgumentException::class);
            $service->review('default', 'provider-a', $request, $candidate, 'approved', 1, $directory . '/decision.json');
        } finally {
            foreach (glob($directory . '/*') as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }
}
