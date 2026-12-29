<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Test\Unit\Migration;

use InvalidArgumentException;
use KramKit\ProductReviews\Model\Migration\Export;
use KramKit\ProductReviews\Model\Migration\FieldMap;
use KramKit\ProductReviews\Model\Migration\Normalize;
use KramKit\ProductReviews\Model\Migration\RecordStream;
use PHPUnit\Framework\TestCase;

class PortabilityTest extends TestCase
{
    public function testCsvStreamsMultilineAndRetainsInvalidRecords(): void
    {
        $source = "\xEF\xBB\xBFsource_id,detail\r\n"
            . "01,\"encore, \"\"oui\"\"\nseconde ligne\"\r\n"
            . "02,\"extra\"x\r\n03,tres bien\r\n";
        $result = $this->read($source, 'csv');

        self::assertSame(['source_id' => '01', 'detail' => "encore, \"oui\"\nseconde ligne"], $result[2]['row']);
        self::assertSame('The CSV record has invalid quoting.', $result[4]['error']);
        self::assertSame(['source_id' => '03', 'detail' => 'tres bien'], $result[5]['row']);
    }

    public function testJsonlRejectsListsAndPreservesUnsignedIdentifiers(): void
    {
        $result = $this->read("[1]\n{\"id\":18446744073709551615}\n", 'jsonl');

        self::assertSame('The record must be a JSON object.', $result[1]['error']);
        self::assertSame('18446744073709551615', $result[2]['row']['id']);
    }

    public function testNestedServiceMappingAndOriginalScale(): void
    {
        $map = new FieldMap();
        $normalize = new Normalize();
        $row = $map->apply(
            ['external' => ['review' => '007', 'rating' => 7.5], 'detail' => 'Très léger.'],
            [
                'fields' => ['source_id' => 'external.review', 'rating' => 'external.rating'],
                'defaults' => [
                    'source' => 'service-shop', 'store' => 'default', 'sku' => 'TRAIL-24', 'status' => 'visible',
                    'language' => 'en_US', 'nickname' => 'James', 'title' => 'Trail',
                    'created_at' => '2025-01-01T14:00:00.123+02:00', 'rating_min' => 0, 'rating_max' => 10,
                ],
                'values' => ['status' => ['visible' => 'approved']],
            ]
        );
        $review = $normalize->review($row);

        self::assertSame('007', $review['source_id']);
        self::assertSame('en-us', $review['language']);
        self::assertSame('2025-01-01T14:00:00.123+02:00', $review['created_at']);
        self::assertSame(['7.5', '0', '10'], [$review['rating'], $review['rating_min'], $review['rating_max']]);
        self::assertSame(4, $normalize->stars($review));
        self::assertSame('unknown', $review['media_rights']);
    }

    public function testMalformedCalendarDateIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Normalize())->review([
            'source' => 'service', 'source_id' => '01', 'store' => 'default', 'sku' => 'TRAIL',
            'language' => 'en', 'status' => 'approved', 'created_at' => '2025-02-30T00:00:00Z',
        ]);
    }

    public function testFormulaPrefixAfterUnicodeSpaceIsInert(): void
    {
        $export = (new \ReflectionClass(Export::class))->newInstanceWithoutConstructor();
        self::assertSame("' \u{2003}=1+2", $export->spreadsheetCell(" \u{2003}=1+2"));
        self::assertSame("'+SUM(A1:A2)", $export->spreadsheetCell('+SUM(A1:A2)'));
        self::assertSame('A trail review', $export->spreadsheetCell('A trail review'));
    }

    private function read(string $contents, string $format): array
    {
        $file = tmpfile();
        self::assertIsResource($file);
        fwrite($file, $contents);
        try {
            return iterator_to_array((new RecordStream())->read(stream_get_meta_data($file)['uri'], $format));
        } finally {
            fclose($file);
        }
    }
}
