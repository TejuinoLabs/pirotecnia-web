<?php

return [
    // Optional trusted override for servers whose FPM environment cannot locate PHP CLI.
    'php_binary' => env('PACKAGE_CATALOG_PHP_BINARY'),
];
