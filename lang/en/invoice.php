<?php

declare(strict_types=1);

// The package's own invoice document (billing::invoice). Informal register; publishable with the views.
return [
    'title' => 'Invoice :number',
    'invoice' => 'Invoice',
    'correction' => 'Invoice correction',
    'corrects' => 'Corrects :number',
    'reinstates' => 'Charges :number again',
    'number' => 'Invoice number :number',
    'issued' => 'Issued :date',
    'from' => 'From',
    'to' => 'To',
    'vat_id' => 'VAT ID: :id',
    'description' => 'Description',
    'quantity' => 'Qty',
    'unit_price' => 'Unit price',
    'vat_rate' => 'VAT',
    'net' => 'Net',
    'subtotal' => 'Subtotal',
    'vat' => 'VAT',
    'vat_reverse_charge' => 'VAT (reverse charge)',
    'total' => 'Total',
    'total_including_vat' => 'Total including :rate VAT',
    'collected_on_behalf' => 'Collected in the name and on behalf of the seller',
    'reverse_charge_note' => 'Reverse charge: the recipient is liable for the VAT.',
    'small_business_note' => 'Exempt from VAT under the small business scheme (§ 19 UStG).',
    'union_small_business_note' => 'Exempt from VAT under the small business scheme of the supplier\'s member state.',
    'not_consideration_note' => 'Not subject to VAT: compensation, not the consideration for a supply.',
    'supply_to_a_deemed_supplier_note' => 'Exempt supply of goods to the electronic interface that facilitates it (Article 136a of Directive 2006/112/EC).',
    'margin_scheme_note' => 'Margin scheme — second-hand goods',
    'margin_scheme_note_works_of_art' => 'Margin scheme — works of art',
    'margin_scheme_note_collectors_items' => 'Margin scheme — collectors’ items and antiques',
    'self_billed_note' => 'Self-billed invoice: issued by the recipient on behalf of the supplier, by prior agreement.',
    'late_interest' => 'Interest on the late payment of :amount for the days from :from to :to, at :points percentage points above the base rate',
    'late_payment_lump_sum' => 'Lump sum for the late payment of :amount',
];
