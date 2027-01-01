<?php

return [
    // Announce only after all HTTP/WS workers and proxies accept the header.
    'header_auth_v1' => filter_var(env('NODE_HEADER_AUTH_V1', false), FILTER_VALIDATE_BOOLEAN),
];
