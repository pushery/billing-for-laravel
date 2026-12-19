<?php

declare(strict_types=1);

// The package's own invoice document (billing::invoice). Informal register; publishable with the views.
return [
    'title' => 'Factuur :number',
    'invoice' => 'Factuur',
    'correction' => 'Factuurcorrectie',
    'corrects' => 'Corrigeert :number',
    'reinstates' => 'Herfacturering van :number',
    'number' => 'Factuurnummer :number',
    'issued' => 'Uitgegeven op :date',
    'from' => 'Van',
    'to' => 'Aan',
    'vat_id' => 'Btw-nummer: :id',
    'description' => 'Omschrijving',
    'quantity' => 'Aantal',
    'unit_price' => 'Stukprijs',
    'vat_rate' => 'Btw',
    'net' => 'Netto',
    'subtotal' => 'Subtotaal',
    'vat' => 'Btw',
    'vat_reverse_charge' => 'Btw (verlegd)',
    'total' => 'Totaal',
    'total_including_vat' => 'Totaal inclusief :rate btw',
    'collected_on_behalf' => 'Geïnd in naam en voor rekening van de verkoper',
    'reverse_charge_note' => 'Btw verlegd: de afnemer is de btw verschuldigd.',
    'small_business_note' => 'Vrijgesteld van btw op grond van de kleineondernemersregeling (§ 19 UStG).',
    'union_small_business_note' => 'Vrijgesteld van btw op grond van de kleineondernemersregeling van de lidstaat van de leverancier.',
    'not_consideration_note' => 'Buiten de btw-heffing: schadevergoeding, geen vergoeding voor een levering of dienst.',
    'supply_to_a_deemed_supplier_note' => 'Vrijgestelde levering van de goederen aan de elektronische interface die deze faciliteert (artikel 136 bis van Richtlijn 2006/112/EG).',
    'margin_scheme_note' => 'Margeregeling — gebruikte goederen',
    'margin_scheme_note_works_of_art' => 'Margeregeling — kunstvoorwerpen',
    'margin_scheme_note_collectors_items' => 'Margeregeling — voorwerpen voor verzamelingen en antiquiteiten',
    'self_billed_note' => 'Self-billing: opgesteld door de afnemer namens de leverancier, op grond van een voorafgaande afspraak.',
    'late_interest' => 'Vertragingsrente over de te late betaling van :amount voor de dagen van :from tot en met :to, :points procentpunt boven de basisrente',
    'late_payment_lump_sum' => 'Forfaitaire vergoeding voor de te late betaling van :amount',
];
