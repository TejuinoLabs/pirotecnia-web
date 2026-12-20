<?php

namespace App\Services\Authorization;

use Illuminate\Support\Facades\DB;

/** Construct inside a policy from real server records, never from a client's asserted grants. */
final readonly class AccessContext
{
    public const SCOPES = ['global', 'warehouse', 'sale_location', 'event', 'commercial_account'];

    public function __construct(public string $scopeType = 'global', public ?int $scopeId = null, public array $requiredLimits = [])
    {
        if (! in_array($scopeType, self::SCOPES, true) || (($scopeType === 'global') !== ($scopeId === null)) || ($scopeId !== null && $scopeId < 1)) {
            throw new \InvalidArgumentException('Ámbito inválido.');
        }
        foreach ($requiredLimits as $key => $value) {
            if (! is_string($key) || ! is_int($value) || $value < 0) {
                throw new \InvalidArgumentException('Usa límites enteros no negativos, en unidades menores.');
            }
        }
    }

    public static function resource(string $type, int $id, array $requiredLimits = []): self
    {
        $table = match ($type) {
            'warehouse', 'sale_location' => 'inventory_locations', 'event' => 'events', 'commercial_account' => 'commercial_accounts', default => null
        };
        abort_unless($table && DB::table($table)->where('id', $id)->exists(), 404);

        return new self($type, $id, $requiredLimits);
    }

    public function coveredBy(object $assignment): bool
    {
        if (! in_array($assignment->scope_type, self::SCOPES, true) || (($assignment->scope_type === 'global') !== ($assignment->scope_id === null))) {
            return false;
        }
        if ($assignment->scope_type !== 'global' && ($assignment->scope_type !== $this->scopeType || (int) $assignment->scope_id !== $this->scopeId)) {
            return false;
        }
        $limits = json_decode($assignment->limits ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($limits)) {
            return false;
        }
        foreach ($limits as $key => $ceiling) {
            if (! isset($this->requiredLimits[$key]) || ! is_int($ceiling) || $ceiling < $this->requiredLimits[$key]) {
                return false;
            }
        }

        return true;
    }
}
