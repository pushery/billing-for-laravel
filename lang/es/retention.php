<?php

declare(strict_types=1);

return [
    // Why a period is what it is. Keys, not statutes: the authority behind each one is a jurisdiction's
    // answer and belongs in its profile, so the core names the kind of record and nothing more.
    'basis' => [
        'documents' => 'Facturas y documentos de liquidación',
        'books' => 'Libros y asientos contables',
        'no_obligation' => 'Sin obligación de conservación',
        'delivery_replay' => 'Entregas del proveedor almacenadas, solo para reintentar un efecto fallido',
        'delivery_dedup' => 'Registros de entregas y efectos, mientras un proveedor pueda reenviar un evento',
    ],
];
