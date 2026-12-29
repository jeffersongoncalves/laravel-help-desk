<?php

use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use JeffersonGoncalves\HelpDesk\Events\CommentAdded;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailProcessed;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailReceived;
use JeffersonGoncalves\HelpDesk\Events\TicketCreated;
use JeffersonGoncalves\HelpDesk\HelpDeskServiceProvider;
use JeffersonGoncalves\HelpDesk\Listeners\ProcessInboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Services\TicketService;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;
use JeffersonGoncalves\PestPluginDatabaseMigrations\PackageMigrations;

beforeEach(function () {
    $this->listener = app(ProcessInboundEmail::class);
    $this->department = Department::factory()->create(['is_active' => true]);
    $this->user = TestUser::create(['name' => 'Sender', 'email' => 'sender@example.com']);
});

function processEmail(InboundEmail $email): void
{
    app(ProcessInboundEmail::class)->handle(new InboundEmailReceived($email));
}

it('creates a new ticket from an inbound email', function () {
    $email = InboundEmail::factory()->create([
        'from_address' => 'sender@example.com',
        'subject' => 'I need help',
        'text_body' => 'Please assist me.',
    ]);

    processEmail($email);

    expect(Ticket::count())->toBe(1);

    $ticket = Ticket::first();

    expect($ticket->title)->toBe('I need help')
        ->and($ticket->source)->toBe('email')
        ->and($ticket->department_id)->toBe($this->department->id)
        ->and($email->fresh()->status)->toBe('processed')
        ->and($email->fresh()->ticket_id)->toBe($ticket->id);
});

it('adds a reply to an existing ticket matched via in-reply-to', function () {
    $ticket = app(TicketService::class)->create([
        'title' => 'Original ticket',
        'description' => 'Original body',
        'department_id' => $this->department->id,
        'email_message_id' => '<original@example.com>',
    ], $this->user);

    $email = InboundEmail::factory()->create([
        'from_address' => 'sender@example.com',
        'in_reply_to' => '<original@example.com>',
        'subject' => 'Re: Original ticket',
        'text_body' => 'Here is my reply.',
    ]);

    processEmail($email);

    expect(Ticket::count())->toBe(1)
        ->and($ticket->fresh()->comments)->toHaveCount(1)
        ->and($ticket->fresh()->comments->first()->body)->toBe('Here is my reply.')
        ->and($email->fresh()->status)->toBe('processed');
});

it('stores an email body as escaped text, never as markup', function (array $body, string $expected) {
    $ticket = app(TicketService::class)->create([
        'title' => 'Original ticket',
        'description' => 'Original body',
        'department_id' => $this->department->id,
        'email_message_id' => '<original@example.com>',
    ], $this->user);

    $email = InboundEmail::factory()->create([
        'from_address' => 'sender@example.com',
        'in_reply_to' => '<original@example.com>',
        'subject' => 'Re: Original ticket',
        'text_body' => null,
        'html_body' => null,
        ...$body,
    ]);

    processEmail($email);

    expect($ticket->fresh()->comments->first()->body)->toBe($expected);
})->with([
    'plain text' => [
        ['text_body' => "a < b\n<script>alert(1)</script><img src=x onerror=alert(2)>"],
        'a &lt; b<br>'."\n".'&lt;script&gt;alert(1)&lt;/script&gt;&lt;img src=x onerror=alert(2)&gt;',
    ],
    'html only' => [
        ['html_body' => '<p>Hi &lt;script&gt;alert(1)&lt;/script&gt;</p><script>alert(2)</script>'],
        'Hi &lt;script&gt;alert(1)&lt;/script&gt;alert(2)',
    ],
]);

it('escapes the email body of a new ticket', function () {
    $email = InboundEmail::factory()->create([
        'from_address' => 'sender@example.com',
        'subject' => 'I need help',
        'text_body' => '<img src=x onerror=alert(1)>',
    ]);

    processEmail($email);

    expect(Ticket::first()->description)->toBe('&lt;img src=x onerror=alert(1)&gt;');
});

