<?php

require __DIR__.'/seed-pos-improvements.php';
// Existing seed is isolated to a newly created synthetic SQLite database.
\Illuminate\Support\Facades\DB::table('products')->update(['requires_document_review' => false, 'shots' => null, 'caliber' => null]);
\Illuminate\Support\Facades\DB::table('public_catalog_entries')->update(['authorization_reference' => 'NO_PIROTECNICO: Material sintético revisado']);
echo "Catálogo sintético listo para captura rápida.\n";
