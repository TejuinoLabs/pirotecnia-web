<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccessInvitation extends Notification
{
    public function __construct(private string $url) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Tu acceso a Pirotecnia San Rafael')->greeting('Hola '.$notifiable->name)
            ->line('Recibiste una invitación para establecer tu contraseña con tu misma identidad de acceso.')
            ->action('Aceptar invitación', $this->url)->line('El enlace es personal, de un solo uso y vence en 48 horas. Si no lo solicitaste, ignora este mensaje.');
    }
}