it('marks the email as failed when no user matches the sender', function () {
    $email = InboundEmail::factory()->create([
        'from_address' => 'unknown@example.com',
        'subject' => 'Help',
        'text_body' => 'Body',
    ]);

    processEmail($email);

    expect(Ticket::count())->toBe(0)
        ->and($email->fresh()->status)->toBe('failed');
});

it('skips emails that are not pending', function () {
    $email = InboundEmail::factory()->processed()->create([
        'from_address' => 'sender@example.com',
    ]);

    processEmail($email);

    expect(Ticket::count())->toBe(0);
});

class FailingNotificationListener implements ShouldQueueAfterCommit
{
    public function handle(): void
    {
        throw new RuntimeException('Mail server unavailable');
    }
}

it('keeps the link to a new ticket when its notification fails', function () {
    Exceptions::fake();
    $processed = 0;
    Event::listen(TicketCreated::class, FailingNotificationListener::class);
    Event::listen(InboundEmailProcessed::class, function () use (&$processed) {
        $processed++;
    });

    $email = InboundEmail::factory()->create([
        'from_address' => 'sender@example.com',
        'text_body' => 'Please assist me.',
    ]);

    processEmail($email);

    expect($email->fresh()->status)->toBe('processed')
        ->and($email->fresh()->ticket_id)->toBe(Ticket::sole()->id)
        ->and($processed)->toBe(1);

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Mail server unavailable');
});

it('keeps the link to a reply when its notification fails', function () {
    Exceptions::fake();
    Event::listen(CommentAdded::class, FailingNotificationListener::class);

    $ticket = app(TicketService::class)->create([
        'title' => 'Original ticket',
        'description' => 'Original body',
        'department_id' => $this->department->id,
        'email_message_id' => '<original@example.com>',
    ], $this->user);

    $email = InboundEmail::factory()->create([
        'from_address' => 'sender@example.com',
        'in_reply_to' => '<original@example.com>',
        'text_body' => 'Here is my reply.',
    ]);

    processEmail($email);

    expect($email->fresh()->status)->toBe('processed')
        ->and($email->fresh()->comment_id)->toBe($ticket->comments()->sole()->id);

    Exceptions::assertReported(RuntimeException::class);
});

it('waits for the commit on a separate help desk connection too', function () {
    // The ticket and the link to it must share one transaction: a second one on
    // the default connection would decide when the notification goes out.
    //
    // Laravel's own manager: the one RefreshDatabase installs takes the end of
    // a nested transaction for the commit, on every connection.
    $transactions = new DatabaseTransactionsManager;
    $this->app->instance('db.transactions', $transactions);
    DB::connection()->setTransactionManager($transactions);

    config()->set('database.connections.help_desk_separate', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    config()->set('help-desk.connection', 'help_desk_separate');
    $this->artisan('migrate', [
        '--database' => 'help_desk_separate',
        '--path' => PackageMigrations::stage($this->app, HelpDeskServiceProvider::class),
        '--realpath' => true,
    ])->run();

    Exceptions::fake();
    Department::factory()->create(['is_active' => true]);
    Event::listen(TicketCreated::class, FailingNotificationListener::class);

    $email = InboundEmail::factory()->create([
        'from_address' => 'sender@example.com',
        'text_body' => 'Please assist me.',
    ]);

    processEmail($email);

    expect($email->fresh()->error_message)->toBeNull()
        ->and($email->fresh()->status)->toBe('processed')
        ->and($email->fresh()->ticket_id)->toBe(Ticket::sole()->id);

    Exceptions::assertReported(RuntimeException::class);
});

it('stores no ticket when the inbound email cannot be linked to it', function () {
    $email = InboundEmail::factory()->create([
        'from_address' => 'sender@example.com',
        'text_body' => 'Please assist me.',
    ]);

    InboundEmail::updating(function (InboundEmail $email) {
        if ($email->status === 'processed') {
            throw new RuntimeException('Link failed');
        }
    });

    processEmail($email);

    expect(Ticket::count())->toBe(0)
        ->and($email->fresh()->status)->toBe('failed')
        ->and($email->fresh()->error_message)->toBe('Link failed');
});
