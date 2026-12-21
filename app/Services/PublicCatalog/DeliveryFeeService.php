<?php

namespace App\Services\PublicCatalog;

use App\Services\Commercial\Fixed;
use App\Services\Inventory\InventoryData as Data;

class DeliveryFeeService
{
    public function reviewedQuote(array $config, array $input): array
    {
        if (in_array($input['delivery_method'] ?? null, ['rapid', 'scheduled'], true)) {
            return $this->quote($config, $input);
        }
        if (($config['distance_method'] ?? 'radius') === 'radius') {
            return $this->quote($config, $input);
        }
        Data::assert($config['delivery_enabled'] ?? false, 'La entrega no está habilitada.');
        $distance = (float) ($input['distance_km'] ?? -1);
        Data::assert($distance >= 0 && $distance <= (float) $config['max_km'], 'La distancia está fuera de la cobertura autorizada.');
        foreach ($config['ranges'] as $range) {
            if ($distance <= (float) $range['up_to_km']) {
                return ['configuration' => $config, 'status' => 'quoted', 'method' => 'road', 'distance_km' => $distance, 'fee_cents' => max(Fixed::parse($config['minimum_fee']), Fixed::parse($range['fee'])), 'authorized' => false, 'quoted_at' => now()->toIso8601String()];
            }
        }
        Data::assert(false, 'Falta configurar la tarifa para esa distancia.');
    }

    /** This quote is a price proposal, never a transportation authorization. */
    public function quote(array $config, array $destination): array
    {
        Data::assert($config['delivery_enabled'] ?? false, 'La entrega a domicilio no está habilitada.');
        if (in_array($destination['delivery_method'] ?? null, ['rapid', 'scheduled'], true)) {
            $method = $destination['delivery_method'];

            return ['configuration' => $config, 'status' => 'quoted', 'method' => 'flat', 'delivery_method' => $method, 'fee_cents' => Fixed::parse($config[$method.'_fee'] ?? ($method === 'rapid' ? '120.00' : '70.00')), 'authorized' => false, 'quoted_at' => now()->toIso8601String()];
        }
        $snapshot = ['configuration' => $config, 'destination' => array_intersect_key($destination, array_flip(['latitude', 'longitude'])), 'authorized' => false, 'quoted_at' => now()->toIso8601String()];
        if (($config['distance_method'] ?? 'radius') !== 'radius' || ! isset($destination['latitude'], $destination['longitude'])) {
            return $snapshot + ['status' => 'manual_review', 'fee_cents' => null, 'method' => $config['distance_method'] ?? 'radius'];
        }
        $lat1 = deg2rad((float) $config['origin_latitude']);
        $lat2 = deg2rad((float) $destination['latitude']);
        $dlat = $lat2 - $lat1;
        $dlon = deg2rad((float) $destination['longitude'] - (float) $config['origin_longitude']);
        $a = sin($dlat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dlon / 2) ** 2;
        $km = 6371.0088 * 2 * atan2(sqrt(max(0, $a)), sqrt(max(0, 1 - $a)));
        Data::assert($km <= (float) $config['max_km'], 'El destino está fuera de la cobertura autorizada.', 'DELIVERY_OUTSIDE_COVERAGE');
        foreach ($config['ranges'] as $range) {
            if ($km <= (float) $range['up_to_km']) {
                return $snapshot + ['status' => 'quoted', 'method' => 'radius', 'distance_km' => round($km, 3), 'fee_cents' => max(Fixed::parse($config['minimum_fee']), Fixed::parse($range['fee']))];
            }
        }
        Data::assert(false, 'La distancia no tiene una tarifa configurada. Solicita revisión.');
    }
}
