<?php

namespace Jiannius\Myinvois\Helpers;

class UBL
{
    /** LHDN's maximum length of a line description (invoice v1.1) */
    public const MAX_DESCRIPTION_LENGTH = 300;

    /**
     * Refuse a line description MyInvois does not allow. It is never cut: the wording of an
     * invoice is not the package's to change.
     *
     * @throws \InvalidArgumentException
     */
    public static function assertDescriptionLengths(iterable $documents) : void
    {
        foreach ($documents as $document) {
            foreach (collect(data_get($document, 'line_items', []))->values() as $i => $item) {
                $error = self::getDescriptionLengthError(data_get($item, 'description'), $i + 1, data_get($document, 'number'));

                if ($error) throw new \InvalidArgumentException($error);
            }
        }
    }

    /**
     * What is wrong with the length of a line's description, counted as it is sent
     * (sanitized), or null. The validator and the submission both say it this way.
     */
    public static function getDescriptionLengthError($description, int $line, $number = null) : ?string
    {
        $length = mb_strlen((string) self::sanitize($description), 'UTF-8');

        if ($length <= self::MAX_DESCRIPTION_LENGTH) return null;

        return sprintf(
            'Line %d%s has a description of %d characters. MyInvois allows at most %d.',
            $line, $number ? " of $number" : '', $length, self::MAX_DESCRIPTION_LENGTH,
        );
    }

    /**
     * Determine whether a document is a consolidated e-invoice.
     *
     * A document is consolidated if either:
     *   - the explicit `is_consolidate` flag is truthy, or
     *   - every line item has exactly one classification with code '004'
     *     (the LHDN marker code for "consolidated e-invoice").
     *
     * The flag form is preferred; the classification form is kept for
     * backwards compatibility with callers that pre-date the flag.
     */
    public static function isConsolidated($document) : bool
    {
        if (data_get($document, 'is_consolidate')) return true;

        $codes = collect(data_get($document, 'line_items', []))
            ->pluck('classifications')
            ->collapse()
            ->pluck('code')
            ->unique();

        return $codes->count() === 1 && $codes->first() === '004';
    }

    /**
     * Build the UBL document schema
     */
    public static function build($data)
    {
        $schema = [];
        $schema = self::getDocumentEssentialSchema($schema, $data);
        $schema = self::getDocumentCurrencySchema($schema, $data);
        $schema = self::getDocumentBillingPeriodSchema($schema, $data);
        $schema = self::getDocumentReferencesSchema($schema, $data);
        $schema = self::getDocumentSupplierSchema($schema, $data);
        $schema = self::getDocumentBuyerSchema($schema, $data);
        $schema = self::getDocumentShippingSchema($schema, $data);
        $schema = self::getDocumentPaymentModeSchema($schema, $data);
        $schema = self::getDocumentPrepaidSchema($schema, $data);
        $schema = self::getDocumentChargesAndDiscountsSchema($schema, $data);
        $schema = self::getDocumentTotalsSchema($schema, $data);
        $schema = self::getDocumentLineItemsSchema($schema, $data);

        return $schema;
    }

