<?php

declare(strict_types=1);

// The package's own invoice document (billing::invoice). Informal register; publishable with the views.
return [
    'title' => 'Fatura :number',
    'invoice' => 'Fatura',
    'correction' => 'Fatura retificativa',
    'corrects' => 'Corrige :number',
    'reinstates' => 'Nova faturação de :number',
    'number' => 'Número da fatura :number',
    'issued' => 'Emitida em :date',
    'from' => 'De',
    'to' => 'Para',
    'vat_id' => 'NIF/IVA: :id',
    'description' => 'Descrição',
    'quantity' => 'Qtd.',
    'unit_price' => 'Preço unitário',
    'vat_rate' => 'IVA',
    'net' => 'Líquido',
    'subtotal' => 'Subtotal',
    'vat' => 'IVA',
    'vat_reverse_charge' => 'IVA (autoliquidação)',
    'total' => 'Total',
    'total_including_vat' => 'Total com IVA de :rate incluído',
    'collected_on_behalf' => 'Cobrado em nome e por conta do vendedor',
    'reverse_charge_note' => 'Autoliquidação: o adquirente é responsável pelo IVA.',
    'small_business_note' => 'Isento de IVA ao abrigo do regime das pequenas empresas (§ 19 UStG).',
    'union_small_business_note' => 'Isento de IVA ao abrigo do regime das pequenas empresas do Estado-Membro do fornecedor.',
    'not_consideration_note' => 'Não sujeito a IVA: indemnização, não contraprestação de uma operação.',
    'supply_to_a_deemed_supplier_note' => 'Entrega isenta dos bens à interface eletrónica que a facilita (artigo 136.º-A da Diretiva 2006/112/CE).',
    'margin_scheme_note' => 'Regime da margem de lucro — bens em segunda mão',
    'margin_scheme_note_works_of_art' => 'Regime da margem de lucro — objetos de arte',
    'margin_scheme_note_collectors_items' => 'Regime da margem de lucro — objetos de coleção e antiguidades',
    'self_billed_note' => 'Autofaturação: emitida pelo destinatário em nome do fornecedor, mediante acordo prévio.',
    'late_interest' => 'Juros de mora sobre o pagamento em atraso de :amount pelos dias de :from a :to, a :points pontos percentuais acima da taxa de juro de base',
    'late_payment_lump_sum' => 'Montante fixo pelo pagamento em atraso de :amount',
];
