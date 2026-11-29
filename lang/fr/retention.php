<?php

declare(strict_types=1);

return [
    // Why a period is what it is. Keys, not statutes: the authority behind each one is a jurisdiction's
    // answer and belongs in its profile, so the core names the kind of record and nothing more.
    'basis' => [
        'documents' => 'Factures et documents de règlement',
        'books' => 'Livres et journaux comptables',
        'no_obligation' => 'Aucune obligation de conservation',
        'delivery_replay' => 'Livraisons du prestataire conservées uniquement pour rejouer un effet en échec',
        'delivery_dedup' => 'Traces des livraisons et des effets, tant qu’un prestataire peut renvoyer un événement',
    ],
];
