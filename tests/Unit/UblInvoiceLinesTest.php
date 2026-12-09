<?php

namespace Jiannius\Myinvois\Tests\Unit;

use Jiannius\Myinvois\Helpers\UBL;
use Jiannius\Myinvois\Tests\Fixtures\DocumentFixture;
use Jiannius\Myinvois\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * InvoiceLine is always a JSON list, whatever keys line_items comes with (a filtered
 * collection keeps its gaps).
 */
class UblInvoiceLinesTest extends TestCase
{
    #[Test]
    public function line_items_with_gaps_in_their_keys_are_sent_as_a_list() : void
    {
        $document = DocumentFixture::invoice();
        $line = $document['line_items'][0];
        $lines = [3 => [...$line, 'description' => 'First'], 7 => [...$line, 'description' => 'Second']];

        foreach ([$lines, collect($lines), ['a' => $lines[3], 'b' => $lines[7]]] as $given) {
            // through JSON, as it is sent
            $sent = data_get(json_decode(json_encode(UBL::build([...$document, 'line_items' => $given]))), 'Invoice.0.InvoiceLine');

            $this->assertIsArray($sent);
            $this->assertSame(['001', '002'], array_map(fn ($line) => $line->ID[0]->_, $sent));
            $this->assertSame(['First', 'Second'], array_map(fn ($line) => $line->Item[0]->Description[0]->_, $sent));
        }
    }
}
