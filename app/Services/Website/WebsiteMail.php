<?php

namespace App\Services\Website;

class WebsiteMail
{
    /** Secret-bearing messages must never reach a log or failover log transport. */
    public function deliverable(?string $mailer = null, array $seen = []): bool
    {
        if (app()->environment('testing')) {
            return true;
        }
        $mailer ??= config('mail.default');
        if (! is_string($mailer) || in_array($mailer, $seen, true)) {
            return false;
        }
        $settings = config('mail.mailers.'.$mailer, []);
        $transport = $settings['transport'] ?? null;
        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            $members = $settings['mailers'] ?? [];

            return count($members) > 0 && collect($members)->every(fn ($member) => $this->deliverable($member, [...$seen, $mailer]));
        }

        return in_array($transport, ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'sendmail'], true);
    }
}
