<?php

declare(strict_types=1);

return [
    // Why a period is what it is. Keys, not statutes: the authority behind each one is a jurisdiction's
    // answer and belongs in its profile, so the core names the kind of record and nothing more.
    'basis' => [
        'documents' => 'Facturen en afrekendocumenten',
        'books' => 'Boeken en boekingsbatches',
        'no_obligation' => 'Geen bewaarplicht',
        'delivery_replay' => 'Opgeslagen leveringen van de provider, alleen om een mislukt effect opnieuw uit te voeren',
        'delivery_dedup' => 'Records van leveringen en effecten, zolang een provider een event opnieuw kan sturen',
    ],
];
