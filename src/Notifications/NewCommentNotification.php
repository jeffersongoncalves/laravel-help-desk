<?php

namespace JeffersonGoncalves\HelpDesk\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use JeffersonGoncalves\HelpDesk\Concerns\MarksMailAsAutomated;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;

class NewCommentNotification extends Notification implements ShouldQueue
{
    use MarksMailAsAutomated;
    use Queueable;

    public function __construct(
        public readonly Ticket $ticket,
        public readonly TicketComment $comment,
    ) {
        $this->queue = config('help-desk.notifications.queue', 'default');
    }

    public function via(object $notifiable): array
    {
        return config('help-desk.notifications.channels', ['mail']);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $author = $this->comment->resolvedAuthor();
        $authorName = $author !== null && method_exists($author, 'getName')
            ? $author->getName()
            : ($this->comment->author_name ?? 'System');

        $message = (new MailMessage)
            ->subject(__('help-desk::notifications.comment_added.subject', [
                'reference' => $this->ticket->reference_number,
            ]))
            ->greeting(__('help-desk::notifications.comment_added.greeting'))
            ->line(__('help-desk::notifications.comment_added.body'))
            ->line(__('help-desk::notifications.comment_added.author', [
                'author' => $authorName,
            ]))
            ->action(__('help-desk::notifications.comment_added.action'), $this->ticket->notificationUrl($notifiable));

        if (config('help-desk.email.threading_enabled', true)) {
            $this->addThreadingHeaders($message);
        }

        return $this->markAsAutomated($message);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'ticket_id' => $this->ticket->id,
            'ticket_uuid' => $this->ticket->uuid,
            'reference_number' => $this->ticket->reference_number,
            'comment_id' => $this->comment->id,
        ];
    }

    protected function addThreadingHeaders(MailMessage $message): void
    {
        $domain = parse_url(config('app.url', 'localhost'), PHP_URL_HOST) ?: 'localhost';
        $messageId = sprintf('%s-%s-%s@%s', $this->ticket->uuid, 'comment', $this->comment->id, $domain);
        $references = sprintf('<%s-%s@%s>', $this->ticket->uuid, 'created', $domain);

        $message->withSymfonyMessage(function ($symfonyMessage) use ($messageId, $references) {
            $symfonyMessage->getHeaders()->addIdHeader('Message-ID', $messageId);
            $symfonyMessage->getHeaders()->addTextHeader('In-Reply-To', $references);
            $symfonyMessage->getHeaders()->addTextHeader('References', $references);
            $symfonyMessage->getHeaders()->addTextHeader('X-HelpDesk-Ticket-Ref', $this->ticket->reference_number);
        });
    }
}
