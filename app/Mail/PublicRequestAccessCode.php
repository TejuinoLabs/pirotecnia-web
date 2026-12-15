<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class PublicRequestAccessCode extends Mailable
{
    public function __construct(public string $code) {}

    public function build(): static
    {
        return $this->subject('Verificación opcional de tu correo — San Rafael')->html('<p>Tu código para verificar el correo de tu solicitud es <strong>'.e($this->code).'</strong>.</p><p>Caduca en diez minutos. No lo compartas. Si no lo solicitaste, ignora este mensaje.</p>');
    }
}
