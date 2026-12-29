<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use JeffersonGoncalves\HelpDesk\Enums\TicketStatus;
use JeffersonGoncalves\HelpDesk\Events\CommentAdded;
use JeffersonGoncalves\HelpDesk\Events\TicketAssigned;
use JeffersonGoncalves\HelpDesk\Events\TicketClosed;
use JeffersonGoncalves\HelpDesk\Events\TicketCreated;
use JeffersonGoncalves\HelpDesk\Events\TicketStatusChanged;
use JeffersonGoncalves\HelpDesk\Listeners\NotifyOperatorsOfTicketActivity;
use JeffersonGoncalves\HelpDesk\Listeners\SendCommentAddedNotification;
use JeffersonGoncalves\HelpDesk\Listeners\SendTicketAssignedNotification;
use JeffersonGoncalves\HelpDesk\Listeners\SendTicketClosedNotification;
use JeffersonGoncalves\HelpDesk\Listeners\SendTicketCreatedNotification;
use JeffersonGoncalves\HelpDesk\Listeners\SendTicketStatusChangedNotification;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Notifications\NewCommentNotification;
use JeffersonGoncalves\HelpDesk\Notifications\OperatorTicketActivityNotification;
use JeffersonGoncalves\HelpDesk\Notifications\TicketAssignedNotification;
use JeffersonGoncalves\HelpDesk\Notifications\TicketClosedNotification;
use JeffersonGoncalves\HelpDesk\Notifications\TicketCreatedNotification;
use JeffersonGoncalves\HelpDesk\Notifications\TicketStatusChangedNotification;
use JeffersonGoncalves\HelpDesk\Services\CommentService;
use JeffersonGoncalves\HelpDesk\Services\TicketService;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;

beforeEach(function () {
    Notification::fake();

    // The suite boots with help-desk.register_default_listeners off.
    Event::listen(TicketCreated::class, SendTicketCreatedNotification::class);
    Event::listen(TicketCreated::class, NotifyOperatorsOfTicketActivity::class);
    Event::listen(TicketAssigned::class, SendTicketAssignedNotification::class);
    Event::listen(CommentAdded::class, SendCommentAddedNotification::class);
    Event::listen(TicketStatusChanged::class, SendTicketStatusChangedNotification::class);
    Event::listen(TicketClosed::class, SendTicketClosedNotification::class);

    $this->requester = TestUser::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $this->operator = TestUser::create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $this->department = Department::create(['name' => 'Support', 'slug' => 'support', 'is_active' => true]);
    $this->operator->helpDeskDepartments()->attach($this->department->id);

    // Triggers every notification listener once.
    $this->handleTicket = function (): void {
        $tickets = app(TicketService::class);

        $ticket = $tickets->create([
            'department_id' => $this->department->id,
            'title' => 'Printer on fire',
            'description' => 'Help',
        ], $this->requester);

        $tickets->assign($ticket, $this->operator);
        app(CommentService::class)->addReply($ticket, $this->operator, 'On it');
        $tickets->changeStatus($ticket, TicketStatus::InProgress);
        $tickets->close($ticket);
    };
});

it('sends no notification when the transaction is rolled back', function () {
    DB::beginTransaction();
    ($this->handleTicket)();
    DB::rollBack();

    Notification::assertNothingSent();
});

it('sends the notifications once the transaction is committed', function () {
    DB::transaction(function () {
        ($this->handleTicket)();

        Notification::assertNothingSent();
    });

    Notification::assertSentTo($this->requester, TicketCreatedNotification::class);
    Notification::assertSentTo($this->requester, NewCommentNotification::class);
    Notification::assertSentTo($this->requester, TicketStatusChangedNotification::class);
    Notification::assertSentTo($this->requester, TicketClosedNotification::class);
    Notification::assertSentTo($this->operator, TicketAssignedNotification::class);
    Notification::assertSentTo($this->operator, OperatorTicketActivityNotification::class);
});
