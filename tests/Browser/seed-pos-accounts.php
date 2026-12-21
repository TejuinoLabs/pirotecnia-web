<?php

require __DIR__.'/seed-hybrid-consignments.php';
$fixture = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
$fixture['build'] = '/private/tmp/psr-accounts-build';
file_put_contents($manifest, json_encode($fixture, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
