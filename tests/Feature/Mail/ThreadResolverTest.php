<?php

use JeffersonGoncalves\HelpDesk\Mail\ThreadResolver;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Notifications\NewCommentNotification;
use JeffersonGoncalves\HelpDesk\Notifications\TicketCreatedNotification;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;
use Symfony\Component\Mime\Email;

/** The Message-ID the notification is really sent with. */
function sentMessageId(object $notification): string
{
    $message = $notification->toMail(new TestUser(['name' => 'Jane', 'email' => 'jane@example.com']));
    $email = new Email;

    foreach ($message->callbacks as $callback) {
        $callback($email);
    }

    return $email->getHeaders()->get('Message-ID')->getBodyAsString();
}

it('matches an answer to a notification with its ticket', function (string $header, Closure $notification) {
    $ticket = Ticket::factory()->create();
    Ticket::factory()->create();

    $found = app(ThreadResolver::class)->resolve([
        $header => sentMessageId($notification($ticket)),
        'subject' => 'Re: '.$ticket->title,
    ]);

    expect($found?->is($ticket))->toBeTrue();
})->with(['in_reply_to', 'references'])->with([
    'new ticket' => [fn (Ticket $ticket) => new TicketCreatedNotification($ticket)],
    'new comment' => [fn (Ticket $ticket) => new NewCommentNotification($ticket, TicketComment::factory()->for($ticket)->create())],
]);

it('matches nothing for a Message-ID of another system', function (string $messageId) {
    Ticket::factory()->create();

    expect(app(ThreadResolver::class)->resolve(['in_reply_to' => $messageId]))->toBeNull();
})->with([
    'an unknown uuid' => ['<0b9c2f5e-6f0a-4c55-9d1f-2f8f6c1f7a10-created@example.com>'],
    'no uuid' => ['<CAF1234-5678@mail.example.com>'],
]);
