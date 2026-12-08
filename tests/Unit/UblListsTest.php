<?php

namespace Jiannius\Myinvois\Tests\Unit;

use Jiannius\Myinvois\Helpers\UBL;
use Jiannius\Myinvois\Tests\Fixtures\DocumentFixture;
use Jiannius\Myinvois\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Every list of the payload stays a JSON list, whatever keys the caller's arrays come with
 * (a filtered array or collection keeps its gaps, and json_encode then writes an object).
 */
class UblListsTest extends TestCase
{
    /** Two entries under keys that are not 0 and 1. */
    protected function gapped(array $first, array $second) : array
    {
        return [3 => $first, 7 => $second];
    }

    protected function tax(string $code, int $amount) : array
    {
        return ['code' => $code, 'name' => "Tax $code", 'amount' => $amount, 'taxable_amount' => 100];
    }

    /** The invoice as it is sent: through JSON. */
    protected function sent(array $document) : object
    {
        return json_decode(json_encode(UBL::build($document)))->Invoice[0];
    }

    #[Test]
    public function charges_and_discounts_are_a_list() : void
    {
        $charges = $this->gapped(['amount' => 1, 'description' => 'One'], ['amount' => 2, 'description' => 'Two']);
        $discounts = $this->gapped(['amount' => 3, 'description' => 'Three'], ['amount' => 4, 'description' => 'Four']);

        foreach ([[$charges, $discounts], [collect($charges), collect($discounts)]] as [$c, $d]) {
            $sent = $this->sent([...DocumentFixture::invoice(), 'charges' => $c, 'discounts' => $d])->AllowanceCharge;

            $this->assertIsArray($sent);
            $this->assertSame(['One', 'Two', 'Three', 'Four'], array_map(fn ($item) => $item->AllowanceChargeReason[0]->_, $sent));
            $this->assertSame([true, true, false, false], array_map(fn ($item) => $item->ChargeIndicator[0]->_, $sent));
        }
    }

    #[Test]
    public function document_and_line_taxes_are_a_list() : void
    {
        $taxes = $this->gapped($this->tax('01', 1), $this->tax('02', 2));

        foreach ([$taxes, collect($taxes)] as $given) {
            $document = [...DocumentFixture::invoice(), 'taxes' => $given];
            $document['line_items'][0]['taxes'] = $given;

            $invoice = $this->sent($document);

            foreach ([$invoice->TaxTotal[0], $invoice->InvoiceLine[0]->TaxTotal[0]] as $total) {
                $this->assertIsArray($total->TaxSubtotal);
                $this->assertSame(['01', '02'], array_map(fn ($tax) => $tax->TaxCategory[0]->ID[0]->_, $total->TaxSubtotal));
                $this->assertSame(3, $total->TaxAmount[0]->_);
            }
        }
    }

    #[Test]
    public function an_empty_collection_of_taxes_is_not_applicable_like_an_empty_array() : void
    {
        $invoice = $this->sent([...DocumentFixture::invoice(), 'taxes' => collect()]);

        $this->assertEquals(
            $this->sent([...DocumentFixture::invoice(), 'taxes' => []])->TaxTotal,
            $invoice->TaxTotal,
        );
        $this->assertCount(1, $invoice->TaxTotal[0]->TaxSubtotal);
    }

    #[Test]
    public function classifications_and_tariffs_are_a_list() : void
    {
        $classifications = $this->gapped(['code' => '022'], ['code' => '008']);
        $tariffs = $this->gapped(['code' => '9800.00.0010'], ['code' => '9800.00.0020']);

        foreach ([[$classifications, $tariffs], [collect($classifications), collect($tariffs)]] as [$c, $t]) {
            $document = DocumentFixture::invoice();
            $document['line_items'][0]['classifications'] = $c;
            $document['line_items'][0]['tariffs'] = $t;

            $sent = $this->sent($document)->InvoiceLine[0]->Item[0]->CommodityClassification;

            $this->assertIsArray($sent);
            $this->assertSame(
                ['022', '008', '9800.00.0010', '9800.00.0020'],
                array_map(fn ($item) => $item->ItemClassificationCode[0]->_, $sent),
            );
        }
    }

    #[Test]
    public function no_part_of_the_payload_is_a_numbered_object_when_every_input_list_has_gaps() : void
    {
        $document = DocumentFixture::invoice();
        $line = $document['line_items'][0];
        $line['taxes'] = $this->gapped($this->tax('01', 1), $this->tax('02', 2));
        $line['classifications'] = $this->gapped(['code' => '022'], ['code' => '008']);
        $line['tariffs'] = $this->gapped(['code' => '9800.00.0010'], ['code' => '9800.00.0020']);

        $document['line_items'] = $this->gapped($line, $line);
        $document['taxes'] = $this->gapped($this->tax('01', 1), $this->tax('02', 2));
        $document['charges'] = $this->gapped(['amount' => 1], ['amount' => 2]);
        $document['discounts'] = $this->gapped(['amount' => 1], ['amount' => 2]);
        $document['references'] = $this->gapped(['type' => 'INCOTERMS', 'value' => 'FOB'], ['type' => 'FTA', 'value' => 'ATIGA']);

        foreach (['supplier', 'buyer'] as $party) {
            $document[$party]['address_line_1'] = '';
            $document[$party]['address_line_3'] = 'Taman Three';
        }

        $document['shipping'] = ['name' => 'Recipient', 'address_line_3' => 'Taman Three'];

        $this->assertSame([], $this->numberedObjects($this->sent($document), 'Invoice.0'));
    }

    /** Paths of the objects with a numeric key: lists that lost their shape. */
    protected function numberedObjects(mixed $node, string $path) : array
    {
        if (! is_array($node) && ! is_object($node)) return [];

        $children = (array) $node;
        $found = is_object($node) && array_filter(array_keys($children), 'is_numeric') ? [$path] : [];

        foreach ($children as $key => $child) {
            $found = [...$found, ...$this->numberedObjects($child, "$path.$key")];
        }

        return $found;
    }
}
