<?php

namespace JeffersonGoncalves\HelpDesk\Listeners;

use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use JeffersonGoncalves\HelpDesk\Events\TicketAssigned;
use JeffersonGoncalves\HelpDesk\Notifications\TicketAssignedNotification;

class SendTicketAssignedNotification implements ShouldQueueAfterCommit
{
    public function handle(TicketAssigned $event): void
    {
        if (! config('help-desk.notifications.notify_on.ticket_assigned', true)) {
            return;
        }

        $assignedTo = $event->assignedTo;
        $assignedBy = $event->assignedBy;

        // Whoever takes a ticket themselves already knows.
        if ($assignedBy !== null
            && $assignedBy->getMorphClass() === $assignedTo->getMorphClass()
            && $assignedBy->getKey() === $assignedTo->getKey()) {
            return;
        }

        if (method_exists($assignedTo, 'notify')) {
            $assignedTo->notify(new TicketAssignedNotification($event->ticket));
        }
    }
}
