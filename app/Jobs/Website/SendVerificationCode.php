<?php

namespace App\Jobs\Website;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class SendVerificationCode implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public string $challenge) {}

    public function handle(): void
    {
        // Never send verification secrets through the development log transport.
        if (! app(\App\Services\Website\WebsiteMail::class)->deliverable()) {
            return;
        }
        $row = DB::table('website_verifications')->where('id', $this->challenge)->first();
        if (! $row || $row->used_at || ! $row->delivery || now()->gte($row->expires_at)) {
            return;
        }
        $delivery = json_decode(Crypt::decryptString($row->delivery), true, flags: JSON_THROW_ON_ERROR);
        try {
            Mail::to($delivery['email'])->send(new \App\Mail\Website\VerificationCode($delivery['code']));
        } catch (\Throwable) {
            throw new \RuntimeException('No se pudo entregar el código temporal.');
        }
        DB::table('website_verifications')->where('id', $row->id)->update(['delivery' => null, 'updated_at' => now()]);
    }
}
