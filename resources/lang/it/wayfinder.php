<?php

return [
    'helper_missing' => 'Wayfinder non ha scritto :file: easy-multitenancy non ha potuto aggiungere il tenant alle rotte generate. Questa versione di laravel/wayfinder non è ancora supportata; i suoi URL non avrebbero il tenant.',
    'nothing_patched' => 'easy-multitenancy non ha potuto aggiungere il tenant alle rotte generate in :path (:count definizioni di rotta trovate, nessuna di una rotta di tenant). Questa versione di laravel/wayfinder scrive i file in un modo che il pacchetto non conosce ancora; i suoi URL non avrebbero il tenant.',
    'segment_left' => 'easy-multitenancy non ha potuto aggiungere il tenant alle rotte generate in :file: un URL ha ancora il segmento del tenant (:url).',
    'ambiguous' => 'easy-multitenancy non ha potuto aggiungere il tenant alle rotte generate: la rotta di tenant :tenant e la rotta centrale :central hanno lo stesso dominio, gli stessi metodi e lo stesso percorso senza il segmento del tenant, quindi i loro URL generati non si distinguono. Dai a una delle due un altro percorso o metodo.',
];
