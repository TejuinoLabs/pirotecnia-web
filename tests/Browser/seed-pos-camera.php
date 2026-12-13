<?php

// Extends only the disposable POS fixture. Never uses the configured application database.
require __DIR__.'/seed-pos-improvements.php';
foreach (Illuminate\Support\Facades\DB::table('product_presentations')->orderBy('id')->get() as $index => $row) {
    $code = $index === 0 ? '00002' : '00003';
    Illuminate\Support\Facades\DB::table('product_presentations')->where('id', $row->id)->update(['barcode' => $code, 'qr_code' => 'DUP']);
    Illuminate\Support\Facades\DB::table('product_csv_variants')->where('presentation_id', $row->id)->update(['barcode' => $code]);
}

// Existing presentation SKU used by QR fixtures; linear identifiers remain unchanged.
$first = Illuminate\Support\Facades\DB::table('product_presentations')->orderBy('id')->first();
Illuminate\Support\Facades\DB::table('product_presentations')->where('id', $first->id)->update(['sku' => '0523480123']);
