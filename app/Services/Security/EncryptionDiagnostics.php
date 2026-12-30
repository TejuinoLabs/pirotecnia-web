<?php

namespace App\Services\Security;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class EncryptionDiagnostics
{
    public const WEBSITE = [
        'website_event_requests' => ['contact', 'details'],
        'website_customer_actions' => ['payload'],
        'website_quotation_publications' => ['snapshot'],
        'website_quotation_versions' => ['snapshot'],
        'website_verifications' => ['delivery'],
    ];

    public const ADDITIONAL = [
        'payment_provider_accounts' => ['legacy_access_token', 'access_token', 'refresh_token'],
        'payment_oauth_states' => ['verifier'],
        'public_catalog_requests' => ['customer'],
        'public_request_payments' => ['provider_request'],
        'pos_payment_intents' => ['snapshot', 'provider_request'],
        'pos_drafts' => ['payment_request'],
        'pos_checkouts' => ['receipt'],
        'pos_receipt_shares' => ['snapshot'],
        'pos_season_payment_requests' => ['body', 'receipt'],
        'pos_account_devices' => ['vault_key'],
        'pos_continuity_devices' => ['vault_key'],
    ];

    public function configuration(): array
    {
        $key = (string) config('app.key');
        $raw = $this->decodeKey($key);
        $cipher = (string) config('app.cipher');
        $env = [];
        try {
            if (is_file(app()->environmentFilePath())) {
                $env = \Dotenv\Dotenv::parse(file_get_contents(app()->environmentFilePath()));
            }
        } catch (\Throwable) {/* Only a boolean is reported; never include parser messages containing configuration values. */
        }
        $roundTrip = false;
        try {
            $roundTrip = Crypt::decryptString(Crypt::encryptString('encryption-diagnostic')) === 'encryption-diagnostic';
        } catch (\Throwable) {
        }

        return ['php_version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'environment' => app()->environment(), 'debug_enabled' => (bool) config('app.debug'), 'cipher' => $cipher, 'key_present' => $key !== '', 'key_length_valid' => Encrypter::supported($raw, $cipher), 'runtime_key_matches_env' => isset($env['APP_KEY']) ? hash_equals((string) $env['APP_KEY'], $key) : null, 'encrypter_matches_configuration' => hash_equals(app('encrypter')->getKey(), $raw), 'previous_key_count' => count(config('app.previous_keys', [])), 'configuration_cached' => app()->configurationIsCached(), 'round_trip_ok' => $roundTrip, 'database_driver' => DB::connection()->getDriverName(), 'database_host_is_loopback' => in_array(DB::connection()->getConfig('host'), ['localhost', '127.0.0.1', '::1'], true), 'session_driver' => config('session.driver'), 'cookies_encrypted' => in_array(\Illuminate\Cookie\Middleware\EncryptCookies::class, app('router')->getMiddlewareGroups()['web'] ?? [], true), 'session_encryption_enabled' => (bool) config('session.encrypt')];
    }

    private function decodeKey(string $key): string
    {
        return str_starts_with($key, 'base64:') ? (base64_decode(substr($key, 7), true) ?: '') : $key;
    }

    /** Read-only authentication checks. Never return or log plaintext, ciphertext, keys, tokens or hashes. */
    public function inspect(bool $additional = false): array
    {
        $report = [];
        foreach (self::WEBSITE + ($additional ? self::ADDITIONAL : []) as $table => $fields) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($fields as $field) {
                if (! Schema::hasColumn($table, $field)) {
                    continue;
                }$stats = ['table' => $table, 'column' => $field, 'checked' => 0, 'readable' => 0, 'unreadable' => 0, 'authentication_failed' => 0, 'invalid_payload' => 0, 'valid_envelope_unreadable' => 0];
                DB::table($table)->whereNotNull($field)->where($field, '!=', '')->select('id', $field)->orderBy('id')->chunkById(100, function ($rows) use ($field, &$stats) {
                    foreach ($rows as $row) {
                        $stats['checked']++;
                        try {
                            Crypt::decryptString($row->$field);
                            $stats['readable']++;
                        } catch (DecryptException $e) {
                            $stats['unreadable']++;
                            if ($e->getMessage() === 'The MAC is invalid.') {
                                $stats['authentication_failed']++;
                            } else {
                                $stats['invalid_payload']++;
                            }$payload = json_decode(base64_decode($row->$field, true) ?: '', true);
                            if (is_array($payload) && is_string($payload['iv'] ?? null) && is_string($payload['value'] ?? null) && is_string($payload['mac'] ?? null)) {
                                $stats['valid_envelope_unreadable']++;
                            }
                        }
                    }
                });
                $report[] = $stats;
            }
        }

        return $report;
    }
}