    /**
     * Get the essential schema for the document
     */
    public static function getDocumentEssentialSchema($schema, $data)
    {
        $date = data_get($data, 'issued_at');
        $date = is_string($date) ? new \Carbon\Carbon($date) : $date;

        data_set($schema, '_D', 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2');
        data_set($schema, '_A', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        data_set($schema, '_B', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        data_set($schema, 'Invoice.0.ID.0._', data_get($data, 'number'));
        data_set($schema, 'Invoice.0.IssueDate.0._', $date?->toDateString());
        data_set($schema, 'Invoice.0.IssueTime.0._', $date?->format('H:i:sp'));
        data_set($schema, 'Invoice.0.InvoiceTypeCode.0._', data_get($data, 'document_type'));
        data_set($schema, 'Invoice.0.InvoiceTypeCode.0.listVersionID', data_get($data, 'document_version'));

        if (data_get($data, 'original_document_uuid')) {
            data_set($schema, 'Invoice.0.BillingReference.0.InvoiceDocumentReference.0.ID.0._', data_get($data, 'original_number'));
            data_set($schema, 'Invoice.0.BillingReference.0.InvoiceDocumentReference.0.UUID.0._', data_get($data, 'original_document_uuid'));
        }

        return $schema;
    }

    /**
     * Get the currency schema for the document
     */
    public static function getDocumentCurrencySchema($schema, $data)
    {
        $currency = data_get($data, 'currency');
        $rate = data_get($data, 'currency_rate');

        data_set($schema, 'Invoice.0.DocumentCurrencyCode.0._', $currency);
        data_set($schema, 'Invoice.0.TaxCurrencyCode.0._', $currency);

        if ($rate) {
            data_set($schema, 'Invoice.0.TaxExchangeRate.0.CalculationRate.0._', $rate);
            data_set($schema, 'Invoice.0.TaxExchangeRate.0.SourceCurrencyCode.0._', $currency);
            data_set($schema, 'Invoice.0.TaxExchangeRate.0.TargetCurrencyCode.0._', 'MYR');
        }

        return $schema;
    }

    /**
     * Get the supplier schema for the document
     */
    public static function getDocumentSupplierSchema($schema, $data)
    {
        $supplier = data_get($data, 'supplier');

        throw_if(!$supplier, \Exception::class, 'Missing supplier');

        $supplier = collect($supplier)->map(fn ($val) => self::sanitize($val))->toArray();

        data_set($schema, 'Invoice.0.AccountingSupplierParty.0.Party.0.PartyLegalEntity.0.RegistrationName.0._', data_get($supplier, 'name'));

        foreach (self::getDocumentTINSubschema($supplier) as $key => $val) {
            data_set($schema, 'Invoice.0.AccountingSupplierParty.0.Party.0.'.$key, $val);
        }

        foreach (self::getDocumentAddressSubschema($supplier) as $key => $val) {
            data_set($schema, 'Invoice.0.AccountingSupplierParty.0.Party.0.'.$key, $val);
        }

        foreach (self::getDocumentContactSubschema($supplier) as $key => $val) {
            data_set($schema, 'Invoice.0.AccountingSupplierParty.0.Party.0.'.$key, $val);
        }

        if ($acc = data_get($supplier, 'bank_account_number')) {
            data_set($schema, 'Invoice.0.PaymentMeans.0.PayeeFinancialAccount.0.ID.0._', $acc);
        }

        if ($certex = data_get($supplier, 'certex')) { // authorized certified exporter
            data_set($schema, 'Invoice.0.AccountingSupplierParty.0.AdditionalAccountID.0._', $certex);
            data_set($schema, 'Invoice.0.AccountingSupplierParty.0.AdditionalAccountID.0.schemeAgencyName', 'CertEX');
        }

        // Malaysia Standard Industrial Classification
        if ($msicCode = data_get($supplier, 'msic_code')) {
            data_set($schema, 'Invoice.0.AccountingSupplierParty.0.Party.0.IndustryClassificationCode.0._', $msicCode);

            if ($msicDescription = data_get($supplier, 'msic_description')) {
                data_set($schema, 'Invoice.0.AccountingSupplierParty.0.Party.0.IndustryClassificationCode.0.name', $msicDescription);
            }
        }

        return $schema;
    }

    /**
     * Get the buyer schema for the document
     */
    public static function getDocumentBuyerSchema($schema, $data)
    {
        $buyer = data_get($data, 'buyer');

        throw_if(!$buyer, \Exception::class, 'Missing buyer');

        $buyer = collect($buyer)->map(fn ($val) => self::sanitize($val))->toArray();

        data_set($schema, 'Invoice.0.AccountingCustomerParty.0.Party.0.PartyLegalEntity.0.RegistrationName.0._', data_get($buyer, 'name'));

        foreach (self::getDocumentTINSubschema($buyer) as $key => $val) {
            data_set($schema, 'Invoice.0.AccountingCustomerParty.0.Party.0.'.$key, $val);
        }

        foreach (self::getDocumentAddressSubschema($buyer) as $key => $val) {
            data_set($schema, 'Invoice.0.AccountingCustomerParty.0.Party.0.'.$key, $val);
        }

        foreach (self::getDocumentContactSubschema($buyer) as $key => $val) {
            data_set($schema, 'Invoice.0.AccountingCustomerParty.0.Party.0.'.$key, $val);
        }

        return $schema;
    }

    /**
     * Get the billing period schema for the document
     */
    public static function getDocumentBillingPeriodSchema($schema, $data)
    {
        $billing = data_get($data, 'billing');

        $start = data_get($billing, 'start_at');
        $start = is_string($start) ? new \Carbon\Carbon($start) : $start;

        $end = data_get($billing, 'end_at');
        $end = is_string($end) ? new \Carbon\Carbon($end) : $end;

        foreach(collect([
            'Invoice.0.InvoicePeriod.0.StartDate.0._' => $start?->toDateString(),
            'Invoice.0.InvoicePeriod.0.EndDate.0._' => $end?->toDateString(),
            'Invoice.0.InvoicePeriod.0.Description.0._' => data_get($billing, 'frequency'), // Daily, Weekly, Biweekly, Monthly, Bimonthly, Quarterly, Half-yearly, Yearly, Others / Not Applicable
            'Invoice.0.BillingReference.0.AdditionalDocumentReference.0.ID.0._' => data_get($billing, 'reference'),
        ])->filter() as $key => $val) {
            data_set($schema, $key, $val);
        }

        return $schema;
    }

    /**
     * Get the references schema for the document
     */
    public static function getDocumentReferencesSchema($schema, $data)
    {
        $refs = data_get($data, 'references');

        if (!$refs) return $schema;

        // counts only the references written: a gap would send the list as a JSON object
        $i = 0;

        foreach ($refs as $ref) {
            $type = self::sanitize(data_get($ref, 'type'));
            $value = self::sanitize(data_get($ref, 'value'));

            if (!$type || !$value || !in_array($type, ['CUSTOMS', 'INCOTERMS', 'FTA'], true)) continue;

            if ($type === 'CUSTOMS') {
                data_set($schema, 'Invoice.0.AdditionalDocumentReference.'.$i.'.DocumentType.0._', 'CustomsImportForm');
                data_set($schema, 'Invoice.0.AdditionalDocumentReference.'.$i.'.ID.0._', str($value)->replace('/', ',')->toString());
            }
            else if ($type === 'INCOTERMS') {
                data_set($schema, 'Invoice.0.AdditionalDocumentReference.'.$i.'.ID.0._', $value);
            }
            else if ($type === 'FTA') {
                data_set($schema, 'Invoice.0.AdditionalDocumentReference.'.$i.'.DocumentType.0._', 'FreeTradeAgreement');
                data_set($schema, 'Invoice.0.AdditionalDocumentReference.'.$i.'.ID.0._', 'FTA');
                data_set($schema, 'Invoice.0.AdditionalDocumentReference.'.$i.'.DocumentDescription.0._', $value);
            }

            $i++;
        }

        return $schema;
    }

    /**
     * Get the shipping schema for the document
     */
    public static function getDocumentShippingSchema($schema, $data)
    {
        $shipping = data_get($data, 'shipping');
        $currency = data_get($data, 'currency');

        if (!$shipping) return $schema;

        if ($name = self::sanitize(data_get($shipping, 'name'))) {
            data_set($schema, 'Invoice.0.Delivery.0.DeliveryParty.0.PartyLegalEntity.0.RegistrationName.0._', $name);
        }

        foreach (self::getDocumentTINSubschema($shipping) as $key => $val) {
            data_set($schema, 'Invoice.0.Delivery.0.DeliveryParty.0.'.$key, $val);
        }

        foreach (self::getDocumentAddressSubschema($shipping) as $key => $val) {
            data_set($schema, 'Invoice.0.Delivery.0.DeliveryParty.0.'.$key, $val);
        }

        if ($ref = self::sanitize(data_get($shipping, 'reference'))) {
            data_set($schema, 'Invoice.0.Delivery.0.Shipment.0.ID.0._', $ref);
        }

        if ($amount = data_get($shipping, 'amount')) {
            data_set($schema, 'Invoice.0.Delivery.0.Shipment.0.FreightAllowanceCharge.0.ChargeIndicator.0._', true);
            data_set($schema, 'Invoice.0.Delivery.0.Shipment.0.FreightAllowanceCharge.0.Amount.0._', $amount);
            data_set($schema, 'Invoice.0.Delivery.0.Shipment.0.FreightAllowanceCharge.0.Amount.0.currencyID', $currency);
        }

        if ($desc = self::sanitize(data_get($shipping, 'description'))) {
            data_set($schema, 'Invoice.0.Delivery.0.Shipment.0.FreightAllowanceCharge.0.AllowanceChargeReason.0._', $desc);
        }

        return $schema;
    }

    /**
     * Get the prepaid schema for the document
     */
    public static function getDocumentPrepaidSchema($schema, $data)
    {
        $prepaid = data_get($data, 'prepaid');
        $currency = data_get($data, 'currency');

        if ($ref = self::sanitize(data_get($prepaid, 'reference'))) {
            data_set($schema, 'Invoice.0.PrepaidPayment.0.ID.0._', $ref);
        }

        if ($amount = data_get($prepaid, 'amount')) {
            data_set($schema, 'Invoice.0.PrepaidPayment.0.PaidAmount.0._', $amount);
            data_set($schema, 'Invoice.0.PrepaidPayment.0.PaidAmount.0.currencyID', $currency);
        }

        if ($dt = data_get($prepaid, 'paid_at')) {
            $dt = is_string($dt) ? new \Carbon\Carbon($dt) : $dt;
            data_set($schema, 'Invoice.0.PrepaidPayment.0.PaidDate.0._', $dt->toDateString());
            data_set($schema, 'Invoice.0.PrepaidPayment.0.PaidTime.0._', $dt->format('H:i:sp'));
        }

        return $schema;
    }

    /**
     * Get the payment mode schema for the document
     */
    public static function getDocumentPaymentModeSchema($schema, $data)
    {
        if ($paymode = self::sanitize(data_get($data, 'payment_mode'))) {
            data_set($schema, 'Invoice.0.PaymentMeans.0.PaymentMeansCode.0._', $paymode);
        }

        if ($payterm = self::sanitize(data_get($data, 'payment_term'))) {
            data_set($schema, 'Invoice.0.PaymentTerms.0.Note.0._', $payterm);
        }

        return $schema;
    }

    /**
     * Get the charges and discounts schema for the document
     */
    public static function getDocumentChargesAndDiscountsSchema($schema, $data)
    {
        $charges = data_get($data, 'charges', []);
        $discounts = data_get($data, 'discounts', []);
        $currency = data_get($data, 'currency');
        // values(): concat() keeps the first list's keys, and a gap would send an object
        $items = collect($charges)->values()->concat(
            collect($discounts)->map(fn ($discount) => [...$discount, 'is_discount' => true])
        );

        foreach ($items as $i => $item) {
            data_set($schema, 'Invoice.0.AllowanceCharge.'.$i.'.ChargeIndicator.0._', data_get($item, 'is_discount') ? false : true);

            if ($amount = data_get($item, 'amount')) {
                data_set($schema, 'Invoice.0.AllowanceCharge.'.$i.'.Amount.0._', $amount);
                data_set($schema, 'Invoice.0.AllowanceCharge.'.$i.'.Amount.0.currencyID', $currency);
            }

            if ($desc = self::sanitize(data_get($item, 'description'))) {
                data_set($schema, 'Invoice.0.AllowanceCharge.'.$i.'.AllowanceChargeReason.0._', $desc);
            }
        }

        return $schema;
    }

    /**
     * Get the totals schema for the document
     */
    public static function getDocumentTotalsSchema($schema, $data)
    {
        $currency = data_get($data, 'currency');

        foreach (self::getDocumentTaxesSubschema(data_get($data, 'taxes', []), $currency) as $key => $val) {
            data_set($schema, 'Invoice.0.'.$key, $val);
        }

        $subtotal = data_get($data, 'subtotal');
        $grandTotal = data_get($data, 'grand_total');
        $payableTotal = data_get($data, 'payable_total') ?? $grandTotal;

        data_set($schema, 'Invoice.0.LegalMonetaryTotal.0.TaxExclusiveAmount.0._', $subtotal);
        data_set($schema, 'Invoice.0.LegalMonetaryTotal.0.TaxExclusiveAmount.0.currencyID', $currency);

        data_set($schema, 'Invoice.0.LegalMonetaryTotal.0.TaxInclusiveAmount.0._', $grandTotal);
        data_set($schema, 'Invoice.0.LegalMonetaryTotal.0.TaxInclusiveAmount.0.currencyID', $currency);

        // optional rounding adjustment (e.g. Malaysia 5-sen rounding). UBL 2.1 orders it
        // after TaxInclusiveAmount and immediately before PayableAmount. The caller keeps
        // the figures consistent: grand_total = before rounding, payable_total = after.
        // The value is rounded to 2dp here (callers should already pass it rounded) so float
        // noise like -0.009999999999999787 never reaches the payload; a value that rounds to
        // zero (e.g. 0.004) emits nothing.
        $payableRounding = data_get($data, 'payable_rounding');
        $payableRounding = is_numeric($payableRounding) ? round((float) $payableRounding, 2) : 0.0;

        if ($payableRounding != 0) {
            data_set($schema, 'Invoice.0.LegalMonetaryTotal.0.PayableRoundingAmount.0._', $payableRounding);
            data_set($schema, 'Invoice.0.LegalMonetaryTotal.0.PayableRoundingAmount.0.currencyID', $currency);
        }

        data_set($schema, 'Invoice.0.LegalMonetaryTotal.0.PayableAmount.0._', $payableTotal);
        data_set($schema, 'Invoice.0.LegalMonetaryTotal.0.PayableAmount.0.currencyID', $currency);

        return $schema;
    }

    /**
     * Get the line items schema for the document
     */
    public static function getDocumentLineItemsSchema($schema, $data)
    {
        $currency = data_get($data, 'currency');
        $isConsolidated = self::isConsolidated($data);

        // values(): gaps in the caller's keys (a filtered collection) would send an object
        foreach (collect(data_get($data, 'line_items', []))->values() as $i => $item) {
            data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.ID.0._', (string) str($i + 1)->padLeft(3, '0'));
            data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.InvoicedQuantity.0._', data_get($item, 'qty'));

            if ($uom = data_get($item, 'uom')) {
                data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.InvoicedQuantity.0.unitCode', $uom);
            }

            data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.Item.0.Description.0._', self::sanitize(data_get($item, 'description')));
            data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.Price.0.PriceAmount.0._', data_get($item, 'unit_price'));
            data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.Price.0.PriceAmount.0.currencyID', $currency);

            if ($country = Code::countries()->value(data_get($item, 'country'))) {
                data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.Item.0.OriginCountry.0.IdentificationCode.0._', $country);
            }

            if ($isConsolidated) {
                // Consolidated e-invoices must emit a single classification with code 004
                // (LHDN rule). Per-line classifications and tariffs are ignored here.
                data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.Item.0.CommodityClassification.0.ItemClassificationCode.0._', '004');
                data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.Item.0.CommodityClassification.0.ItemClassificationCode.0.listID', 'CLASS');
            }
            else {
                foreach (collect(data_get($item, 'classifications'))->values()->concat(
                    collect(data_get($item, 'tariffs'))->map(fn ($tariff) => [...$tariff, 'is_tariff' => true])
                ) as $j => $classification) {
                    $isTariff = data_get($classification, 'is_tariff');
                    $code = data_get($classification, 'code');

                    // listID=CLASS values come from the MyInvois classification list
                    // (001-045) so resolve label->code; listID=PTC values are
                    // Harmonized System / customs tariff codes (e.g. 9800.00.0010)
                    // and must be emitted verbatim, not looked up in the CLASS list.
                    $code = $isTariff ? $code : Code::classifications()->value($code);

                    data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.Item.0.CommodityClassification.'.$j.'.ItemClassificationCode.0._', $code);
                    data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.Item.0.CommodityClassification.'.$j.'.ItemClassificationCode.0.listID', $isTariff ? 'PTC' : 'CLASS');
                }
            }

            foreach (self::getDocumentTaxesSubschema(data_get($item, 'taxes', []), $currency) as $key => $val) {
                data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.'.$key, $val);
            }

            // subtotal - qty * unit price
            data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.ItemPriceExtension.0.Amount.0._', data_get($item, 'subtotal'));
            data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.ItemPriceExtension.0.Amount.0.currencyID', $currency);
            
            // total excluding tax - subtotal - discount
            data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.LineExtensionAmount.0._', self::roundMoney(data_get($item, 'subtotal') - data_get($item, 'discount.amount', 0)));
            data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.LineExtensionAmount.0.currencyID', $currency);

            if (data_get($item, 'discount')) {
                data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.AllowanceCharge.0.ChargeIndicator.0._', false);
                data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.AllowanceCharge.0.Amount.0._', data_get($item, 'discount.amount'));
                data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.AllowanceCharge.0.Amount.0.currencyID', $currency);
                
                if (data_get($item, 'discount.description')) {
                    data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.AllowanceCharge.0.AllowanceChargeReason.0._', self::sanitize(data_get($item, 'discount.description')));
                }

                if (data_get($item, 'discount.rate')) {
                    data_set($schema, 'Invoice.0.InvoiceLine.'.$i.'.AllowanceCharge.0.MultiplierFactorNumeric.0._', data_get($item, 'discount.rate'));
                }
            }
        }

        return $schema;
    }

    /**
     * Get the TIN subschema for the document
     */
    public static function getDocumentTINSubschema($data)
    {
        return collect([
            ['TIN', data_get($data, 'tin')],
            (
                match (true) {
                    !empty(data_get($data, 'nric')) => ['NRIC', data_get($data, 'nric')],
                    !empty(data_get($data, 'passport')) => ['PASSPORT', data_get($data, 'passport')],
                    !empty(data_get($data, 'army')) => ['ARMY', data_get($data, 'army')],
                    default => ['BRN', data_get($data, 'brn')],
                }
            ),
            ['SST', data_get($data, 'sst')],
            ['TTX', data_get($data, 'ttx')],
        ])->mapWithKeys(fn ($val, $i) => [
            'PartyIdentification.'.$i.'.ID.0._' => data_get($val, 1) ?? 'NA',
            'PartyIdentification.'.$i.'.ID.0.schemeID' => data_get($val, 0),
        ])->toArray();
    }

    /**
     * Get the contact subschema for the document
     */
    public static function getDocumentContactSubschema($data)
    {
        $phone = data_get($data, 'phone');
        $phone = $phone ? preg_replace('/[^0-9.]+/', '', $phone) : null;
        $phone = $phone ? (string) str($phone)->start('+') : 'NA';

        return collect([
            'Contact.0.Telephone.0._' => $phone,
            'Contact.0.ElectronicMail.0._' => self::sanitize(data_get($data, 'email')) ?? '',
        ])->filter()->toArray();
    }

    /**
     * Get the address subschema for the document
     */
    public static function getDocumentAddressSubschema($data)
    {
        $data = collect($data)->map(fn ($val) => self::sanitize($val))->toArray();

        // AddressLine must stay a JSON list, so the filled lines take consecutive positions.
        // 'NA' only when there are none: LHDN expects no other address lines beside it.
        $lines = array_values(array_filter(
            [data_get($data, 'address_line_1'), data_get($data, 'address_line_2'), data_get($data, 'address_line_3')],
            fn ($line) => (string) $line !== '',
        )) ?: ['NA'];

        $schema = collect($lines)->mapWithKeys(fn ($line, $i) => ["PostalAddress.0.AddressLine.$i.Line.0._" => $line]);

        $schema = $schema->merge(collect([
            'PostalAddress.0.CityName.0._' => data_get($data, 'city') ?? '',
            'PostalAddress.0.PostalZone.0._' => data_get($data, 'postcode') ?? '',
            'PostalAddress.0.CountrySubentityCode.0._' => data_get($data, 'state')
                ? (Code::states()->value(data_get($data, 'state')) ?? data_get($data, 'state'))
                : Code::states()->value('Not Applicable'),
        ])->filter());

        if ($country = Code::countries()->value(data_get($data, 'country'))) {
            $schema->put('PostalAddress.0.Country.0.IdentificationCode.0._', $country);
            $schema->put('PostalAddress.0.Country.0.IdentificationCode.0.listID', 'ISO3166-1');
            $schema->put('PostalAddress.0.Country.0.IdentificationCode.0.listAgencyID', '6');
        }

        return $schema->toArray();
    }

    /**
     * Get the taxes subschema for the document
     */
    public static function getDocumentTaxesSubschema($taxes, $currency)
    {
        // values(): a gap in the caller's keys would send TaxSubtotal as an object
        $taxes = collect($taxes)->values()->all();

        if (!$taxes) {
            $taxes = [[
                'code' => Code::taxes()->value('Not Applicable'),
                'name' => 'Not Applicable',
                'amount' => 0,
                'taxable_amount' => 0,
            ]];
        }

        $schema = collect();
        $total = self::roundMoney(collect($taxes)->sum('amount'));

        $schema->put('TaxTotal.0.TaxAmount.0._', $total);
        $schema->put('TaxTotal.0.TaxAmount.0.currencyID', $currency);

        foreach ($taxes as $i => $tax) {
            $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.TaxCategory.0.ID.0._', data_get($tax, 'code'));
            $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.TaxCategory.0.TaxScheme.0.ID.0._', 'OTH');
            $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.TaxCategory.0.TaxScheme.0.ID.0.schemeID', 'UN/ECE 5153');
            $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.TaxCategory.0.TaxScheme.0.ID.0.schemeAgencyID', '6');

            if ($reason = self::sanitize(data_get($tax, 'exemption_reason'))) {
                $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.TaxCategory.0.TaxExemptionReason.0._', $reason);
            }

            $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.TaxableAmount.0._', data_get($tax, 'taxable_amount') ?? 0);
            $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.TaxableAmount.0.currencyID', $currency);

            $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.TaxAmount.0._', data_get($tax, 'amount') ?? 0);
            $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.TaxAmount.0.currencyID', $currency);

            if ($rate = data_get($tax, 'rate')) {
                $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.Percent.0._', $rate);
            }
            else if (data_get($tax, 'fixed_rate_base_unit_measure')) {
                $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.BaseUnitMeasure.0._', data_get($tax, 'fixed_rate_base_unit_measure'));
                $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.BaseUnitMeasure.0.unitCode', data_get($tax, 'fixed_rate_base_unit_measure_code'));
                $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.PerUnitAmount.0._', data_get($tax, 'fixed_rate_per_unit_amount'));
                $schema->put('TaxTotal.0.TaxSubtotal.'.$i.'.PerUnitAmount.0.currencyID', $currency);
            }
        }

        return $schema;
    }

    /**
     * Round a computed money value to 2dp, so float noise like 272.84000000000003
     * never reaches the payload. Integers are already exact and stay integers.
     */
    protected static function roundMoney($amount)
    {
        return is_float($amount) ? round($amount, 2) : $amount;
    }

    /**
     * Sanitize string value
     */
    public static function sanitize($string)
    {
        if (!$string) return $string;

        // Remove invisible/zero-width characters
        $string = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $string);

        // Remove control characters
        $string = preg_replace('/[\x00-\x1F\x7F]/u', '', $string);

        // Replace all types of spaces with regular space
        $string = preg_replace('/\p{Z}+/u', ' ', $string);

        // Normalize multiple spaces
        $string = preg_replace('/\s+/', ' ', $string);

        // remove all leading and ending spaces
        $string = trim($string);

        // make sure the string is in utf-8
        $string = mb_convert_encoding($string, 'UTF-8', mb_detect_encoding($string, "UTF-8, ISO-8859-1, Windows-1252", true));

        return $string;
    }

    /**
     * Accept UBL schema and restore to regular data
     */
    public static function restore($raw)
    {
        return str($raw)->startsWith('<Invoice ')
            ? self::restoreXml(Xml::toArray($raw))
            : self::restoreJson(json_decode($raw, true));
    }

    /**
     * Restore XML to regular data
     */
    public static function restoreXml($ubl)
    {
        $data['number'] = data_get($ubl, 'Invoice.ID');
        // ID may carry a schemeID attribute in third-party XML → read .value first.
        $data['original_number'] = data_get($ubl, 'Invoice.BillingReference.InvoiceDocumentReference.ID.value') ?? data_get($ubl, 'Invoice.BillingReference.InvoiceDocumentReference.ID');
        $data['original_document_uuid'] = data_get($ubl, 'Invoice.BillingReference.InvoiceDocumentReference.UUID');

        $data['issued_at'] = new \Carbon\CarbonImmutable(collect([
            data_get($ubl, 'Invoice.IssueDate'),
            data_get($ubl, 'Invoice.IssueTime'),
        ])->filter()->join('T'));

        $data['document_type'] = Code::documentTypes()->label(data_get($ubl, 'Invoice.InvoiceTypeCode.value'));
        $data['document_version'] = data_get($ubl, 'Invoice.InvoiceTypeCode.@attributes.listVersionID');
        // DocumentCurrencyCode may carry a listID attribute in third-party XML → read .value
        // first (saved to a string column, so an array throws "Array to string conversion").
        $data['currency'] = data_get($ubl, 'Invoice.DocumentCurrencyCode.value') ?? data_get($ubl, 'Invoice.DocumentCurrencyCode');
        $data['currency_rate'] = data_get($ubl, 'Invoice.TaxExchangeRate.CalculationRate');

        $data['supplier'] = [
            'name' => data_get($ubl, 'Invoice.AccountingSupplierParty.Party.PartyLegalEntity.RegistrationName'),

            ...collect(['TIN', 'NRIC', 'BRN', 'SST', 'TTX'])->mapWithKeys(function ($name) use ($ubl) {
                $ublitems = data_get($ubl, 'Invoice.AccountingSupplierParty.Party.PartyIdentification');
                $field = collect($ublitems)->filter(fn ($ublitem) => data_get($ublitem, 'ID.@attributes.schemeID') === $name)->first();
                $value = data_get($field, 'ID.value');

                return [strtolower($name) => $value];
            })->toArray(),

            'email' => data_get($ubl, 'Invoice.AccountingSupplierParty.Party.Contact.ElectronicMail'),
            'phone' => data_get($ubl, 'Invoice.AccountingSupplierParty.Party.Contact.Telephone'),
            'bank_account_number' => data_get($ubl, 'Invoice.PaymentMeans.PayeeFinancialAccount.ID'),
            // if address has only one line, the array itself is line 1
            'address_line_1' => data_get($ubl, 'Invoice.AccountingSupplierParty.Party.PostalAddress.AddressLine.Line') ?? data_get($ubl, 'Invoice.AccountingSupplierParty.Party.PostalAddress.AddressLine.0.Line'),
            'address_line_2' => data_get($ubl, 'Invoice.AccountingSupplierParty.Party.PostalAddress.AddressLine.1.Line'),
            'address_line_3' => data_get($ubl, 'Invoice.AccountingSupplierParty.Party.PostalAddress.AddressLine.2.Line'),
            'postcode' => data_get($ubl, 'Invoice.AccountingSupplierParty.Party.PostalAddress.PostalZone'),
            'city' => data_get($ubl, 'Invoice.AccountingSupplierParty.Party.PostalAddress.CityName'),
            // CountrySubentityCode may carry an attribute in third-party XML, shaping it as
            // ['value'=>.., '@attributes'=>..]; read .value first. Casting the array to string
            // (below) would otherwise throw "Array to string conversion".
            'state' => Code::states()->value((string) (data_get($ubl, 'Invoice.AccountingSupplierParty.Party.PostalAddress.CountrySubentityCode.value') ?? data_get($ubl, 'Invoice.AccountingSupplierParty.Party.PostalAddress.CountrySubentityCode'))),
            'country' => Code::countries()->value((string) data_get($ubl, 'Invoice.AccountingSupplierParty.Party.PostalAddress.Country.IdentificationCode.value')),
            'certex' => data_get($ubl, 'Invoice.AccountingSupplierParty.AdditionalAccountID.value') ?? data_get($ubl, 'Invoice.AccountingSupplierParty.AdditionalAccountID'),
            'msic_code' => data_get($ubl, 'Invoice.AccountingSupplierParty.Party.IndustryClassificationCode.value'),
            'msic_description' => data_get($ubl, 'Invoice.AccountingSupplierParty.Party.IndustryClassificationCode.@attributes.name'),
        ];

        $data['buyer'] = [
            'name' => data_get($ubl, 'Invoice.AccountingCustomerParty.Party.PartyLegalEntity.RegistrationName'),

            ...collect(['TIN', 'NRIC', 'BRN', 'SST', 'TTX'])->mapWithKeys(function ($name) use ($ubl) {
                $ublitems = data_get($ubl, 'Invoice.AccountingCustomerParty.Party.PartyIdentification');
                $field = collect($ublitems)->filter(fn ($ublitem) => data_get($ublitem, 'ID.@attributes.schemeID') === $name)->first();
                $value = data_get($field, 'ID.value');

                return [strtolower($name) => $value];
            })->toArray(),

            'email' => data_get($ubl, 'Invoice.AccountingCustomerParty.Party.Contact.ElectronicMail'),
            'phone' => data_get($ubl, 'Invoice.AccountingCustomerParty.Party.Contact.Telephone'),
            // if address has only one line, the array itself is line 1
            'address_line_1' => data_get($ubl, 'Invoice.AccountingCustomerParty.Party.PostalAddress.AddressLine.Line') ?? data_get($ubl, 'Invoice.AccountingCustomerParty.Party.PostalAddress.AddressLine.0.Line'),
            'address_line_2' => data_get($ubl, 'Invoice.AccountingCustomerParty.Party.PostalAddress.AddressLine.1.Line'),
            'address_line_3' => data_get($ubl, 'Invoice.AccountingCustomerParty.Party.PostalAddress.AddressLine.2.Line'),
            'postcode' => data_get($ubl, 'Invoice.AccountingCustomerParty.Party.PostalAddress.PostalZone'),
            'city' => data_get($ubl, 'Invoice.AccountingCustomerParty.Party.PostalAddress.CityName'),
            // CountrySubentityCode may carry an attribute in third-party XML — read .value first.
            'state' => Code::states()->value((string) (data_get($ubl, 'Invoice.AccountingCustomerParty.Party.PostalAddress.CountrySubentityCode.value') ?? data_get($ubl, 'Invoice.AccountingCustomerParty.Party.PostalAddress.CountrySubentityCode'))),
            'country' => Code::countries()->value((string) data_get($ubl, 'Invoice.AccountingCustomerParty.Party.PostalAddress.Country.IdentificationCode.value')),
            'certex' => data_get($ubl, 'Invoice.AccountingCustomerParty.AdditionalAccountID.value') ?? data_get($ubl, 'Invoice.AccountingCustomerParty.AdditionalAccountID'),
            'msic_code' => data_get($ubl, 'Invoice.AccountingCustomerParty.Party.IndustryClassificationCode.value'),
            'msic_description' => data_get($ubl, 'Invoice.AccountingCustomerParty.Party.IndustryClassificationCode.@attributes.name'),
        ];   

        $data['billing'] = [
            'start_at' => data_get($ubl, 'Invoice.InvoicePeriod.StartDate'),
            'end_at' => data_get($ubl, 'Invoice.InvoicePeriod.EndDate'),
            // Description may carry a languageID attribute in third-party XML → read .value first.
            'frequency' => data_get($ubl, 'Invoice.InvoicePeriod.Description.value') ?? data_get($ubl, 'Invoice.InvoicePeriod.Description'),
            // ID may carry an attribute in third-party XML → read .value first.
            'reference' => data_get($ubl, 'Invoice.BillingReference.AdditionalDocumentReference.ID.value') ?? data_get($ubl, 'Invoice.BillingReference.AdditionalDocumentReference.ID'),
        ];

        // A single AdditionalDocumentReference is shaped by xmlToArray as an assoc array (not a
        // numeric list); iterating it directly would map its child KEYS as bogus references.
        // Guard single-vs-multiple like taxes/line-items, and read .value first for attr-bearing
        // ID/DocumentType/DocumentDescription in third-party XML.
        $references = data_get($ubl, 'Invoice.AdditionalDocumentReference');
        $isMultipleReferences = collect($references)->keys()->every(fn ($key) => is_numeric($key));

        $data['references'] = collect(blank($references) ? [] : ($isMultipleReferences ? $references : [$references]))
            ->map(fn ($item) => [
                'reference' => data_get($item, 'ID.value') ?? data_get($item, 'ID'),
                'type' => data_get($item, 'DocumentType.value') ?? data_get($item, 'DocumentType'),
                'description' => data_get($item, 'DocumentDescription.value') ?? data_get($item, 'DocumentDescription'),
            ])
            ->toArray();


        // PaymentMeansCode may carry a listID attribute in third-party XML → read .value first.
        $data['payment_mode'] = data_get($ubl, 'Invoice.PaymentMeans.PaymentMeansCode.value') ?? data_get($ubl, 'Invoice.PaymentMeans.PaymentMeansCode');
        if ($data['payment_mode']) $data['payment_mode'] = Code::paymentModes()->value($data['payment_mode']);

        // Note may carry a languageID attribute in third-party XML → read .value first.
        $data['payment_term'] = data_get($ubl, 'Invoice.PaymentTerms.Note.value') ?? data_get($ubl, 'Invoice.PaymentTerms.Note');
            
        $data['prepaid'] = [
            // PaidAmount carries a currencyID attribute, so xmlToArray shapes it as
            // ['value'=>.., '@attributes'=>..]; read .value first (the bare element is
            // only the scalar when there is no attribute).
            'amount' => data_get($ubl, 'Invoice.PrepaidPayment.PaidAmount.value') ?? data_get($ubl, 'Invoice.PrepaidPayment.PaidAmount'),

            'paid_at' => collect([
                data_get($ubl, 'Invoice.PrepaidPayment.PaidDate'),
                data_get($ubl, 'Invoice.PrepaidPayment.PaidTime'),
            ])->filter()->join('T'),

            'reference' => data_get($ubl, 'Invoice.PrepaidPayment.ID'),
        ];

        // A single AllowanceCharge is shaped by xmlToArray as an assoc array (not a numeric
        // list); guard single-vs-multiple like taxes/line-items so one charge/discount isn't
        // silently dropped by the filters below.
        $allowanceCharges = data_get($ubl, 'Invoice.AllowanceCharge');
        $isMultipleAllowanceCharges = collect($allowanceCharges)->keys()->every(fn ($key) => is_numeric($key));
        $allowanceCharges = blank($allowanceCharges) ? [] : ($isMultipleAllowanceCharges ? $allowanceCharges : [$allowanceCharges]);

        $data['charges'] = collect($allowanceCharges)
            ->filter(fn ($item) => data_get($item, 'ChargeIndicator'))
            ->values()
            // Amount carries a currencyID attribute, so xmlToArray shapes it as
            // ['value'=>.., '@attributes'=>..]; read .value first.
            ->map(fn ($item) => [
                'amount' => data_get($item, 'Amount.value') ?? data_get($item, 'Amount'),
                'description' => data_get($item, 'AllowanceChargeReason.value') ?? data_get($item, 'AllowanceChargeReason'),
            ])
            ->toArray();

        $data['discounts'] = collect($allowanceCharges)
            ->filter(fn ($item) => !(data_get($item, 'ChargeIndicator')))
            ->values()
            ->map(fn ($item) => [
                'amount' => data_get($item, 'Amount.value') ?? data_get($item, 'Amount'),
                'description' => data_get($item, 'AllowanceChargeReason.value') ?? data_get($item, 'AllowanceChargeReason'),
            ])
            ->toArray();

        // if only has 1 tax subtotal, the array itself is the subtotal
        $taxSubtotals = data_get($ubl, 'Invoice.TaxTotal.TaxSubtotal');
        $isMultipleTaxSubtotals = collect($taxSubtotals)->keys()->every(fn ($key) => is_numeric($key));

        $data['taxes'] = collect($isMultipleTaxSubtotals ? $taxSubtotals : [$taxSubtotals])
            ->map(function ($tax) {
                $code = data_get($tax, 'TaxCategory.ID.value') ?? data_get($tax, 'TaxCategory.ID');
                $name = $code ? Code::taxes()->label($code) : null;

                return [
                    'code' => $code,
                    'name' => $name,
                    'taxable_amount' => data_get($tax, 'TaxableAmount.value'),
                    'amount' => data_get($tax, 'TaxAmount.value'),
                    'rate' => data_get($tax, 'Percent'),
                    'fixed_rate_base_unit_measure' => data_get($tax, 'BaseUnitMeasure.value'),
                    'fixed_rate_base_unit_measure_code' => data_get($tax, 'BaseUnitMeasure.@attributes.unitCode'),
                    'fixed_rate_per_unit_amount' => data_get($tax, 'PerUnitAmount.value'),
                    'exemption_reason' => data_get($tax, 'TaxCategory.TaxExemptionReason.value') ?? data_get($tax, 'TaxCategory.TaxExemptionReason'),
                ];
            })
            ->toArray();

        $data['subtotal'] = data_get($ubl, 'Invoice.LegalMonetaryTotal.TaxExclusiveAmount.value');
        $data['grand_total'] = data_get($ubl, 'Invoice.LegalMonetaryTotal.TaxInclusiveAmount.value');
        $data['payable_rounding'] = data_get($ubl, 'Invoice.LegalMonetaryTotal.PayableRoundingAmount.value');
        $data['payable_total'] = data_get($ubl, 'Invoice.LegalMonetaryTotal.PayableAmount.value');

        // if only has 1 line item, the array itself is the line item
        $lines = data_get($ubl, 'Invoice.InvoiceLine');
        $isMultipleLines = collect($lines)->keys()->every(fn ($key) => is_numeric($key));

        $data['line_items'] = collect($isMultipleLines ? $lines : [$lines])
            ->map(function ($item) {
                $classifications = data_get($item, 'Item.CommodityClassification.ItemClassificationCode');
                $isMultipleClassifications = collect($classifications)->keys()->every(fn ($key) => is_numeric($key));

                $taxes = data_get($item, 'TaxTotal.TaxSubtotal');
                $isMultipleTaxes = collect($taxes)->keys()->every(fn ($key) => is_numeric($key));

                return [
                    // InvoicedQuantity carries a unitCode attribute, so xmlToArray shapes it
                    // as ['value' => .., '@attributes' => ..]; read .value first (the bare
                    // element is only the scalar when there is no attribute).
                    'qty' => data_get($item, 'InvoicedQuantity.value') ?? data_get($item, 'InvoicedQuantity'),
                    'uom' => data_get($item, 'InvoicedQuantity.@attributes.unitCode'),
                    // Description may carry a languageID attribute in third-party XML → read .value
                    // first (saved to a string column, so an array throws "Array to string conversion").
                    'description' => data_get($item, 'Item.Description.value') ?? data_get($item, 'Item.Description'),
                    'unit_price' => data_get($item, 'Price.PriceAmount.value'),
                    // IdentificationCode may carry a listID attribute in third-party XML,
                    // shaping it as ['value'=>.., '@attributes'=>..]; read .value first.
                    'country' => data_get($item, 'Item.OriginCountry.IdentificationCode.value') ?? data_get($item, 'Item.OriginCountry.IdentificationCode'),

                    'classifications' => collect($isMultipleClassifications ? $classifications : [$classifications])
                        ->map(fn ($val) => ['code' => data_get($val, 'value')])
                        ->toArray(),

                    'taxes' => collect($isMultipleTaxes ? $taxes : [$taxes])
                        ->map(function ($tax) {
                            $code = data_get($tax, 'TaxCategory.ID.value') ?? data_get($tax, 'TaxCategory.ID');
                            $name = $code ? Code::taxes()->label($code) : null;

                            return [
                                'code' => $code,
                                'name' => $name,
                                'taxable_amount' => data_get($tax, 'TaxableAmount.value'),
                                'amount' => data_get($tax, 'TaxAmount.value'),
                                'rate' => data_get($tax, 'Percent'),
                                'fixed_rate_base_unit_measure' => data_get($tax, 'BaseUnitMeasure.value'),
                                'fixed_rate_base_unit_measure_code' => data_get($tax, 'BaseUnitMeasure.@attributes.unitCode'),
                                'fixed_rate_per_unit_amount' => data_get($tax, 'PerUnitAmount.value'),
                                'exemption_reason' => data_get($tax, 'TaxCategory.TaxExemptionReason.value') ?? data_get($tax, 'TaxCategory.TaxExemptionReason'),
                            ];
                        })
                        ->toArray(),

                    'subtotal' => data_get($item, 'ItemPriceExtension.Amount.value'),

                    'discount' => [
                        'amount' => data_get($item, 'AllowanceCharge.Amount.value'),
                        'description' => data_get($item, 'AllowanceCharge.AllowanceChargeReason.value') ?? data_get($item, 'AllowanceCharge.AllowanceChargeReason'),
                        'rate' => data_get($item, 'AllowanceCharge.MultiplierFactorNumeric'),
                    ],
                ];
            })
            ->toArray();

        return $data;
    }

    /**
     * Restore JSON to regular data
     */
    public static function restoreJson($ubl)
    {
        $data['number'] = data_get($ubl, 'Invoice.0.ID.0._');
        $data['original_number'] = data_get($ubl, 'Invoice.0.BillingReference.0.InvoiceDocumentReference.0.ID.0._');
        $data['original_document_uuid'] = data_get($ubl, 'Invoice.0.BillingReference.0.InvoiceDocumentReference.0.UUID.0._');

        $data['issued_at'] = new \Carbon\CarbonImmutable(collect([
            data_get($ubl, 'Invoice.0.IssueDate.0._'),
            data_get($ubl, 'Invoice.0.IssueTime.0._'),
        ])->filter()->join('T'));

        $data['document_type'] = Code::documentTypes()->label(data_get($ubl, 'Invoice.0.InvoiceTypeCode.0._'));
        $data['document_version'] = data_get($ubl, 'Invoice.0.InvoiceTypeCode.0.listVersionID');
        $data['currency'] = data_get($ubl, 'Invoice.0.DocumentCurrencyCode.0._');
        $data['currency_rate'] = data_get($ubl, 'Invoice.0.TaxExchangeRate.0.CalculationRate.0._');
    
        $data['supplier'] = [
            'name' => data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.PartyLegalEntity.0.RegistrationName.0._'),

            ...collect(['TIN', 'NRIC', 'BRN', 'SST', 'TTX'])->mapWithKeys(function ($name) use ($ubl) {
                $ublitems = data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.PartyIdentification');
                $field = collect($ublitems)->filter(fn ($ublitem) => data_get($ublitem, 'ID.0.schemeID') === $name)->first();
                $value = data_get($field, 'ID.0._');

                return [strtolower($name) => $value];
            })->toArray(),

            'email' => data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.Contact.0.ElectronicMail.0._'),
            'phone' => data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.Contact.0.Telephone.0._'),
            'bank_account_number' => data_get($ubl, 'Invoice.0.PaymentMeans.0.PayeeFinancialAccount.0.ID.0._'),
            'address_line_1' => data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.PostalAddress.0.AddressLine.0.Line.0._'),
            'address_line_2' => data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.PostalAddress.0.AddressLine.1.Line.0._'),
            'address_line_3' => data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.PostalAddress.0.AddressLine.2.Line.0._'),
            'postcode' => data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.PostalAddress.0.PostalZone.0._'),
            'city' => data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.PostalAddress.0.CityName.0._'),
            'state' => Code::states()->value((string) data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.PostalAddress.0.CountrySubentityCode.0._')),
            'country' => Code::countries()->value((string) data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.PostalAddress.0.Country.0.IdentificationCode.0._')),
            'certex' => data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.AdditionalAccountID.0._'),
            'msic_code' => data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.IndustryClassificationCode.0._'),
            'msic_description' => data_get($ubl, 'Invoice.0.AccountingSupplierParty.0.Party.0.IndustryClassificationCode.0.name'),
        ];

        $data['buyer'] = [
            'name' => data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.PartyLegalEntity.0.RegistrationName.0._'),

            ...collect(['TIN', 'NRIC', 'BRN', 'SST', 'TTX'])->mapWithKeys(function ($name) use ($ubl) {
                $ublitems = data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.PartyIdentification');
                $field = collect($ublitems)->filter(fn ($ublitem) => data_get($ublitem, 'ID.0.schemeID') === $name)->first();
                $value = data_get($field, 'ID.0._');

                return [strtolower($name) => $value];
            })->toArray(),

            'email' => data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.Contact.0.ElectronicMail.0._'),
            'phone' => data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.Contact.0.Telephone.0._'),
            'address_line_1' => data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.PostalAddress.0.AddressLine.0.Line.0._'),
            'address_line_2' => data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.PostalAddress.0.AddressLine.1.Line.0._'),
            'address_line_3' => data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.PostalAddress.0.AddressLine.2.Line.0._'),
            'postcode' => data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.PostalAddress.0.PostalZone.0._'),
            'city' => data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.PostalAddress.0.CityName.0._'),
            'state' => Code::states()->value((string) data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.PostalAddress.0.CountrySubentityCode.0._')),
            'country' => Code::countries()->value((string) data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.PostalAddress.0.Country.0.IdentificationCode.0._')),
            'certex' => data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.AdditionalAccountID.0._'),
            'msic_code' => data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.IndustryClassificationCode.0._'),
            'msic_description' => data_get($ubl, 'Invoice.0.AccountingCustomerParty.0.Party.0.IndustryClassificationCode.0.name'),
        ];   

        $data['billing'] = [
            'start_at' => data_get($ubl, 'Invoice.0.InvoicePeriod.0.StartDate.0._'),
            'end_at' => data_get($ubl, 'Invoice.0.InvoicePeriod.0.EndDate.0._'),
            'frequency' => data_get($ubl, 'Invoice.0.InvoicePeriod.0.Description.0._'),
            'reference' => data_get($ubl, 'Invoice.0.BillingReference.0.AdditionalDocumentReference.0.ID.0._'),
        ];
        
        $data['references'] = collect(data_get($ubl, 'Invoice.0.AdditionalDocumentReference'))
            ->map(fn ($item) => [
                'reference' => data_get($item, 'ID.0._'),
                'type' => data_get($item, 'DocumentType.0._'),
                'description' => data_get($item, 'DocumentDescription.0._'),
            ])
            ->toArray();


        $data['payment_mode'] = data_get($ubl, 'Invoice.0.PaymentMeans.0.PaymentMeansCode.0._');
        if ($data['payment_mode']) $data['payment_mode'] = Code::paymentModes()->value($data['payment_mode']);

        $data['payment_term'] = data_get($ubl, 'Invoice.0.PaymentTerms.0.Note.0._');
            
        $data['prepaid'] = [
            'amount' => data_get($ubl, 'Invoice.0.PrepaidPayment.0.PaidAmount.0._'),

            'paid_at' => collect([
                data_get($ubl, 'Invoice.0.PrepaidPayment.0.PaidDate.0._'),
                data_get($ubl, 'Invoice.0.PrepaidPayment.0.PaidTime.0._'),
            ])->filter()->join('T'),

            'reference' => data_get($ubl, 'Invoice.0.PrepaidPayment.0.ID.0._'),
        ];

        $data['charges'] = collect(data_get($ubl, 'Invoice.0.AllowanceCharge'))
            ->filter(fn ($item) => data_get($item, 'ChargeIndicator.0._'))
            ->values()
            ->map(fn ($item) => [
                'amount' => data_get($item, 'Amount.0._'),
                'description' => data_get($item, 'AllowanceChargeReason.0._'),
            ])
            ->toArray();

        $data['discounts'] = collect(data_get($ubl, 'Invoice.0.AllowanceCharge'))
            ->filter(fn ($item) => !data_get($item, 'ChargeIndicator.0._'))
            ->values()
            ->map(fn ($item) => [
                'amount' => data_get($item, 'Amount.0._'),
                'description' => data_get($item, 'AllowanceChargeReason.0._'),
            ])
            ->toArray();

        $data['taxes'] = collect(data_get($ubl, 'Invoice.0.TaxTotal.0.TaxSubtotal'))
            ->map(function ($tax) {
                $code = data_get($tax, 'TaxCategory.0.ID.0._');
                $name = $code ? Code::taxes()->label($code) : null;

                return [
                    'code' => $code,
                    'name' => $name,
                    'taxable_amount' => data_get($tax, 'TaxableAmount.0._'),
                    'amount' => data_get($tax, 'TaxAmount.0._'),
                    'rate' => data_get($tax, 'Percent.0._'),
                    'fixed_rate_base_unit_measure' => data_get($tax, 'BaseUnitMeasure.0._'),
                    'fixed_rate_base_unit_measure_code' => data_get($tax, 'BaseUnitMeasure.0.unitCode'),
                    'fixed_rate_per_unit_amount' => data_get($tax, 'PerUnitAmount.0._'),
                    'exemption_reason' => data_get($tax, 'TaxCategory.0.TaxExemptionReason.0._'),
                ];
            })
            ->toArray();

        $data['subtotal'] = data_get($ubl, 'Invoice.0.LegalMonetaryTotal.0.TaxExclusiveAmount.0._');
        $data['grand_total'] = data_get($ubl, 'Invoice.0.LegalMonetaryTotal.0.TaxInclusiveAmount.0._');
        $data['payable_rounding'] = data_get($ubl, 'Invoice.0.LegalMonetaryTotal.0.PayableRoundingAmount.0._');
        $data['payable_total'] = data_get($ubl, 'Invoice.0.LegalMonetaryTotal.0.PayableAmount.0._');

        $data['line_items'] = collect(data_get($ubl, 'Invoice.0.InvoiceLine'))
            ->map(fn ($item) => [
                'qty' => data_get($item, 'InvoicedQuantity.0._'),
                'uom' => data_get($item, 'InvoicedQuantity.0.unitCode'),
                'description' => data_get($item, 'Item.0.Description.0._'),
                'unit_price' => data_get($item, 'Price.0.PriceAmount.0._'),
                'country' => data_get($item, 'Item.0.OriginCountry.0.IdentificationCode.0._'),

                'classifications' => collect(data_get($item, 'Item.0.CommodityClassification.0.ItemClassificationCode'))
                    ->map(fn ($val) => ['code' => data_get($val, '_')])
                    ->toArray(),

                'taxes' => collect(data_get($item, 'TaxTotal.0.TaxSubtotal'))
                    ->map(function ($tax) {
                        $code = data_get($tax, 'TaxCategory.0.ID.0._');
                        $name = $code ? Code::taxes()->label($code) : null;

                        return [
                            'code' => $code,
                            'name' => $name,
                            'taxable_amount' => data_get($tax, 'TaxableAmount.0._'),
                            'amount' => data_get($tax, 'TaxAmount.0._'),
                            'rate' => data_get($tax, 'Percent.0._'),
                            'fixed_rate_base_unit_measure' => data_get($tax, 'BaseUnitMeasure.0._'),
                            'fixed_rate_base_unit_measure_code' => data_get($tax, 'BaseUnitMeasure.0.unitCode'),
                            'fixed_rate_per_unit_amount' => data_get($tax, 'PerUnitAmount.0._'),
                            'exemption_reason' => data_get($tax, 'TaxCategory.0.TaxExemptionReason.0._'),
                        ];
                    })
                    ->toArray(),

                'subtotal' => data_get($item, 'ItemPriceExtension.0.Amount.0._'),

                'discount' => [
                    'amount' => data_get($item, 'AllowanceCharge.0.Amount.0._'),
                    'description' => data_get($item, 'AllowanceCharge.0.AllowanceChargeReason.0._'),
                    'rate' => data_get($item, 'AllowanceCharge.0.MultiplierFactorNumeric.0._'),
                ],
            ])
            ->toArray();

        return $data;
    }
}
