<?php

namespace App\Jobs\Website;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;

class SendPasswordRecovery implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public string $envelope) {}

    public function handle(): void
    {
        if (! app(\App\Services\Website\WebsiteMail::class)->deliverable()) {
            return;
        }
        $data = json_decode(Crypt::decryptString($this->envelope), true, flags: JSON_THROW_ON_ERROR);
        $url = route('website.password.reset', ['token' => $data['token'], 'email' => $data['email']]);
        try {
            Mail::send('emails.website.recovery', compact('url'), fn ($mail) => $mail->to($data['email'])->subject('Recupera tu cuenta — Pirotecnia San Rafael'));
        } catch (\Throwable) {
            throw new \RuntimeException('No se pudo entregar el mensaje de recuperación.');
        }
    }
}
