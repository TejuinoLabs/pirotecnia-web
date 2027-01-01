<?php

// Isolated synthetic SQLite fixture; does not read business records.
ob_start();
require __DIR__.'/create-experiences-fixture.php';
$result = json_decode(ob_get_clean(), true, flags: JSON_THROW_ON_ERROR);
$result['scenario']['photo_path'] = $photoPath;
echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
