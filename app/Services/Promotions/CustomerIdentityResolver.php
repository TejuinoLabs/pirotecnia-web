<?php

namespace App\Services\Promotions;

use App\Services\Website\WebsiteVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CustomerIdentityResolver
{
    private ?bool $schemaAvailable = null;

    public function available(): bool
    {
        return $this->schemaAvailable ??= Schema::hasTable('promotions');
    }

    public function indexed(): bool
    {
        return $this->available() && DB::table('promotion_runtime')->where('key', 'history_ready')->value('value') === '1';
    }

    public function hash(string $email): string
    {
        return app(WebsiteVerification::class)->identity('promotion:'.mb_strtolower(trim($email)));
    }

    /** Called only after proof of control, never by an anonymous contact lookup. */
    public function verifiedEmail(string $email): ?object
    {
        if (! $this->indexed()) {
            return null;
        }
        $hash = $this->hash($email);

        return DB::transaction(function () use ($hash, $email) {
            DB::table('promotion_identities')->insertOrIgnore(['contact_hash' => $hash, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $identity = DB::table('promotion_identities')->where('contact_hash', $hash)->lockForUpdate()->first();
            $clients = DB::table('promotion_contacts')->where('contact_hash', $hash)->pluck('client_id')->unique();
            if ($clients->count() > 1 || ($identity->client_id && $clients->count() && (int) $identity->client_id !== (int) $clients[0])) {
                return null;
            }
            $client = $identity->client_id ?? ($clients[0] ?? null);
            DB::table('promotion_identities')->where('id', $identity->id)->update(['client_id' => $client, 'registered_at' => DB::table('users')->where('email', mb_strtolower(trim($email)))->where('status', 'active')->value('created_at'), 'verified_at' => now(), 'updated_at' => now()]);
            if ($client && ! $identity->client_id) {
                $this->attachHistory($identity->id, (int) $client);
            }

            return DB::table('promotion_identities')->find($identity->id);
        }, 3);
    }

    public function current(Request $request): ?object
    {
        if (! $this->indexed()) {
            return null;
        }
        $user = $request->user();
        if ($user?->email_verified_at) {
            return $this->verifiedEmail($user->email);
        }
        $scope = $request->session()->get('promotion_identity');
        if (! is_array($scope) || ($scope['expires'] ?? 0) <= now()->timestamp) {
            return null;
        }
        $identity = DB::table('promotion_identities')->find($scope['id']);
        if (! $identity) {
            return null;
        }
        $clients = DB::table('promotion_contacts')->where('contact_hash', $identity->contact_hash)->pluck('client_id');
        if ($clients->count() > 1 || ($identity->client_id && $clients->count() && (int) $clients[0] !== (int) $identity->client_id)) {
            return null;
        }

        if (! $identity->client_id && $clients->count() === 1) {
            $identity = DB::transaction(function () use ($identity, $clients) {
                $current = DB::table('promotion_identities')->where('id', $identity->id)->lockForUpdate()->firstOrFail();
                if ($current->client_id && (int) $current->client_id !== (int) $clients[0]) {
                    return null;
                }
                $this->attachHistory($identity->id, (int) $clients[0]);
                DB::table('promotion_identities')->where('id', $identity->id)->update(['client_id' => $clients[0], 'updated_at' => now()]);
                $current->client_id = $clients[0];

                return $current;
            }, 3);
        }

        return $identity;
    }

    public function forClient(?int $id): ?object
    {
        if (! $id || ! $this->indexed()) {
            return null;
        }
        $client = DB::table('clients')->where('id', $id)->where('active', true)->first();

        if (! $client) {
            return null;
        }

        $known = DB::table('promotion_identities')->where('client_id', $id)->orderByDesc('registered_at')->first();
        if (! $known && filter_var(trim($client->email ?? ''), FILTER_VALIDATE_EMAIL) && DB::table('promotion_identities')->where('contact_hash', $this->hash($client->email))->exists()) {
            // This path is used only by authorized POS/simulation staff selecting an existing commercial customer.
            return $this->verifiedEmail($client->email);
        }

        return $known ?? (object) ['id' => null, 'client_id' => $id, 'created_at' => $client->created_at, 'verified_at' => now()];
    }

    private function attachHistory(int $identityId, int $clientId): void
    {
        // Only fill an unlinked history after verified contact resolution; never move a conflicting client's records.
        foreach (['promotion_purchases', 'promotion_redemptions'] as $table) {
            DB::table($table)->where('identity_id', $identityId)->whereNull('client_id')->update(['client_id' => $clientId]);
        }
    }

    public function syncContact(object $client): void
    {
        if (! $this->available()) {
            return;
        }
        DB::table('promotion_contacts')->where('client_id', $client->id)->delete();
        if (filter_var(trim($client->email ?? ''), FILTER_VALIDATE_EMAIL)) {
            DB::table('promotion_contacts')->insertOrIgnore(['client_id' => $client->id, 'contact_hash' => $this->hash($client->email)]);
        }
    }

    public function facts(?object $identity): callable
    {
        $client = $identity?->client_id ? DB::table('clients')->find($identity->client_id) : null;
        $user = request()->user();
        $registered = ! empty($identity?->registered_at) || $user?->email_verified_at && $identity && hash_equals($identity->contact_hash ?? '', $this->hash($user->email));
        $linkedUser = $identity?->client_id ? DB::table('website_customer_links as l')->join('users as u', 'u.id', '=', 'l.user_id')->where('l.client_id', $identity->client_id)->whereNotNull('u.email_verified_at')->where('u.status', 'active')->first(['u.created_at']) : null;
        $registered = $registered || $linkedUser !== null;
        $registrationDate = $identity?->registered_at ?? $linkedUser?->created_at;
        $indexed = $identity ? $this->indexed() : false;
        $memo = [];

        return function (string $field, ?int $days = null) use ($identity, $client, $registered, $registrationDate, $indexed, &$memo) {
            if (! $identity || ! $indexed) {
                return null;
            }
            $key = $field.':'.$days;
            if (array_key_exists($key, $memo)) {
                return $memo[$key];
            }
            $query = DB::table('promotion_purchases')->where('status', 'completed')->where(function ($q) use ($identity) {
                $q->where('identity_id', $identity->id ?? 0);
                if ($identity->client_id) {
                    $q->orWhere('client_id', $identity->client_id);
                }
            })->when($days, fn ($q) => $q->where('completed_at', '>=', now()->subDays($days)));

            return $memo[$key] = match ($field) {
                'completed_eligible_purchases' => (int) $query->count(),
                'completed_eligible_online_purchases' => (int) $query->where('channel', 'online')->count(),
                'last_eligible_purchase' => ($date = $query->max('completed_at')) ? substr($date, 0, 10) : null,
                'account_status' => $registered ? 'registered' : 'guest',
                'customer_type' => $client ? (int) $client->client_type_id : null, 'customer_id' => $client ? (int) $client->id : null,
                'registration_date' => $registrationDate ? substr($registrationDate, 0, 10) : null,
                'relationship_date' => substr((string) ($client->created_at ?? $identity->created_at), 0, 10),
                'groups' => $client ? DB::table('promotion_group_members')->where('client_id', $client->id)->pluck('group_key')->all() : [],
                'promotion_redemptions' => (int) DB::table('promotion_redemptions')->where('status', 'confirmed')->where(function ($q) use ($identity) {
                    $q->where('identity_id', $identity->id ?? 0);
                    if ($identity->client_id) {
                        $q->orWhere('client_id', $identity->client_id);
                    }
                })->when($days, fn ($q) => $q->where('created_at', '>=', now()->subDays($days)))->count(), default => null,
            };
        };
    }
}
