<?php

use Illuminate\Support\Facades\Event;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailReceived;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Services\InboundEmailService;

beforeEach(function () {
    $this->service = app(InboundEmailService::class);
});

function inboundData(array $overrides = []): array
{
    return array_merge([
        'message_id' => '<unique@example.com>',
        'from_address' => 'sender@example.com',
        'to_addresses' => ['support@example.com'],
        'subject' => 'Subject',
        'text_body' => 'Body',
        'status' => 'pending',
    ], $overrides);
}

it('stores an inbound email and dispatches an event', function () {
    Event::fake([InboundEmailReceived::class]);

    $email = $this->service->store(inboundData());

    expect($email->message_id)->toBe('<unique@example.com>')
        ->and($email->status)->toBe('pending');

    Event::assertDispatched(InboundEmailReceived::class);
});

it('does not store duplicate emails with the same message id', function () {
    Event::fake([InboundEmailReceived::class]);

    $first = $this->service->store(inboundData());
    $second = $this->service->store(inboundData(['subject' => 'Different']));

    expect($second->id)->toBe($first->id)
        ->and(InboundEmail::count())->toBe(1);

    Event::assertDispatchedTimes(InboundEmailReceived::class, 1);
});

it('keeps an automatic reply without processing it', function (array $data) {
    $email = $this->service->store(inboundData($data))->fresh();

    expect($email->status)->toBe('ignored')
        ->and($email->error_message)->toBe('Automatic reply, not added to a ticket.')
        ->and($email->processed_at)->not->toBeNull();
})->with([
    'auto-replied' => [['auto_submitted' => 'auto-replied']],
    'with parameters' => [['auto_submitted' => 'Auto-Replied; owner-email="jane@example.com"']],
    'auto-generated, about a ticket' => [[
        'auto_submitted' => 'auto-generated',
        'in_reply_to' => '<rewritten-by-the-provider@example.com>',
        'subject' => 'Automatic reply: New Comment on Ticket HD-00001',
    ]],
    'auto-generated, answering a notification' => [[
        'auto_submitted' => 'auto-generated',
        'in_reply_to' => '<0b9c2f5e-6f0a-4c55-9d1f-2f8f6c1f7a10-created@example.com>',
        'subject' => 'Automatic reply: New Ticket Created: Printer on fire',
    ]],
]);

it('processes an email that is not an automatic reply', function (array $data) {
    expect($this->service->store(inboundData($data))->status)->toBe('pending');
})->with([
    'written by a person' => [['auto_submitted' => 'no', 'in_reply_to' => '<a@example.com>', 'subject' => 'Re: Ticket HD-00001']],
    'without the header' => [['auto_submitted' => null]],
    'an alert' => [['auto_submitted' => 'auto-generated', 'subject' => 'Disk full']],
    'a follow-up of an alert' => [['auto_submitted' => 'auto-generated', 'in_reply_to' => '<alert-1@example.com>', 'subject' => 'Disk full']],
]);

it('marks an email as processed', function () {
    $email = InboundEmail::factory()->create();
    $ticket = Ticket::factory()->create();
    $comment = TicketComment::factory()->for($ticket)->create();

    $this->service->markProcessed($email, $ticket->id, $comment->id);

    expect($email->fresh())
        ->status->toBe('processed')
        ->ticket_id->toBe($ticket->id)
        ->comment_id->toBe($comment->id);
});

it('marks an email as failed', function () {
    $email = InboundEmail::factory()->create();

    $this->service->markFailed($email, 'Something broke');

    expect($email->fresh())
        ->status->toBe('failed')
        ->error_message->toBe('Something broke');
});

it('marks an email as ignored', function () {
    $email = InboundEmail::factory()->create();

    $this->service->markIgnored($email);

    expect($email->fresh()->status)->toBe('ignored');
});

it('cleans old processed emails', function () {
    InboundEmail::factory()->processed()->create(['created_at' => now()->subDays(60)]);
    InboundEmail::factory()->ignored()->create(['created_at' => now()->subDays(60)]);
    InboundEmail::factory()->processed()->create(['created_at' => now()->subDay()]);
    InboundEmail::factory()->failed()->create(['created_at' => now()->subDays(60)]);

    $deleted = $this->service->cleanOldEmails(30);

    expect($deleted)->toBe(2)
        ->and(InboundEmail::count())->toBe(2);
});
