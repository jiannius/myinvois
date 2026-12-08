<?php

namespace Jiannius\Myinvois\Tests\Unit;

use Jiannius\Myinvois\Helpers\UBL;
use Jiannius\Myinvois\Tests\Fixtures\DocumentFixture;
use Jiannius\Myinvois\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * jiannius/myinvois#23: AddressLine is always a JSON list, whichever lines are blank, and
 * 'NA' is sent only when every line is (LHDN: with 'NA' the other fields are not provided).
 */
class UblAddressTest extends TestCase
{
    protected const PARTIES = [
        'supplier' => 'Invoice.0.AccountingSupplierParty.0.Party.0.PostalAddress.0',
        'buyer' => 'Invoice.0.AccountingCustomerParty.0.Party.0.PostalAddress.0',
        'shipping' => 'Invoice.0.Delivery.0.DeliveryParty.0.PostalAddress.0',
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
            'line 1 empty, line 2 set' => [['', 'Jalan Two', null], ['Jalan Two']],
            'line 1 empty, others set' => [['', 'Jalan Two', 'Taman Three'], ['Jalan Two', 'Taman Three']],
            'line 1 null, line 3 set' => [[null, null, 'Taman Three'], ['Taman Three']],
            'every line empty' => [['', '', ''], ['NA']],
            'every line null' => [[null, null, null], ['NA']],
            'every line set' => [['Lot 1', 'Jalan Two', 'Taman Three'], ['Lot 1', 'Jalan Two', 'Taman Three']],
            'a line that is just a zero' => [['Lot 1', '0', null], ['Lot 1', '0']],
        ];
    }

    protected function build(array $lines) : array
    {
        $address = ['address_line_1' => $lines[0], 'address_line_2' => $lines[1], 'address_line_3' => $lines[2]];
        $document = DocumentFixture::invoice(['shipping' => ['name' => 'Recipient']]);

        foreach (array_keys(self::PARTIES) as $party) {
            $document[$party] = [...$document[$party], ...$address];
        }

        return UBL::build($document);
    }

    #[Test]
    #[DataProvider('addresses')]
    public function address_lines_are_a_list_for_every_party(array $given, array $expected) : void
    {
        // through JSON, as it is sent: a gap in the keys would turn the list into an object
        $ubl = json_decode(json_encode($this->build($given)));

        foreach (self::PARTIES as $party => $path) {
            $lines = data_get($ubl, $path.'.AddressLine');

            $this->assertIsArray($lines, "$party AddressLine is not a JSON list");
            $this->assertSame($expected, array_map(fn ($line) => $line->Line[0]->_, $lines), $party);
        }
    }

    /**
     * restore() has no shipping address; it reads supplier and buyer by position, and the
     * payload carries no position for a blank line.
     */
    public static function restored() : array
    {
        return [
            'line 2 blank' => [['Lot 1', '', 'Taman Three'], ['Lot 1', 'Taman Three', null]],
            'line 1 blank' => [['', 'Jalan Two', null], ['Jalan Two', null, null]],
            'every line blank' => [['', '', ''], ['NA', null, null]],
        ];
    }

    #[Test]
    #[DataProvider('restored')]
    public function restore_reads_the_lines_by_position(array $given, array $expected) : void
    {
        $data = UBL::restore(json_encode($this->build($given)));

        foreach (['supplier', 'buyer'] as $party) {
            $this->assertSame($expected, [
                data_get($data, $party.'.address_line_1'),
                data_get($data, $party.'.address_line_2'),
                data_get($data, $party.'.address_line_3'),
            ], $party);
        }
    }
}
