<?php

namespace JeffersonGoncalves\HelpDesk\Listeners;

use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use JeffersonGoncalves\HelpDesk\Events\TicketCreated;
use JeffersonGoncalves\HelpDesk\Notifications\TicketCreatedNotification;

class SendTicketCreatedNotification implements ShouldQueueAfterCommit
{
    public function handle(TicketCreated $event): void
    {
        if (! config('help-desk.notifications.notify_on.ticket_created', true)) {
            return;
        }

        $event->ticket->notifyRequester(new TicketCreatedNotification($event->ticket));
    }
}
