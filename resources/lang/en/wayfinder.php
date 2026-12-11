<?php

return [
    'helper_missing' => 'Wayfinder did not write :file: easy-multitenancy could not add the tenant to the generated routes. This version of laravel/wayfinder is not supported yet; their URLs would miss the tenant.',
    'nothing_patched' => 'easy-multitenancy could not add the tenant to the routes generated in :path (:count route definitions found, none of a tenant route). This version of laravel/wayfinder writes its files in a way the package does not know yet; their URLs would miss the tenant.',
    'segment_left' => 'easy-multitenancy could not add the tenant to the routes generated in :file: a URL still has the tenant segment (:url).',
    'ambiguous' => 'easy-multitenancy could not add the tenant to the generated routes: the tenant route :tenant and the central route :central have the same domain, methods and path once the tenant segment is left out, so their generated URLs cannot be told apart. Give one of them another path or method.',
];
