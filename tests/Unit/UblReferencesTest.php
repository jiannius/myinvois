<?php

namespace Jiannius\Myinvois\Tests\Unit;

use Jiannius\Myinvois\Helpers\UBL;
use Jiannius\Myinvois\Tests\Fixtures\DocumentFixture;
use Jiannius\Myinvois\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * jiannius/myinvois#26: AdditionalDocumentReference is always a JSON list, whichever
 * references are skipped.
 */
class UblReferencesTest extends TestCase
{
    protected const KEPT = ['type' => 'INCOTERMS', 'value' => 'FOB'];

    protected const LAST = ['type' => 'FTA', 'value' => 'ATIGA'];

    public static function references() : array
    {
        return [
            'blank value in the middle' => [[self::KEPT, ['type' => 'FTA', 'value' => ''], self::LAST]],
            'blank type first' => [[['type' => '', 'value' => 'X'], self::KEPT, self::LAST]],
            'unknown type in the middle' => [[self::KEPT, ['type' => 'OTHER', 'value' => 'X'], self::LAST]],
            'keys that are not a list' => [[3 => self::KEPT, 7 => self::LAST]],
        ];
    }

    protected function sent(array $references) : mixed
    {
        // assigned, not passed as an override: the fixture merges its own references in
        $document = [...DocumentFixture::invoice(), 'references' => $references];

        // through JSON, as it is sent: a gap in the keys would turn the list into an object
        $ubl = json_decode(json_encode(UBL::build($document)));

        return data_get($ubl, 'Invoice.0.AdditionalDocumentReference');
    }

    #[Test]
    #[DataProvider('references')]
    public function the_references_sent_are_a_list(array $references) : void
    {
        $sent = $this->sent($references);

        $this->assertIsArray($sent);
        $this->assertSame(['FOB', 'FTA'], array_map(fn ($reference) => $reference->ID[0]->_, $sent));
        $this->assertSame('ATIGA', $sent[1]->DocumentDescription[0]->_);
    }

    #[Test]
    public function nothing_is_sent_when_every_reference_is_skipped() : void
    {
        $this->assertNull($this->sent([['type' => 'OTHER', 'value' => 'X'], ['type' => 'FTA', 'value' => null]]));
    }
}
