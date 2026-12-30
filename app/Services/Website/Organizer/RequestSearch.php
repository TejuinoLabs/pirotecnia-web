<?php

namespace App\Services\Website\Organizer;

use App\Models\WebsiteEventRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RequestSearch
{
    public function hash(string $term): string
    {
        return hash_hmac('sha256', Str::lower(Str::ascii(Str::squish($term))), config('app.key'));
    }

    public function index(WebsiteEventRequest $r): void
    {
        $contact = $r->contact;
        $terms = [];
        foreach ([$contact['name'] ?? '', preg_replace('/\D/', '', $contact['phone'] ?? ''), \App\Services\Cashier\PosCustomerService::phoneKey($contact['phone'] ?? ''), $contact['email'] ?? ''] as $value) {
            foreach (array_unique(array_merge([$value], preg_split('/\s+/u', trim($value)))) as $word) {
                for ($i = 3; $i <= min(80, mb_strlen($word)); $i++) {
                    $terms[$this->hash(mb_substr($word, 0, $i))] = true;
                }
            }
        }
        foreach (array_keys($terms) as $hash) {
            DB::table('website_request_search_terms')->insertOrIgnore(['request_id' => $r->id, 'term_hash' => $hash]);
        }
    }
}
