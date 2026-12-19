<?php

declare(strict_types=1);

// The package's own invoice document (billing::invoice). Informal register; publishable with the views.
return [
    'title' => 'Facture :number',
    'invoice' => 'Facture',
    'correction' => 'Facture rectificative',
    'corrects' => 'Rectifie :number',
    'reinstates' => 'Refacturation de :number',
    'number' => 'Numéro de facture :number',
    'issued' => 'Émise le :date',
    'from' => 'De',
    'to' => 'À',
    'vat_id' => 'N° TVA : :id',
    'description' => 'Description',
    'quantity' => 'Qté',
    'unit_price' => 'Prix unitaire',
    'vat_rate' => 'TVA',
    'net' => 'Net',
    'subtotal' => 'Sous-total',
    'vat' => 'TVA',
    'vat_reverse_charge' => 'TVA (autoliquidation)',
    'total' => 'Total',
    'total_including_vat' => 'Total, TVA de :rate incluse',
    'collected_on_behalf' => 'Encaissé au nom et pour le compte du vendeur',
    'reverse_charge_note' => 'Autoliquidation : le preneur est redevable de la TVA.',
    'small_business_note' => 'Exonéré de TVA en application du régime des petites entreprises (§ 19 UStG).',
    'union_small_business_note' => 'Exonéré de TVA en application du régime des petites entreprises de l\'État membre du fournisseur.',
    'not_consideration_note' => 'Hors champ de la TVA : indemnité, et non contrepartie d’une opération.',
    'supply_to_a_deemed_supplier_note' => 'Livraison exonérée des biens à l’interface électronique qui la facilite (article 136 bis de la directive 2006/112/CE).',
    'margin_scheme_note' => 'Régime de la marge bénéficiaire — biens d’occasion',
    'margin_scheme_note_works_of_art' => 'Régime de la marge bénéficiaire — objets d’art',
    'margin_scheme_note_collectors_items' => 'Régime de la marge bénéficiaire — objets de collection et antiquités',
    'self_billed_note' => 'Autofacturation : émise par le destinataire au nom du fournisseur, selon accord préalable.',
    'late_interest' => 'Intérêts de retard sur le paiement tardif de :amount pour les jours du :from au :to, à :points points de pourcentage au-dessus du taux d’intérêt de base',
    'late_payment_lump_sum' => 'Indemnité forfaitaire pour le paiement tardif de :amount',
];
