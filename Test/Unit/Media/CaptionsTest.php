<?php

declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Media;

use KramKit\ProductReviews\Model\Media\Captions;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CaptionsTest extends TestCase
{
    public function testBuildsAnEscapedTrackAndPreservesOriginalTranscript(): void
    {
        $captions = (new Captions())->prepare(
            "WEBVTT\r\n\r\n00:00.000 --> 00:01.500\r\nThe label reads Café & Co.\r\n\r\n00:01.500 --> 00:02.000\r\n[Click]",
            2.0
        );
        self::assertSame(
            "WEBVTT\n\n00:00.000 --> 00:01.500\nThe label reads Café &amp; Co.\n\n00:01.500 --> 00:02.000\n[Click]\n",
            $captions['track']
        );
        self::assertSame("The label reads Café & Co.\n[Click]", $captions['transcript']);
    }

    #[DataProvider('invalidCues')]
    public function testRejectsInvalidCues(string $input): void
    {
        $this->expectException(LocalizedException::class);
        (new Captions())->prepare($input, 3.0);
    }

    public static function invalidCues(): array
    {
        return [
            ['Plain description'],
            ["00:00.000 --> 00:04.000\nToo long"],
            ["00:00.000 --> 00:02.000\nFirst\n\n00:01.000 --> 00:03.000\nOverlaps"],
            ["00:00.000 --> 00:02.000\n<c>Markup</c>"],
            ["00:00.000 --> 00:02.000 line:10%\nCue settings"],
            ["00:02.000 --> 00:01.000\nBackward"],
        ];
    }
}
