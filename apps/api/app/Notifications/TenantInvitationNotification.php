<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TenantInvitationNotification extends Notification
{
    public function __construct(
        private readonly string $tenantName,
        private readonly string $role,
        private readonly string $invitationUrl,
        private readonly string $expiresAt,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $roleLabel = $this->role === 'admin' ? 'администратор' : 'оператор заказов';

        return (new MailMessage)
            ->subject("Приглашение в кабинет компании «{$this->tenantName}»")
            ->greeting('Здравствуйте!')
            ->line("Вас пригласили в кабинет компании «{$this->tenantName}» с ролью: {$roleLabel}.")
            ->action('Принять приглашение', $this->invitationUrl)
            ->line('Ссылка действует до '.$this->expiresAt.' и может быть использована один раз.')
            ->line('Если вы не ожидали это приглашение, просто проигнорируйте письмо.');
    }
}
