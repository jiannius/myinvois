<?php

namespace Jiannius\Myinvois\Tests\Unit;

use Jiannius\Myinvois\Helpers\UBL;
use Jiannius\Myinvois\Tests\Fixtures\DocumentFixture;
use Jiannius\Myinvois\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * jiannius/myinvois#23: AddressLine is always a JSON list, whichever lines are blank.
 */
class UblAddressTest extends TestCase
{
    protected const PARTIES = [
        'supplier' => 'Invoice.0.AccountingSupplierParty.0.Party.0.PostalAddress.0',
        'buyer' => 'Invoice.0.AccountingCustomerParty.0.Party.0.PostalAddress.0',
    ];

    /**
     * [line 1, line 2, line 3] given => the lines sent.
     */
    public static function addresses() : array
    {
        return [
            'line 2 empty, line 3 set' => [['Lot 1', '', 'Taman Three'], ['Lot 1', 'Taman Three']],
            'line 2 null, line 3 set' => [['Lot 1', null, 'Taman Three'], ['Lot 1', 'Taman Three']],
            'line 2 spaces, line 3 set' => [['Lot 1', '   ', 'Taman Three'], ['Lot 1', 'Taman Three']],
            'line 1 empty' => [['', null, null], ['NA']],
            'line 1 empty, others set' => [['', 'Jalan Two', 'Taman Three'], ['NA', 'Jalan Two', 'Taman Three']],
            'line 1 null, line 3 set' => [[null, null, 'Taman Three'], ['NA', 'Taman Three']],
            'every line set' => [['Lot 1', 'Jalan Two', 'Taman Three'], ['Lot 1', 'Jalan Two', 'Taman Three']],
            'a line that is just a zero' => [['Lot 1', '0', null], ['Lot 1', '0']],
        ];
    }

    protected function build(array $lines) : array
    {
        $address = ['address_line_1' => $lines[0], 'address_line_2' => $lines[1], 'address_line_3' => $lines[2]];
        $document = DocumentFixture::invoice();

        foreach (array_keys(self::PARTIES) as $party) {
            $document[$party] = [...$document[$party], ...$address];
        }

        return UBL::build($document);
    }

    #[Test]
    #[DataProvider('addresses')]
    public function address_lines_are_a_list_for_supplier_and_buyer(array $given, array $expected) : void
    {
        // through JSON, as it is sent: a gap in the keys would turn the list into an object
        $ubl = json_decode(json_encode($this->build($given)));

        foreach (self::PARTIES as $party => $path) {
            $lines = data_get($ubl, $path.'.AddressLine');

            $this->assertIsArray($lines, "$party AddressLine is not a JSON list");
            $this->assertSame($expected, array_map(fn ($line) => $line->Line[0]->_, $lines), $party);
        }
    }

    #[Test]
    public function the_shipping_address_is_a_list_too() : void
    {
        $document = DocumentFixture::invoice([
            'shipping' => ['name' => 'Recipient', 'address_line_1' => 'Lot 1', 'address_line_2' => '', 'address_line_3' => 'Taman Three'],
        ]);

        $lines = data_get(json_decode(json_encode(UBL::build($document))), 'Invoice.0.Delivery.0.DeliveryParty.0.PostalAddress.0.AddressLine');

        $this->assertIsArray($lines);
        $this->assertCount(2, $lines);
    }

    #[Test]
    public function restore_reads_the_lines_by_position() : void
    {
        // the payload carries no position for a blank line: line 3 comes back as line 2
        $data = UBL::restore(json_encode($this->build(['Lot 1', '', 'Taman Three'])));

        foreach (array_keys(self::PARTIES) as $party) {
            $this->assertSame('Lot 1', data_get($data, $party.'.address_line_1'));
            $this->assertSame('Taman Three', data_get($data, $party.'.address_line_2'));
            $this->assertNull(data_get($data, $party.'.address_line_3'));
        }
    }

    #[Test]
    public function restore_gives_na_for_a_blank_first_line() : void
    {
        $data = UBL::restore(json_encode($this->build(['', 'Jalan Two', null])));

        foreach (array_keys(self::PARTIES) as $party) {
            $this->assertSame('NA', data_get($data, $party.'.address_line_1'));
            $this->assertSame('Jalan Two', data_get($data, $party.'.address_line_2'));
            $this->assertNull(data_get($data, $party.'.address_line_3'));
        }
    }
}
