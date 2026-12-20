<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class PosDiscountService
{
    public function authorize(User $actor): void
    {
        if (! app(PosAccess::class)->scoped($actor)) {
            app(AuthorizationService::class)->authorize($actor, 'sales.discounts.authorize');
            return;
        }
        $service = app(PosAuthorizationService::class); $draft = $service->draft();
        abort_unless($draft && $draft->owner_id === $actor->id, 403);
        $lines = DB::table('pos_draft_items')->where('draft_id', $draft->id)->get()->map(fn ($l) => (array) $l)->all();
        $summary = $this->calculate($actor, $lines, \App\Services\Inventory\InventoryData::json($draft->discounts));
        abort_unless($service->canDiscount($actor, $draft, $summary), 403, 'El descuento requiere otra persona autorizada.');
    }

    /** floor(a*b/d), without overflowing the integer representation. 0 <= b <= d. */
    public static function proportion(int $a, int $b, int $d): int
    {
        Data::assert($a >= 0 && $b >= 0 && $d > 0 && $b <= $d, 'Proporción inválida.');
        $q = intdiv($a, $d) * $b;
        $part = $a % $d;
        $partQ = 0;
        $r = 0;
        while ($b > 0) {
            if ($b % 2) {
                $q += $partQ;
                $r += $part;
                if ($r >= $d) {
                    $q++;
                    $r -= $d;
                }
            }
            $b = intdiv($b, 2);
            if ($b === 0) {
                break;
            }
            $partQ *= 2;
            $part *= 2;
            if ($part >= $d) {
                $partQ++;
                $part -= $d;
            }
        }

        return $q;
    }

    private function amount(array $rule, int $gross, int $quantity): int
    {
        $r = Validator::make($rule, ['type' => ['required', 'in:amount,percent,quantity,bonus'], 'value' => ['nullable', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D']])->validate();
        if ($r['type'] === 'bonus') {
            return $gross;
        }
        Data::assert(isset($r['value']), 'Indica el descuento.');
        $value = Fixed::parse($r['value']);
        $discount = match ($r['type']) {
            'amount' => $value,'percent' => self::proportion($gross, min($value, 10000), 10000),'quantity' => self::proportion($gross, min($value * 10, $quantity), $quantity)
        };
        Data::assert($r['type'] !== 'percent' || $value <= 10000, 'Máximo 100%.');
        Data::assert($r['type'] !== 'quantity' || $value * 10 <= $quantity, 'La bonificación excede la cantidad.');
        Data::assert($discount <= $gross, 'El descuento excede el importe.');

        return $discount;
    }

    public function calculate(User $actor, array $lines, array $rules): array
    {
        $rules = Validator::make($rules, ['lines' => ['sometimes', 'array', 'max:50'], 'lines.*' => ['array:type,value'], 'total' => ['sometimes', 'array', 'max:10']])->validate();
        $gross = [];
        $discount = [];
        foreach ($lines as $line) {
            $key = $line['line_uuid'];
            $gross[$key] = Fixed::line(Fixed::parse($line['quantity'], 3), Fixed::parse($line['unit_price'] ?? '0.00'));
            $discount[$key] = 0;
        }
        if ($rules) {
            if (! app(PosAccess::class)->scoped($actor)) $this->authorize($actor);
            Data::assert(count($rules) <= 2, 'Configuración de descuentos inválida.');
        }
        foreach ($rules['lines'] ?? [] as $key => $rule) {
            Data::assert(isset($gross[$key]), 'El descuento pertenece a una partida ausente.');
            $line = collect($lines)->firstWhere('line_uuid', $key);
            $discount[$key] = $this->amount($rule, $gross[$key], Fixed::parse($line['quantity'], 3));
        }
        $remaining = [];
        foreach ($gross as $key => $amount) {
            $remaining[$key] = $amount - $discount[$key];
        }
        $total = array_sum($remaining);
        if (isset($rules['total'])) {
            $globalRules = array_is_list($rules['total']) ? $rules['total'] : [$rules['total']];
            foreach ($globalRules as $globalRule) {
                Data::assert(is_array($globalRule), 'Descuento inválido.');
                Data::assert(($globalRule['type'] ?? null) !== 'quantity', 'El descuento por cantidad corresponde a una partida.');
                $global = $this->amount($globalRule, $total, 1000);
                if ($total > 0) {
                    $allocated = 0;
                    foreach ($remaining as $key => $amount) {
                        $share = self::proportion($global, $amount, $total);
                        $discount[$key] += $share;
                        $remaining[$key] -= $share;
                        $allocated += $share;
                    }
                    $rest = $global - $allocated;
                    foreach ($remaining as $key => $amount) {
                        if ($rest === 0) {
                            break;
                        }if ($amount > 0) {
                            $discount[$key]++;
                            $remaining[$key]--;
                            $rest--;
                        }
                    }
                }
                $total = array_sum($remaining);
            }
        }

        return ['gross_cents' => array_sum($gross), 'discount_cents' => array_sum($discount), 'total_cents' => array_sum($remaining), 'lines' => $discount, 'net_lines' => $remaining];
    }
}
