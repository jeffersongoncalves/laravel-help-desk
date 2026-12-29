<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use JeffersonGoncalves\HelpDesk\Events\CommentAdded;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailReceived;
use JeffersonGoncalves\HelpDesk\Listeners\NotifyOperatorsOfTicketActivity;
use JeffersonGoncalves\HelpDesk\Listeners\ProcessInboundEmail;
use JeffersonGoncalves\HelpDesk\Listeners\SendCommentAddedNotification;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Notifications\OperatorTicketActivityNotification;
use JeffersonGoncalves\HelpDesk\Services\InboundEmailService;
use JeffersonGoncalves\HelpDesk\Services\TicketService;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;

beforeEach(function () {
    Notification::fake();

    $this->requester = TestUser::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $this->operator = TestUser::create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $department = Department::factory()->create(['is_active' => true]);
    $this->operator->helpDeskDepartments()->attach($department->id);

    $this->ticket = app(TicketService::class)->create([
        'department_id' => $department->id,
        'title' => 'Printer on fire',
        'description' => 'Help',
    ], $this->requester);

    // The suite boots with help-desk.register_default_listeners off.
    Event::listen(InboundEmailReceived::class, ProcessInboundEmail::class);
    Event::listen(CommentAdded::class, SendCommentAddedNotification::class);
    Event::listen(CommentAdded::class, NotifyOperatorsOfTicketActivity::class);

    $this->answer = fn (array $data): InboundEmail => app(InboundEmailService::class)->store(array_merge([
        'message_id' => '<answer@example.com>',
        'in_reply_to' => '<notification@example.com>',
        'from_address' => 'jane@example.com',
        'to_addresses' => ['support@example.com'],
        'subject' => "Re: New Comment on Ticket {$this->ticket->reference_number}",
        'text_body' => 'It works again.',
        'auto_submitted' => 'auto-generated',
        'status' => 'pending',
    ], $data))->fresh();
});

it('keeps an auto-generated answer of the requester, and sends the requester nothing', function () {
    $email = ($this->answer)([]);

    expect($email->status)->toBe('processed')
        ->and($email->comment->ticket_id)->toBe($this->ticket->id)
        ->and($email->comment->body)->toBe('It works again.');

    Notification::assertSentTo($this->operator, OperatorTicketActivityNotification::class);
    Notification::assertNothingSentTo($this->requester);
});

it('opens no other ticket when the ticket is deleted before the answer is processed', function () {
    Event::forget(InboundEmailReceived::class);
    $email = ($this->answer)([]);
    $this->ticket->delete();

    app(ProcessInboundEmail::class)->handle(new InboundEmailReceived($email));

    expect($email->fresh()->status)->toBe('ignored')
        ->and(Ticket::count())->toBe(0);

    Notification::assertNothingSent();
});

it('still ignores an automatic reply that could be answered or that nobody typed', function (array $data) {
    expect(($this->answer)($data)->status)->toBe('ignored')
        ->and($this->ticket->comments()->count())->toBe(0)
        ->and(Ticket::count())->toBe(1);

    Notification::assertNothingSent();
})->with([
    'auto-replied' => [['auto_submitted' => 'auto-replied']],
    'from an operator' => [['from_address' => 'alice@example.com']],
    'about an unknown ticket' => [['subject' => 'Re: New Comment on Ticket HD-99999']],
    'from an unknown sender' => [['from_address' => 'joe@example.com']],
]);
