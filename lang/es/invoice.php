<?php

declare(strict_types=1);

// The package's own invoice document (billing::invoice). Informal register; publishable with the views.
return [
    'title' => 'Factura :number',
    'invoice' => 'Factura',
    'correction' => 'Factura rectificativa',
    'corrects' => 'Corrige :number',
    'reinstates' => 'Refacturación de :number',
    'number' => 'Número de factura :number',
    'issued' => 'Emitida el :date',
    'from' => 'De',
    'to' => 'Para',
    'vat_id' => 'NIF/IVA: :id',
    'description' => 'Descripción',
    'quantity' => 'Cant.',
    'unit_price' => 'Precio unitario',
    'vat_rate' => 'IVA',
    'net' => 'Neto',
    'subtotal' => 'Subtotal',
    'vat' => 'IVA',
    'vat_reverse_charge' => 'IVA (inversión del sujeto pasivo)',
    'total' => 'Total',
    'total_including_vat' => 'Total con IVA del :rate incluido',
    'collected_on_behalf' => 'Cobrado en nombre y por cuenta del vendedor',
    'reverse_charge_note' => 'Inversión del sujeto pasivo: el destinatario es responsable del IVA.',
    'small_business_note' => 'Exento de IVA en virtud del régimen de pequeñas empresas (§ 19 UStG).',
    'union_small_business_note' => 'Exento de IVA en virtud del régimen de pequeñas empresas del Estado miembro del proveedor.',
    'not_consideration_note' => 'No sujeto a IVA: indemnización, no contraprestación de una operación.',
    'supply_to_a_deemed_supplier_note' => 'Entrega exenta de los bienes a la interfaz electrónica que la facilita (artículo 136 bis de la Directiva 2006/112/CE).',
    'margin_scheme_note' => 'Régimen del margen de beneficio — bienes de ocasión',
    'margin_scheme_note_works_of_art' => 'Régimen del margen de beneficio — objetos de arte',
    'margin_scheme_note_collectors_items' => 'Régimen del margen de beneficio — objetos de colección y antigüedades',
    'self_billed_note' => 'Autofactura: emitida por el destinatario en nombre del proveedor, por acuerdo previo.',
    'late_interest' => 'Intereses de demora sobre el pago atrasado de :amount por los días del :from al :to, a :points puntos porcentuales sobre el tipo de interés básico',
    'late_payment_lump_sum' => 'Cantidad fija por el pago atrasado de :amount',
];
