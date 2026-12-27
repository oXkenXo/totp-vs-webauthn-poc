<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Proxies whose forwarded IP address and HTTPS scheme are believed. Without the
    | scheme, the signed periocular message would name http:// and never match the
    | browser's origin. By default this is the local machine, where cloudflared runs;
    | on Laravel Cloud the app is only reachable through its load balancer. Elsewhere,
    | list the proxy addresses separated by commas, or * if nothing else can reach the app.
    |
    */

    'proxies' => env('TRUSTED_PROXIES', laravel_cloud() ? '*' : '127.0.0.1,::1'),

];
