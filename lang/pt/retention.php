<?php

declare(strict_types=1);

return [
    // Why a period is what it is. Keys, not statutes: the authority behind each one is a jurisdiction's
    // answer and belongs in its profile, so the core names the kind of record and nothing more.
    'basis' => [
        'documents' => 'Faturas e documentos de liquidação',
        'books' => 'Livros e lançamentos contabilísticos',
        'no_obligation' => 'Sem obrigação de conservação',
        'delivery_replay' => 'Entregas do fornecedor guardadas apenas para repetir um efeito falhado',
        'delivery_dedup' => 'Registos de entregas e efeitos, enquanto um fornecedor puder reenviar um evento',
    ],
];
