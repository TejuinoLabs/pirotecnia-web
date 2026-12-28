<?php

namespace App\Services\PublicCatalog;

use App\Services\Commercial\Fixed;

/** Read-only customer language. It never changes a domain status or grants an operation. */
final class RequestTrackingPresentation
{
    public function status(string $status): array
    {
        [$title, $description, $tone, $icon] = match ($status) {
            'received' => ['Recibimos tu solicitud', 'El equipo revisará la información y te responderá aquí.', 'info', 'inbox'],
            'under_review' => ['Estamos revisando tu solicitud', 'Consulta la conversación para conocer los mensajes del equipo.', 'info', 'search'],
            'pending_information' => ['Necesitamos información adicional', 'Revisa el mensaje del equipo en la conversación.', 'warning', 'chat'],
            'confirmed' => ['Revisión confirmada', 'El pago y el avance de la entrega se consultan por separado.', 'success', 'check'],
            'preparing' => ['Solicitud en preparación', 'El avance físico se registra en la sección Entrega.', 'info', 'inventory'],
            'ready' => ['Revisión lista', 'Consulta el estado de cada entrega antes de acudir o esperar un envío.', 'success', 'check'],
            'authorized_delivery' => ['Entrega autorizada', 'La autorización no confirma que el pedido haya salido o se haya entregado.', 'info', 'local_shipping'],
            'completed' => ['Solicitud completada', 'Conservamos tus productos y mensajes. El estado del pago y de la entrega se consulta por separado.', 'success', 'check_circle'],
            'cancelled' => ['Solicitud cancelada', 'La solicitud terminó. Puedes consultar el historial; no se reactivará por enviar un mensaje.', 'neutral', 'cancel'],
            'rejected' => ['Solicitud no aceptada', 'El historial y los mensajes del equipo se conservan para consulta.', 'neutral', 'info'],
            default => ['Consulta tu solicitud', 'El equipo puede ayudarte a aclarar el estado actual.', 'neutral', 'info'],
        };

        return ['code' => $status, 'title' => $title, 'description' => $description, 'tone' => $tone, 'icon' => $icon, 'closed' => in_array($status, ['completed', 'cancelled', 'rejected'], true)];
    }

    public function items(array $items): array
    {
        return array_map(function ($line) {
            $name = trim($line['name'] ?? $line['display_name'] ?? 'Producto');
            $presentation = trim($line['presentation_label'] ?? '');
            if ($presentation !== '' && str_ends_with($name, ' · '.$presentation)) {
                $name = substr($name, 0, -strlen(' · '.$presentation));
            }
            $subtotal = isset($line['unit_price']) ? Fixed::money(Fixed::line(Fixed::parse((string) $line['quantity'], 3), Fixed::parse((string) $line['unit_price']))) : null;

            return array_replace($line, ['display_name' => $name, 'presentation_label' => $presentation, 'subtotal' => $subtotal, 'text_needs_review' => str_contains($name.$presentation, "\u{FFFD}")]);
        }, $items);
    }
}
