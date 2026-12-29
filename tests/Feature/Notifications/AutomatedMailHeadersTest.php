<?php

use JeffersonGoncalves\HelpDesk\Enums\TicketStatus;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Notifications\NewCommentNotification;
use JeffersonGoncalves\HelpDesk\Notifications\OperatorTicketActivityNotification;
use JeffersonGoncalves\HelpDesk\Notifications\TicketAssignedNotification;
use JeffersonGoncalves\HelpDesk\Notifications\TicketAutomationTriggeredNotification;
use JeffersonGoncalves\HelpDesk\Notifications\TicketClosedNotification;
use JeffersonGoncalves\HelpDesk\Notifications\TicketCreatedNotification;
use JeffersonGoncalves\HelpDesk\Notifications\TicketStatusChangedNotification;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;
use Symfony\Component\Mime\Email;

it('marks every notification email as automatic', function (bool $threading) {
    config()->set('help-desk.email.threading_enabled', $threading);

    $user = TestUser::create(['name' => 'Jane Requester', 'email' => 'jane@example.com']);
    $author = ['author_type' => $user->getMorphClass(), 'author_id' => $user->id];
    $ticket = Ticket::factory()->create(['user_type' => $user->getMorphClass(), 'user_id' => $user->id]);
    $comment = TicketComment::factory()->for($ticket)->create($author);

    $notifications = [
        new NewCommentNotification($ticket, $comment),
        new OperatorTicketActivityNotification($ticket, $comment),
        new TicketAssignedNotification($ticket),
        new TicketAutomationTriggeredNotification($ticket),
        new TicketClosedNotification($ticket),
        new TicketCreatedNotification($ticket),
        new TicketStatusChangedNotification($ticket, TicketStatus::Open, TicketStatus::InProgress),
    ];

    foreach ($notifications as $notification) {
        $email = new Email;

        foreach ($notification->toMail($user)->callbacks as $callback) {
            $callback($email);
        }

        expect($email->getHeaders()->toString())
            ->toContain("Auto-Submitted: auto-generated\r\n")
            ->toContain("X-Auto-Response-Suppress: OOF, AutoReply\r\n");
    }
})->with(['with threading' => true, 'without threading' => false]);
