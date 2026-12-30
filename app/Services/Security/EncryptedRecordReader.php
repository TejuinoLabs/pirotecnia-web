<?php

namespace App\Services\Security;

use App\Exceptions\EncryptedDataUnavailable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Explicit read boundary. Never changes casts, raw attributes, keys, or the database. */
final class EncryptedRecordReader
{
    private array $reported = [];

    public function read(Model $record, array $fields): array
    {
        $values = [];
        $failed = [];
        foreach ($fields as $field) {
            try {
                $values[$field] = $record->getAttribute($field);
            } catch (DecryptException) {
                $failed[] = $field;
            }
        }
        if (! $failed) {
            return ['readable' => true, 'values' => $values, 'reference' => null, 'failed_fields' => []];
        }
        $identity = $record->getTable().':'.$record->getKey();
        if (! isset($this->reported[$identity])) {
            $reference = 'ENC-'.Str::uuid();
            $this->reported[$identity] = $reference;
            Log::error('encrypted_record.unavailable', ['reference' => $reference, 'record_type' => $record->getTable(), 'record_id' => $record->getKey(), 'fields' => $failed, 'operation' => 'read', 'reason' => 'ciphertext_not_authenticated']);
        }

        return ['readable' => false, 'values' => [], 'reference' => $this->reported[$identity], 'failed_fields' => $failed];
    }

    public function requireReadable(Model $record, array $fields): void
    {
        $result = $this->read($record, $fields);
        if (! $result['readable']) {
            throw new EncryptedDataUnavailable($result['reference']);
        }
    }
}
