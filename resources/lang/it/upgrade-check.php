<?php

return [
    'notes' => 'Cambi di comportamento da verificare (niente da correggere)',
    'ready' => 'Niente da aggiornare: questa applicazione è pronta per easy-multitenancy 2.0.',
    'fix' => 'Correggi le voci qui sopra, poi lancia di nuovo questo comando.',
    'more' => ':list e altre :count',

    'sections' => [
        'route_actions' => 'Azioni delle rotte che si aspettano ancora il tenant come argomento (toglilo e usa Tenant::current())',
        'code' => 'Codice da aggiornare',
        'invalid_names' => 'Database di tenant con un nome non più valido (rinomina il file con un identificatore valido)',
        'reserved_names' => 'Tenant con il nome di un percorso servito dall\'app (rinominali con tenant:rename)',
        'views' => 'Viste pubblicate da aggiornare',
        'previous_config' => 'Rotte tenute centrali dalla configurazione predefinita precedente',
        'default_config' => 'Rotte tenute centrali dalla configurazione predefinita',
        'config_gone' => 'Configurazione che non vale più',
        'echo' => 'Echo ascolta canali senza il tenant',
        'schedule' => 'I task pianificati dell\'app ora girano in ogni tenant (schedule:run lancia i comandi Artisan con tenant:run, le callback e i job in ogni tenant). Nella 1.x giravano una volta, sul database centrale. Segna ognuno con ->everyTenant() per farlo girare in ogni tenant, o con ->inCentral() per farlo girare una volta fuori dai tenant (un task che lavora su dati centrali, o che entra lui stesso nei tenant)',
        'storage' => 'File dei tenant nella posizione di archiviazione precedente',
    ],

    'route_action' => ':uri → :action dichiara $:parameter',
    'closure' => 'closure in :location',
    'renamed_routes' => 'Queste rotte hanno un loro parametro ":name" (per esempio un pannello Filament con tenancy), che tengono: lì il segmento del tenant prende un altro nome, il primo qui sotto, e route() lo riempie con il tenant corrente: :routes',

    'code' => [
        'route_tenant' => 'legge il tenant dalla rotta: usa Tenant::current()',
        'tenant_disk' => 'usa il disco "tenant", che non esiste più: usa i dischi elencati in storage.disks, che hanno una cartella per tenant',
        'queue_methods' => 'chiama un metodo tolto da QueueTenantInjector: usa beginJob() / endJob()',
        'begin_job' => 'chiama QueueTenantInjector::beginJob(), che non fa più fallire un job il cui tenant non esiste più: chiama failJobWithoutTenant() subito dopo',
        'overrides' => 'ridefinisce :method(), la cui firma è cambiata nella 2.0: :signature',
        'overrides_removed' => 'ridefinisce :method(), che la 2.0 non ha né chiama più: sposta altrove quello che fa',
        'path_comparison' => 'confronta il percorso della richiesta, che in un tenant comincia con il tenant ("acme/api/users"): usa $request->expectsJson() o routeIs()',
    ],

    'path_comparison_note' => ':line confronta il percorso della richiesta con pattern di nessuna rotta: in un tenant il percorso comincia con il tenant ("acme/api/users"). Se questo codice gira nei tenant, usa $request->expectsJson() o routeIs()',
    'reserved_name' => ':name (:file): le sue pagine sono ancora servite e route() le collega, ma gli URL costruiti da un percorso dell\'app che comincia con il suo nome non hanno il tenant: lì dentro url(\'/:name/x\') e redirect(\'/:name/x\') danno /:name/x invece di /:name/:name/x',
    'view_texts' => ':view ha testi fissi: confrontala con :default, o cancellala per usare la vista predefinita, che segue la lingua dell\'app.',
    'view_to' => ':view non ha il campo "to": i link alle pagine dei tenant fatti fuori dai tenant portano alla radice del tenant invece che alla pagina. Aggiungi il campo da :default, o cancella la vista per usare quella predefinita.',
    'home_excluded' => 'routes.excluded_routes tiene centrale la rotta "home" (/:uri): togli "home" da config/easy-multitenancy.php perché diventi la pagina di ogni tenant ("/" mostra allora la scelta del tenant), o registrala con Tenant::centralRoutes() se deve restare centrale e collega solo rotte centrali.',
    'home_tenant' => 'La rotta "home" ora è la pagina di ogni tenant in /:uri, e "/" mostra la scelta del tenant: nella 1.x restava centrale. Se deve restare centrale, registrala con Tenant::centralRoutes() (deve allora collegare solo rotte centrali).',

    'channels' => 'Gli eventi trasmessi in un tenant ora vanno sui canali di quel tenant ("private-orders.1" diventa ":example"), autorizzati solo in /{tenant}/broadcasting/auth. I client diversi dalle pagine dell\'app (app mobili, altri servizi) si iscrivono al nome dato da Tenant::channel(\'orders.1\'), con l\'endpoint di autorizzazione del tenant.',
    'tenant_channels' => 'broadcasting.tenant_channels (TENANT_BROADCASTING_CHANNELS) :how: ogni tenant trasmette sui suoi canali. Toglila da :where; trasmetti quello che tutti i tenant condividono da fuori dai tenant (un job segnato come globale), su canali centrali.',
    'tenant_channels_false' => 'vale false, che non fa più condividere i canali a tutti i tenant',
    'tenant_channels_listener' => 'è impostata da un listener di TenantIdentified o DatabaseSwitched, ma l\'opzione non esiste più e non fa più condividere i canali di un tenant',
    'tenant_channels_config' => 'config/easy-multitenancy.php e .env',
    'tenant_channels_listeners' => 'i listener',
    'echo_script' => 'Echo tiene i nomi dei canali dell\'app nelle pagine dei tenant (:packages in package.json): uno script che il pacchetto aggiunge alle pagine dà il tenant ai canali della connessione :driver e manda le loro autorizzazioni al tenant (/{tenant}/broadcasting/auth, o l\'endpoint di autorizzazione dei tenant dell\'app, come /{tenant}/api/broadcasting/auth). Con una Content-Security-Policy lo script ha bisogno di Vite::useCspNonce(). Un authEndpoint o un authorizer diverso dalle rotte di broadcasting di Laravel (un percorso che non è una rotta di tenant, o un controller dell\'app), i canali centrali ascoltati dalle pagine dei tenant e i trasporti di Pusher diversi da WebSocket (xhr_streaming, xhr_polling) hanno bisogno dei nomi di Tenant::channel().',
    'echo_frontend' => 'Echo è usato (:packages in package.json) e il frontend dà da sé i nomi dei canali del tenant: verifica che ogni canale che ascolta in un tenant abbia il tenant, come lo dà Tenant::channel(), e che sia autorizzato in /{tenant}/broadcasting/auth.',
    'echo_silent' => 'Echo è in package.json (:packages), ma l\'app non trasmette niente (:connection). Quando trasmetterà con Pusher o Reverb, uno script che il pacchetto aggiunge alle pagine dei tenant darà il tenant ai canali di Echo; con un\'altra connessione, ascolta i nomi dati da Tenant::channel() con authEndpoint /{tenant}/broadcasting/auth.',
    'echo_connection' => 'la connessione :driver',
    'echo_no_connection' => 'nessuna connessione di broadcasting',
    'echo' => ':packages in package.json: in un tenant gli eventi vanno sui canali del tenant ("orders.1" è ":example" in acme). I canali privati e di presenza di Echo vengono rifiutati (403) e i suoi canali pubblici non ricevono niente, senza errori. Trasmetti con una connessione Pusher o Reverb (il pacchetto allora rinomina i canali di Echo nelle pagine dei tenant), o ascolta il nome dato da Tenant::channel(\'orders.1\') con authEndpoint /{tenant}/broadcasting/auth.',

    'api_tenant' => 'Le rotte dell\'API dell\'app ora sono servite in ogni tenant, in /{tenant}/api/... (nella 1.x "api/*" era escluso dai tenant, e leggevano il database centrale): :routes. I client dell\'API le chiamano con il tenant nell\'URL e si autenticano con i token di quel tenant (Sanctum li tiene nel database del tenant), o, dalle pagine dell\'app, con la sessione del tenant. Anche le richieste cross-origin hanno risposta lì: ogni percorso di cors.paths vale anche subito dopo il segmento di un tenant ("acme/api/*"), e così ogni percorso escluso dal controllo CSRF (validateCsrfTokens(except: [...])). Per tenere centrale un\'API, registrala con Tenant::centralRoutes() o aggiungi \'api/*\' a routes.excluded_patterns.',
    'api_central' => 'routes.excluded_patterns tiene centrale "api/*" (il valore predefinito nella 1.x): :routes leggono il database centrale, anche quando le chiama una pagina di un tenant, e url(\'/\') in una pagina di un tenant ha il tenant (/acme/api/... risponde 404). Togli \'api/*\' da config/easy-multitenancy.php per servire l\'API in ogni tenant.',
    'csrf' => 'I percorsi esclusi dal controllo CSRF (:files) ora valgono anche subito dopo il segmento di un tenant: "webhooks/*" esclude anche /acme/webhooks/.... Verifica che non escludano per sbaglio un modulo dei tenant.',
    'well_known' => 'Gli URL well-known sono serviti in ogni tenant (:routes), dove i client non li cercano mai: aggiungi \'.well-known/*\' a routes.excluded_patterns in config/easy-multitenancy.php.',
    'cashier' => ':files collegano route(\'cashier.webhook\'): ora è il /stripe/webhook centrale in ogni contesto (nella 1.x, dentro un tenant, era il webhook del tenant). Ogni evento è gestito nel tenant del suo cliente. Con un account Stripe per tenant, collega route(\'cashier.webhook.tenant\').',

    'enters_tenants' => ':task (entra lui stesso nei tenant: segnalo con ->inCentral())',
    'tasks' => ':task (:count task)',
    'schedule_libraries' => 'I task pianificati delle librerie ora girano in ogni tenant (schedule:run lancia i comandi Artisan con tenant:run, le callback e i job in ogni tenant): :tasks. Nella 1.x giravano una volta, sul database centrale. Tieni centrale un comando aggiungendolo a schedule.central_commands.',
    'schedule_locks' => 'I comandi pianificati che girano in ogni tenant ora passano da tenant:run (schedule:list li mostra come tenant:run "..."), quindi i lock di withoutOverlapping() e onOneServer() prendono nomi nuovi: :tasks. Un\'esecuzione della versione precedente ancora in corso durante il deploy non viene vista: fai il deploy quando non ce n\'è nessuna in corso.',

    'config_listeners' => 'La configurazione che i listener di TenantIdentified e DatabaseSwitched impostano per un tenant (:keys) ora viene rimessa com\'era quando si esce dal tenant. Nella 1.x restava per il tenant successivo servito dallo stesso processo (worker delle code, tenant:run, lo scheduler) e per il contesto centrale: il codice che la legge dopo essere uscito dal tenant ottiene la configurazione dell\'app.',
    'once' => ':files usano once(): i valori che tiene ora vengono dimenticati quando cambia il tenant, quindi un worker delle code, Octane o tenant:run non danno più al tenant successivo i valori del precedente. Vengono dimenticati anche gli utenti tenuti dalle guard di autenticazione.',
    'scout' => 'Gli indici di ricerca ora sono di ogni tenant (il prefisso di Scout prende il tenant: "acme_posts"); nella 1.x i tenant li condividevano. Importa gli indici di ogni tenant: :commands. Con le impostazioni degli indici in config/scout.php, sincronizzale anche in ogni tenant: php artisan tenant:run scout:sync-index-settings. Poi si possono svuotare i vecchi indici condivisi.',
    'disks_added' => 'I dischi locali :disks ora hanno una cartella per ogni tenant (tenants/{tenant}); nella 1.x i tenant li condividevano. I file che i tenant ci hanno scritto prima restano nella radice del disco, dove i tenant non li trovano più: sposta i file di ogni tenant nella sua cartella, o imposta storage.other_local_disks a false.',
    'disks_shared_config' => 'Questi dischi locali sono condivisi da tutti i tenant, perché storage.other_local_disks vale false: :disks. Se i tenant ci tengono dei file, elencali in storage.disks.',
    'disks_shared' => 'Questi dischi locali sono condivisi da tutti i tenant: :disks. Sono fuori da storage/ e non costruiscono gli URL dei loro file (nessuna opzione "url"). Se i tenant ci tengono dei file, dai al disco un "url", costruisci i suoi URL con Storage::disk()->url() ed elencalo in storage.disks.',
    'disks_public' => 'Questi dischi locali sono in public/ e non costruiscono gli URL dei loro file (nessuna opzione "url"): il server web serve i loro file ai percorsi che l\'app linka da sé (url(\'/uploads/x.png\')), che una cartella per ogni tenant romperebbe. Restano condivisi da tutti i tenant, anche se elencati in storage.disks: :disks. I loro file sono pubblici, e tenant:delete --files non li tocca. Per dare a ogni tenant la sua cartella, dai al disco un "url" e costruisci i suoi URL con Storage::disk()->url().',
    'migrations_sql' => 'Queste migration eseguono SQL che SQLite non capisce (scritto per MySQL o PostgreSQL): :lines. Ogni tenant ha un database SQLite, migrato con le migration dell\'app, quindi tenant:create fallisce su di esse. Scrivile con lo schema builder, o esegui quell\'SQL solo sul suo database (controlla DB::getDriverName()).',
    'sessions_central' => 'Le sessioni su database dei tenant ora stanno nel database dell\'app (la connessione :connection), come dice session.use_tenant_db (spento): fino alla 2.0.1 andavano nel database del tenant. Gli utenti collegati a un tenant devono rifare l\'accesso una volta. Per tenerle nei database dei tenant, imposta session.use_tenant_db a true (TENANT_SESSION_USE_DB=true).',
    'jobs_waiting' => '{1} 1 job in attesa nella coda ":queue" non ha tenant: messo in coda prima di installare il pacchetto, o fuori dai tenant, gira fuori dai tenant, sul database centrale. Lascia svuotare la coda con la versione precedente prima di installare, o verifica che non abbia bisogno di un tenant.|[2,*] :count job in attesa nella coda ":queue" non hanno tenant: messi in coda prima di installare il pacchetto, o fuori dai tenant, girano fuori dai tenant, sul database centrale. Lascia svuotare la coda con la versione precedente prima di installare, o verifica che non abbiano bisogno di un tenant.',
    'csp' => 'L\'app imposta una Content Security Policy (:files) e non chiama Vite::useCspNonce(): i piccoli script che il pacchetto aggiunge alle pagine dei tenant (canali di Echo, passkey) portano quel nonce, e senza la policy li blocca.',
    'tests' => 'Questi test usano i tenant senza il trait InteractsWithTenants: :files. I test senza il trait ora vedono l\'app senza le rotte dei tenant, come prima di installare il pacchetto: aggiungi loro il trait, o imposta testing.tenants_only_with_trait a false.',
    'storage_move' => 'Sposta il contenuto di :old in :new (per esempio rsync -a :old/ :new/), poi togli la vecchia cartella dopo aver controllato. I file che devono essere pubblici vanno nella cartella :folder del disco public.',

    'first_install' => 'Questa è una prima installazione, non un aggiornamento: non esiste ancora nessun tenant. Le voci qui sopra sono quello da verificare perché l\'app funzioni nei tenant; niente deve cambiare prima di crearli.',

    // Una prima installazione (nessun tenant): gli stessi messaggi, senza la 1.x.
    'first' => [
        'notes' => 'Cosa cambia per l\'app nei tenant (niente da correggere)',
        'sections' => [
            'code' => 'Codice da verificare',
            'schedule' => 'I task pianificati dell\'app girano in ogni tenant (schedule:run lancia i comandi Artisan con tenant:run, le callback e i job in ogni tenant). Segna un task con ->inCentral() per farlo girare una volta fuori dai tenant (un task che lavora su dati centrali, o che entra lui stesso nei tenant), o con ->everyTenant() per tenerlo in ogni tenant',
        ],
        'home_tenant' => 'La rotta "home" è la pagina di ogni tenant in /:uri, e "/" mostra la scelta del tenant. Se deve restare centrale, registrala con Tenant::centralRoutes() (deve allora collegare solo rotte centrali).',
        'api_tenant' => 'Le rotte dell\'API dell\'app sono servite in ogni tenant, in /{tenant}/api/...: :routes. I client dell\'API le chiamano con il tenant nell\'URL e si autenticano con i token di quel tenant (Sanctum li tiene nel database del tenant), o, dalle pagine dell\'app, con la sessione del tenant. Anche le richieste cross-origin hanno risposta lì: ogni percorso di cors.paths vale anche subito dopo il segmento di un tenant ("acme/api/*"), e così ogni percorso escluso dal controllo CSRF. Per tenere centrale un\'API, registrala con Tenant::centralRoutes() o aggiungi \'api/*\' a routes.excluded_patterns.',
        'cashier' => ':files collegano route(\'cashier.webhook\'): è il /stripe/webhook centrale in ogni contesto. Ogni evento è gestito nel tenant del suo cliente. Con un account Stripe per tenant, collega route(\'cashier.webhook.tenant\').',
        'schedule_libraries' => 'I task pianificati delle librerie girano in ogni tenant (schedule:run lancia i comandi Artisan con tenant:run, le callback e i job in ogni tenant): :tasks. Tieni centrale un comando aggiungendolo a schedule.central_commands.',
        'disks_added' => 'I dischi locali :disks hanno una cartella per ogni tenant (tenants/{tenant}), come i dischi local e public. I file che ci sono già restano nella radice del disco, dove i tenant non li vedono.',
    ],
];
