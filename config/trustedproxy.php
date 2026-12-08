<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | The proxies allowed to report the original request scheme through
    | X-Forwarded-Proto (the only forwarded header trusted, see
    | bootstrap/app.php). Laravel's TrustProxies middleware reads this value
    | on every request. Use "*" behind Render's TLS-terminating proxy, whose
    | addresses are not fixed. Leave it unset in the local lab, where no proxy
    | is trusted.
    |
    */

    'proxies' => env('TRUSTED_PROXIES') ?: null,

];
