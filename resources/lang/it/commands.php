<?php

return [
    'sqlite_migrations' => 'Ogni tenant ha un database SQLite, migrato con le migration dell\'app: devono girare su SQLite. Una migration scritta solo per MySQL o PostgreSQL (SQL scritto a mano, una colonna NOT NULL aggiunta senza valore predefinito, una colonna tolta insieme al suo indice) va prima resa portabile. php artisan tenant:upgrade-check elenca l\'SQL scritto a mano che riconosce.',
];
