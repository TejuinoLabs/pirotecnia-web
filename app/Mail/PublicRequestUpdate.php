<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;

class PublicRequestUpdate extends Mailable
{
    use Queueable;

    public function __construct(public string $reference, public string $trackingUrl) {}

    public function build(): static
    {
        return $this->subject('Actualización de tu solicitud '.$this->reference)->html('<p>Hay una actualización de tu solicitud '.e($this->reference).'.</p><p><a href="'.e($this->trackingUrl).'">Ver mi solicitud</a></p><p>Guarda este enlace privado: quien lo tenga podrá consultar y modificar tu solicitud. La verificación por correo es opcional. La solicitud está sujeta a confirmación del equipo.</p>');
    }
}
