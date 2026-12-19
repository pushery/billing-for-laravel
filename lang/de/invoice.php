<?php

declare(strict_types=1);

// The package's own invoice document (billing::invoice). Informal register; publishable with the views.
return [
    'title' => 'Rechnung :number',
    'invoice' => 'Rechnung',
    'correction' => 'Rechnungskorrektur',
    'corrects' => 'Korrektur zu :number',
    'reinstates' => 'Erneute Berechnung zu :number',
    'number' => 'Rechnungsnummer :number',
    'issued' => 'Ausgestellt am :date',
    'from' => 'Von',
    'to' => 'An',
    'vat_id' => 'USt-IdNr.: :id',
    'description' => 'Beschreibung',
    'quantity' => 'Menge',
    'unit_price' => 'Einzelpreis',
    'vat_rate' => 'USt',
    'net' => 'Netto',
    'subtotal' => 'Zwischensumme',
    'vat' => 'USt',
    'vat_reverse_charge' => 'USt (Reverse Charge)',
    'total' => 'Gesamt',
    'total_including_vat' => 'Gesamt inklusive :rate USt',
    'collected_on_behalf' => 'Im Namen und für Rechnung des Verkäufers vereinnahmt',
    'reverse_charge_note' => 'Reverse Charge: Die Steuerschuld geht auf den Leistungsempfänger über.',
    'small_business_note' => 'Steuerfrei nach § 19 UStG (Kleinunternehmerregelung).',
    'union_small_business_note' => 'Steuerfrei nach der Kleinunternehmerregelung des Ansässigkeitsstaats des Leistenden.',
    'not_consideration_note' => 'Nicht steuerbar: Schadensersatz, kein Entgelt für eine Leistung.',
    'supply_to_a_deemed_supplier_note' => 'Steuerfreie Lieferung der Ware an die elektronische Schnittstelle, die sie unterstützt (Art. 136a der Richtlinie 2006/112/EG).',
    'margin_scheme_note' => 'Gebrauchtgegenstände/Sonderregelung',
    'margin_scheme_note_works_of_art' => 'Kunstgegenstände/Sonderregelung',
    'margin_scheme_note_collectors_items' => 'Sammlungsstücke und Antiquitäten/Sonderregelung',
    'self_billed_note' => 'Gutschrift: vom Leistungsempfänger im Namen des Leistenden ausgestellt, nach vorheriger Vereinbarung.',
    'late_interest' => 'Verzugszinsen auf die verspätete Zahlung von :amount für die Tage vom :from bis :to, :points Prozentpunkte über dem Basiszinssatz',
    'late_payment_lump_sum' => 'Pauschale für die verspätete Zahlung von :amount',
];
