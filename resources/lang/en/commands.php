<?php

return [
    'sqlite_migrations' => 'Each tenant has a SQLite database, migrated with the app\'s migrations: they must run on SQLite. A migration written for MySQL or PostgreSQL only (raw SQL, a NOT NULL column added without a default, a column dropped with its index) has to be made portable first. php artisan tenant:upgrade-check lists the raw SQL it recognizes.',
];
