<?php

namespace App\Notifications;

use App\Contracts\BrandResolverInterface;
use App\Contracts\Mail\HasMailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso de que se aseguró la cuenta al verificar el correo por código de un solo uso (módulo `otp-login`): contraseña
 * cambiada y sesiones, API keys y 2FA previos cerrados.
 */
class AccountSecuredNotification extends Notification implements HasMailTemplate, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 15;

    public static function mailTemplateKey(): string
    {
        return 'account_secured';
    }

    public function __construct()
    {
        /** @var string|null $queue */
        $queue = config('mail-system.queue', 'default');
        $this->onQueue($queue);
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $brand = app(BrandResolverInterface::class)->get()['name'];

        return (new MailMessage)
            ->subject(__('otp-login.secured.subject'))
            ->greeting(__('otp-login.secured.greeting', ['name' => $notifiable->name ?? '']))
            ->line(__('otp-login.secured.body'))
            ->line(__('otp-login.secured.ignore'))
            ->salutation(__('otp-login.secured.salutation', ['app' => $brand]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['type' => 'account_secured'];
    }
}
