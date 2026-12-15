<?php

namespace App\Services\Promotions;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** A closed, typed language. No expressions or query fragments are evaluated. */
class CustomerSegmentEvaluator
{
    public const FIELDS = [
        'completed_eligible_purchases' => ['Compras elegibles completadas', 'number'],
        'completed_eligible_online_purchases' => ['Compras elegibles en línea', 'number'],
        'account_status' => ['Estado de la cuenta', 'string'], 'customer_type' => ['Tipo de cliente', 'number'],
        'relationship_date' => ['Inicio de la relación comercial', 'date'], 'registration_date' => ['Fecha de registro', 'date'],
        'last_eligible_purchase' => ['Última compra elegible', 'date'], 'promotion_redemptions' => ['Beneficios utilizados', 'number'],
        'customer_id' => ['Cliente específico', 'number'], 'groups' => ['Grupos del cliente', 'list'],
    ];

    public const OPERATORS = ['eq' => 'Igual a', 'ne' => 'Distinto de', 'gt' => 'Mayor que', 'gte' => 'Mayor o igual', 'lt' => 'Menor que', 'lte' => 'Menor o igual', 'between' => 'Entre', 'contains' => 'Contiene', 'in' => 'En la lista', 'not_in' => 'Fuera de la lista'];

    public function validate(array $node, int $depth = 0): array
    {
        if ($depth > 12) {
            $this->invalid('Agrupa las condiciones en un máximo de 12 niveles.');
        }
        if (isset($node['rules'])) {
            Validator::make($node, ['operator' => ['required', 'in:AND,OR'], 'rules' => ['required', 'array', 'min:1', 'max:1000']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(['rules' => 'condiciones', 'operator' => 'comparación', 'field' => 'campo', 'value' => 'valor', 'period_days' => 'período en días'])->validate();

            return ['operator' => $node['operator'], 'rules' => array_map(fn ($r) => is_array($r) ? $this->validate($r, $depth + 1) : $this->invalid('Revisa la condición.'), $node['rules'])];
        }
        $data = Validator::make($node, ['field' => ['required', 'in:'.implode(',', array_keys(self::FIELDS))], 'operator' => ['required', 'in:'.implode(',', array_keys(self::OPERATORS))], 'value' => ['present'], 'period_days' => ['nullable', 'integer', 'between:1,36500']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(['rules' => 'condiciones', 'operator' => 'comparación', 'field' => 'campo', 'value' => 'valor', 'period_days' => 'período en días'])->validate();
        $type = self::FIELDS[$data['field']][1];
        $op = $data['operator'];
        $value = $data['value'];
        if (! empty($data['period_days']) && ! in_array($data['field'], ['completed_eligible_purchases', 'completed_eligible_online_purchases', 'promotion_redemptions'])) {
            $this->invalid('El período solo aplica a conteos de compras o beneficios.');
        }
        if ($type === 'list' && $op !== 'contains') {
            $this->invalid('Para grupos utiliza «Contiene».');
        }
        if ($type !== 'list' && $op === 'contains') {
            $this->invalid('«Contiene» corresponde a grupos.');
        }
        if ($type === 'string' && ! in_array($op, ['eq', 'ne', 'in', 'not_in'])) {
            $this->invalid('Selecciona igualdad o pertenencia para el estado de cuenta.');
        }
        $values = in_array($op, ['in', 'not_in', 'between']) ? $value : [$value];
        if (! is_array($values) || ! count($values) || ($op === 'between' && count($values) !== 2)) {
            $this->invalid('Indica una lista de valores; «Entre» requiere dos límites.');
        }
        foreach ($values as $v) {
            if ($type === 'number' && (! is_int($v) || $v < 0)) {
                $this->invalid('Los conteos y referencias deben ser enteros mayores o iguales a cero.');
            }
            if ($type === 'date' && (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)))) {
                $this->invalid('Utiliza una fecha válida en formato año-mes-día.');
            }
            if (in_array($type, ['string', 'list']) && (! is_string($v) || mb_strlen($v) > 100)) {
                $this->invalid('El valor debe ser un texto de hasta 100 caracteres.');
            }
            if ($data['field'] === 'account_status' && ! in_array($v, ['guest', 'registered'])) {
                $this->invalid('Selecciona invitado o registrado.');
            }
        }
        if ($op === 'between' && $value[0] > $value[1]) {
            $this->invalid('El límite inicial no puede superar al final.');
        }

        return $data;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['conditions' => $message]);
    }

    public function evaluate(array $node, callable $facts): array
    {
        if (isset($node['rules'])) {
            $children = array_map(fn ($r) => $this->evaluate($r, $facts), $node['rules']);
            $passed = $node['operator'] === 'AND' ? ! in_array(false, array_column($children, 'passed'), true) : in_array(true, array_column($children, 'passed'), true);

            return ['passed' => $passed, 'label' => $node['operator'] === 'AND' ? 'Todas las condiciones' : 'Cualquiera de las condiciones', 'children' => $children];
        }
        $actual = $facts($node['field'], $node['period_days'] ?? null);
        $expected = $node['value'];
        $pass = $actual !== null && match ($node['operator']) {
            'eq' => $actual === $expected, 'ne' => $actual !== $expected,'gt' => $actual > $expected,'gte' => $actual >= $expected,'lt' => $actual < $expected,'lte' => $actual <= $expected,
            'between' => $actual >= $expected[0] && $actual <= $expected[1],'in' => in_array($actual, $expected, true),'not_in' => ! in_array($actual, $expected, true),'contains' => is_array($actual) && in_array($expected, $actual, true), default => false,
        };

        return ['passed' => $pass, 'label' => self::FIELDS[$node['field']][0].' · '.self::OPERATORS[$node['operator']], 'actual' => $actual, 'expected' => $expected, 'period_days' => $node['period_days'] ?? null];
    }
}
