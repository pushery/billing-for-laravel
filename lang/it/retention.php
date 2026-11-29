<?php

declare(strict_types=1);

return [
    // Why a period is what it is. Keys, not statutes: the authority behind each one is a jurisdiction's
    // answer and belongs in its profile, so the core names the kind of record and nothing more.
    'basis' => [
        'documents' => 'Fatture e documenti di liquidazione',
        'books' => 'Libri e registrazioni contabili',
        'no_obligation' => 'Nessun obbligo di conservazione',
        'delivery_replay' => 'Consegne del provider conservate solo per rieseguire un effetto fallito',
        'delivery_dedup' => 'Registrazioni di consegne ed effetti, finché un provider può reinviare un evento',
    ],
];
