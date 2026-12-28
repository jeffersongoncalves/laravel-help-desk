<?php

use Illuminate\Support\Facades\Notification;
use JeffersonGoncalves\HelpDesk\Events\TicketAssigned;
use JeffersonGoncalves\HelpDesk\Listeners\SendTicketAssignedNotification;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Notifications\TicketAssignedNotification;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;

beforeEach(function () {
    Notification::fake();

    $this->ticket = Ticket::factory()->create();
    $this->alice = TestUser::create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $this->bob = TestUser::create(['name' => 'Bob', 'email' => 'bob@example.com']);
});

it('does not email an operator who assigned the ticket to themselves', function () {
    (new SendTicketAssignedNotification)->handle(new TicketAssigned($this->ticket, $this->alice, $this->alice->fresh()));

    Notification::assertNothingSent();
});

it('emails an operator who was assigned by someone else or by nobody in particular', function () {
    (new SendTicketAssignedNotification)->handle(new TicketAssigned($this->ticket, $this->alice, $this->bob));
    (new SendTicketAssignedNotification)->handle(new TicketAssigned($this->ticket, $this->bob));

    Notification::assertSentTo([$this->alice, $this->bob], TicketAssignedNotification::class);
});
