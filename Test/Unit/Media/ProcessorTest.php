<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Media;

use KramKit\ProductReviews\Model\Media\Processor;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class ProcessorTest extends TestCase
{
    public function testPhotoIsReencodedAndMetadataIsRemoved(): void
    {
        $upload = tempnam(sys_get_temp_dir(), 'photo-');
        try {
            self::assertTrue(imagejpeg(imagecreatetruecolor(1600, 750), $upload));
            $jpeg = file_get_contents($upload);
            $comment = 'Synthetic private location';
            $jpeg = substr($jpeg, 0, 2) . "\xff\xfe" . pack('n', strlen($comment) + 2) . $comment . substr($jpeg, 2);
            file_put_contents($upload, $jpeg);
            clearstatcache(true, $upload);

            $rendition = (new Processor())->process($upload);
            self::assertSame('photo', $rendition['kind']);
            self::assertSame(0.0, $rendition['duration']);
            self::assertStringNotContainsString($comment, $rendition['content']);
            $size = getimagesizefromstring($rendition['content']);
            self::assertSame([1280, 600], [$size[0], $size[1]]);
        } finally {
            unlink($upload);
        }
    }

    public function testAFileWithFakeImageExtensionFailsAndQuarantineIsRemoved(): void
    {
        $upload = tempnam(sys_get_temp_dir(), 'photo-');
        $before = glob(sys_get_temp_dir() . '/review-upload-*');
        try {
            file_put_contents($upload, '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
            $this->expectException(LocalizedException::class);
            (new Processor())->process($upload);
        } finally {
            unlink($upload);
            self::assertSame($before, glob(sys_get_temp_dir() . '/review-upload-*'));
        }
    }
}
