<?php

return [
    'acme_directory' => env('CERTIFICATE_ACME_DIRECTORY', 'https://acme-v02.api.letsencrypt.org/directory'),
    'cloudflare_api' => 'https://api.cloudflare.com/client/v4',
    'dns_timeout_seconds' => 180,
    'dns_poll_seconds' => 5,
];
