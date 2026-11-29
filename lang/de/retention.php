<?php

declare(strict_types=1);

return [
    // Why a period is what it is. Keys, not statutes: the authority behind each one is a jurisdiction's
    // answer and belongs in its profile, so the core names the kind of record and nothing more.
    'basis' => [
        'documents' => 'Rechnungen und Abrechnungsbelege',
        'books' => 'Handelsbücher und Buchungsstapel',
        'no_obligation' => 'Keine Aufbewahrungspflicht',
        'delivery_replay' => 'Gespeicherte Provider-Zustellungen, nur zum erneuten Ausführen fehlgeschlagener Effekte',
        'delivery_dedup' => 'Einträge zu Zustellungen und Effekten, solange ein Provider ein Ereignis erneut senden kann',
    ],
];
