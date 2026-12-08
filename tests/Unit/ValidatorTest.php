<?php

namespace Jiannius\Myinvois\Tests\Unit;

use Jiannius\Myinvois\Helpers\Validator;
use Jiannius\Myinvois\Tests\Fixtures\DocumentFixture;
use Jiannius\Myinvois\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ValidatorTest extends TestCase
{
    protected function validate(array $doc) : \Illuminate\Validation\Validator
    {
        return (new Validator)->build($doc);
    }

    #[Test]
    public function a_well_formed_invoice_passes() : void
    {
        $v = $this->validate(DocumentFixture::invoice());

        $this->assertTrue($v->passes(), $v->errors()->first());
    }

    #[Test]
    public function payable_rounding_is_optional_but_must_be_a_plain_decimal_with_at_most_two_places() : void
    {
        foreach ([null, 0, -0.01, '0.02', '-0.05'] as $value) {
            $v = $this->validate(DocumentFixture::invoice(['payable_rounding' => $value]));
            $this->assertTrue($v->passes(), var_export($value, true).': '.$v->errors()->first());
        }

        foreach (['abc', '1e-9', ' 0.02', '0.001'] as $value) {
            $v = $this->validate(DocumentFixture::invoice(['payable_rounding' => $value]));
            $this->assertTrue($v->fails(), var_export($value, true).' should be rejected');
            $this->assertSame('Payable rounding amount is invalid', $v->errors()->first('payable_rounding'));
        }
    }

    #[Test]
    public function a_line_description_over_300_characters_fails_naming_the_line() : void
    {
        $document = DocumentFixture::invoice();
        $line = $document['line_items'][0];

        // the line is named by its position, as submitDocuments() names it, not by its key
        foreach ([[0, 1], [3, 7]] as $keys) {
            $document['line_items'] = [$keys[0] => $line, $keys[1] => [...$line, 'description' => str_repeat('審', 301)]];

            $v = $this->validate($document);

            $this->assertTrue($v->fails());
            $this->assertSame(
                ['line_items.'.$keys[1].'.description' => ['Line 2 of INV-0001 has a description of 301 characters. MyInvois allows at most 300.']],
                $v->errors()->toArray(),
            );
        }
    }

    #[Test]
    public function a_line_description_of_300_characters_as_sent_passes() : void
    {
        $document = DocumentFixture::invoice();
        // the spaces around it are trimmed off before sending, so they do not count
        $document['line_items'][0]['description'] = '  '.str_repeat('審', 300).'  ';

        $v = $this->validate($document);

        $this->assertTrue($v->passes(), $v->errors()->first());
    }

    #[Test]
    public function it_reports_a_friendly_message_for_a_missing_number() : void
    {
        $v = $this->validate(DocumentFixture::invoice(['number' => null]));

        $this->assertTrue($v->fails());
        $this->assertSame('Document number is required', $v->errors()->first('number'));
    }

    #[Test]
    public function a_credit_note_requires_the_original_document() : void
    {
        $v = $this->validate(DocumentFixture::invoice(['document_type' => '02'])); // Credit Note

        $this->assertTrue($v->fails());
        $this->assertSame(
            'Credit Note / Debit Note must have original document UUID',
            $v->errors()->first('original_number'),
        );
    }

    #[Test]
    public function a_credit_note_with_the_original_document_passes() : void
    {
        $v = $this->validate(DocumentFixture::invoice([
            'document_type' => '02',
            'original_number' => 'INV-ORIG',
            'original_document_uuid' => 'UUID-123',
        ]));

        $this->assertTrue($v->passes(), $v->errors()->first());
    }

    #[Test]
    public function a_special_supplier_tin_skips_the_detailed_supplier_rules() : void
    {
        $doc = DocumentFixture::invoice();
        $doc['supplier']['tin'] = 'EI00000000030'; // foreign supplier
        unset($doc['supplier']['msic_code'], $doc['supplier']['address_line_1']);

        $v = $this->validate($doc);

        $this->assertFalse($v->errors()->has('supplier.msic_code'));
        $this->assertFalse($v->errors()->has('supplier.address_line_1'));
    }

    #[Test]
    public function general_public_tin_cannot_be_used_on_a_standard_document() : void
    {
        $doc = DocumentFixture::invoice();
        $doc['buyer']['tin'] = 'EI00000000010'; // general public

        $v = $this->validate($doc);

        $this->assertTrue($v->fails());
        $this->assertSame(
            'Document with General TIN cannot be submitted as standard document',
            $v->errors()->first('buyer.tin'),
        );
    }

    #[Test]
    public function a_null_or_blank_buyer_tin_does_not_raise_a_deprecation() : void
    {
        $deprecations = [];
        set_error_handler(function ($no, $str) use (&$deprecations) {
            $deprecations[] = $str;
            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);

        try {
            foreach ([null, ''] as $tin) {
                $doc = DocumentFixture::invoice();
                $doc['buyer']['tin'] = $tin;
                $this->validate($doc)->passes();
            }

            $doc = DocumentFixture::invoice();
            unset($doc['buyer']['tin']);
            $this->validate($doc)->passes();
        }
        finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
    }

    #[Test]
    public function a_null_buyer_tin_still_fails_validation_as_before() : void
    {
        $doc = DocumentFixture::invoice();
        $doc['buyer']['tin'] = null;

        $v = $this->validate($doc);

        $this->assertTrue($v->fails());
        $this->assertTrue($v->errors()->has('buyer.tin'));
    }

    #[Test]
    public function general_public_tin_is_allowed_on_a_consolidated_document() : void
    {
        $doc = DocumentFixture::invoice(['is_consolidate' => true]);
        $doc['buyer']['tin'] = 'EI00000000010';

        $v = $this->validate($doc);

        $this->assertTrue($v->passes(), $v->errors()->first());
    }

    #[Test]
    public function a_foreign_buyer_without_a_city_is_rejected() : void
    {
        $doc = DocumentFixture::invoice();
        $doc['buyer']['tin'] = 'EI00000000020'; // foreign buyer
        unset($doc['buyer']['city']);

        $v = $this->validate($doc);

        $this->assertTrue($v->fails());
        $this->assertSame('Buyer city is required', $v->errors()->first('buyer.city'));
    }

    #[Test]
    public function a_foreign_buyer_with_a_full_address_passes() : void
    {
        $doc = DocumentFixture::invoice();
        $doc['buyer']['tin'] = 'EI00000000020';

        $v = $this->validate($doc);

        $this->assertFalse($v->errors()->has('buyer.city'));
        $this->assertTrue($v->passes(), $v->errors()->first());
    }

    #[Test]
    public function a_consolidated_document_with_004_on_every_line_passes() : void
    {
        // classifications are mandatory on every line; for consolidated it is 004
        $v = $this->validate(DocumentFixture::consolidated());

        $this->assertTrue($v->passes(), $v->errors()->first());
    }

    #[Test]
    public function an_invalid_country_is_rejected_by_the_closure_rule() : void
    {
        $v = $this->validate(DocumentFixture::invoice(['supplier' => ['country' => 'Atlantis']]));

        $this->assertTrue($v->fails());
        $this->assertContains('Invalid supplier country', $v->errors()->get('supplier.country'));
    }

    #[Test]
    public function an_invalid_state_is_rejected_by_the_closure_rule() : void
    {
        $v = $this->validate(DocumentFixture::invoice(['buyer' => ['state' => 'Nowhere']]));

        $this->assertTrue($v->fails());
        $this->assertContains('Invalid buyer state', $v->errors()->get('buyer.state'));
    }
}
