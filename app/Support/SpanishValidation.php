<?php

namespace App\Support;

/** Shared boundary messages for POS and request APIs, including indexed line fields. */
class SpanishValidation
{
    public static function messages(): array
    {
        return [
            'required' => 'Completa el campo :attribute.', 'present' => 'Incluye el campo :attribute.',
            'required_if' => 'Completa :attribute para la opción seleccionada.', 'accepted' => 'Debes aceptar :attribute.',
            'string' => ':attribute debe contener texto.', 'integer' => ':attribute debe ser un número entero.',
            'numeric' => ':attribute debe ser un número.', 'boolean' => 'Selecciona una opción válida para :attribute.',
            'uuid' => 'La referencia de :attribute no es válida.', 'email' => 'Captura un correo electrónico válido.',
            'regex' => 'Revisa el formato de :attribute.', 'in' => 'La opción de :attribute no está disponible.',
            'array' => 'Revisa los datos de :attribute.', 'exists' => 'El registro de :attribute ya no está disponible.',
            'unique' => 'Ya existe un registro con este :attribute.', 'distinct' => 'No repitas :attribute.',
            'min.string' => ':attribute requiere al menos :min caracteres.', 'max.string' => ':attribute admite hasta :max caracteres.',
            'min.numeric' => ':attribute debe ser al menos :min.', 'max.numeric' => ':attribute no puede superar :max.',
            'min.array' => 'Agrega al menos :min elementos en :attribute.', 'max.array' => 'Máximo :max elementos en :attribute.',
            'between.numeric' => ':attribute debe estar entre :min y :max.', 'gt.numeric' => ':attribute debe ser mayor que :value.',
            'date_format' => 'Revisa la fecha de :attribute.', 'prohibited' => 'No se permite enviar :attribute en esta operación.',
        ];
    }

    public static function attributes(): array
    {
        return [
            'bank_transfer' => 'datos de transferencia', 'bank_transfer.enabled' => 'publicar datos de transferencia', 'bank_transfer.bank' => 'banco', 'bank_transfer.beneficiary' => 'beneficiario', 'bank_transfer.clabe' => 'CLABE (18 dígitos)', 'bank_transfer.account' => 'número de cuenta (6 a 20 dígitos)', 'bank_transfer.instructions' => 'instrucciones de pago', 'shipping_cost' => 'costo de envío', 'delivery_method' => 'forma de entrega', 'payment_method' => 'método de pago', 'rapid_fee' => 'tarifa de envío rápido', 'scheduled_fee' => 'tarifa de envío programado', 'request_id' => 'referencia de operación', 'revision' => 'revisión', 'device' => 'dispositivo', 'name' => 'nombre', 'email' => 'correo electrónico', 'phone' => 'teléfono', 'address' => 'dirección', 'client_type_id' => 'tipo de cliente', 'customer_id' => 'cliente', 'location_id' => 'punto de venta', 'date' => 'fecha', 'items' => 'partidas', 'items.*.quantity' => 'cantidad', 'items.*.unit_price' => 'precio unitario', 'items.*.presentation_id' => 'presentación', 'items.*.id' => 'partida', 'reason' => 'motivo', 'status' => 'estado', 'authorization_reference' => 'referencia de autorización', 'privacy_consent' => 'tratamiento de datos', 'ranges' => 'rangos de distancia'];
    }
}
