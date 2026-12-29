<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use JeffersonGoncalves\HelpDesk\Enums\TicketStatus;
use JeffersonGoncalves\HelpDesk\Events\AttachmentAdded;
use JeffersonGoncalves\HelpDesk\Events\CommentAdded;
use JeffersonGoncalves\HelpDesk\Events\TicketCreated;
use JeffersonGoncalves\HelpDesk\Events\TicketUpdated;
use JeffersonGoncalves\HelpDesk\HelpDeskServiceProvider;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketAttachment;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Services\AttachmentService;
use JeffersonGoncalves\HelpDesk\Services\CommentService;
use JeffersonGoncalves\HelpDesk\Services\TicketService;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;
use JeffersonGoncalves\PestPluginDatabaseMigrations\PackageMigrations;

beforeEach(function () {
    // A database of its own, whatever driver the suite runs on, so that a
    // transaction on the default connection cannot cover it.
    config()->set('database.connections.help_desk_separate', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    config()->set('help-desk.connection', 'help_desk_separate');
    $this->artisan('migrate', [
        '--database' => 'help_desk_separate',
        '--path' => PackageMigrations::stage($this->app, HelpDeskServiceProvider::class),
        '--realpath' => true,
    ])->run();

    $this->user = TestUser::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $department = Department::create(['name' => 'Support', 'slug' => 'support', 'is_active' => true]);

    $this->photo = ['attachments' => [UploadedFile::fake()->create('photo.txt', 1)]];
    $this->data = ['department_id' => $department->id, 'title' => 'Printer on fire', 'description' => 'Help'];
});

afterEach(function () {
    Event::forget(TicketCreated::class);
    Event::forget(TicketUpdated::class);
    Event::forget(CommentAdded::class);
    Event::forget(AttachmentAdded::class);
    Event::forget('eloquent.created: '.TicketComment::class);
});

function failOn(string $event): void
{
    Event::listen($event, fn () => throw new RuntimeException('Listener failed'));
}

it('rolls back a new ticket on the help desk connection', function () {
    failOn(TicketCreated::class);

    expect(fn () => app(TicketService::class)->create($this->data, $this->user))
        ->toThrow(RuntimeException::class, 'Listener failed')
        ->and(Ticket::count())->toBe(0);
});

it('rolls back a ticket update and a reply on the help desk connection', function () {
    $ticket = app(TicketService::class)->create($this->data, $this->user);

    failOn(TicketUpdated::class);
    failOn(CommentAdded::class);

    expect(fn () => app(TicketService::class)->update($ticket, ['title' => 'Printer is fine']))
        ->toThrow(RuntimeException::class, 'Listener failed')
        ->and($ticket->fresh()->title)->toBe('Printer on fire')
        ->and(fn () => app(CommentService::class)->addReply($ticket, $this->user, 'Any news?'))
        ->toThrow(RuntimeException::class, 'Listener failed')
        ->and(TicketComment::count())->toBe(0)
        ->and($ticket->fresh()->last_replied_at)->toBeNull()
        ->and($ticket->last_replied_at)->toBeNull();
});

it('rolls back a system comment on the help desk connection', function () {
    $ticket = app(TicketService::class)->create($this->data, $this->user);

    failOn('eloquent.created: '.TicketComment::class);

    expect(fn () => app(CommentService::class)->addSystemComment($ticket, 'Merged'))
        ->toThrow(RuntimeException::class, 'Listener failed')
        ->and(TicketComment::count())->toBe(0);
});

it('gives the ticket its values back after a rollback, so the same update can be tried again', function () {
    $ticket = app(TicketService::class)->create($this->data, $this->user);
    $ticket->description = 'Not saved yet';

    failOn(TicketUpdated::class);

    expect(fn () => app(TicketService::class)->update($ticket, ['status' => TicketStatus::Closed]))
        ->toThrow(RuntimeException::class, 'Listener failed')
        ->and($ticket->status)->toBe(TicketStatus::Open)
        ->and($ticket->closed_at)->toBeNull()
        ->and(array_keys($ticket->getDirty()))->toBe(['description']);

    Event::forget(TicketUpdated::class);
    app(TicketService::class)->update($ticket, ['status' => TicketStatus::Closed]);

    expect($ticket->fresh())
        ->status->toBe(TicketStatus::Closed)
        ->closed_at->not->toBeNull()
        ->description->toBe('Not saved yet');
});

it('leaves no file behind when a reply is rolled back', function (string $event) {
    Storage::fake('local');
    $ticket = app(TicketService::class)->create($this->data, $this->user);

    failOn($event);

    expect(fn () => app(CommentService::class)->addReply($ticket, $this->user, 'See the photo', $this->photo))
        ->toThrow(RuntimeException::class, 'Listener failed')
        ->and(TicketAttachment::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([AttachmentAdded::class, CommentAdded::class]);

it('leaves no file behind when an attachment from a path is rolled back', function () {
    Storage::fake('local');
    $ticket = app(TicketService::class)->create($this->data, $this->user);

    failOn(AttachmentAdded::class);

    expect(fn () => app(AttachmentService::class)->storeFromPath($ticket, __FILE__, 'photo.txt', 'text/plain', 1, $this->user))
        ->toThrow(RuntimeException::class, 'Listener failed')
        ->and(TicketAttachment::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('keeps the reply and its file when a listener fails after the commit', function () {
    Storage::fake('local');
    $ticket = app(TicketService::class)->create($this->data, $this->user);

    // As a queued notification does on the sync queue.
    Event::listen(CommentAdded::class, fn () => $ticket->getConnection()->afterCommit(
        fn () => throw new RuntimeException('Mail failed')
    ));

    expect(fn () => app(CommentService::class)->addReply($ticket, $this->user, 'See the photo', $this->photo))
        ->toThrow(RuntimeException::class, 'Mail failed')
        ->and(TicketComment::count())->toBe(1)
        ->and(TicketAttachment::count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1)
        ->and($ticket->last_replied_at)->not->toBeNull();
});

it('writes a reply on the connection of the ticket when that is another one', function () {
    Storage::fake('local');
    $ticket = app(TicketService::class)->create($this->data, $this->user);

    config()->set('help-desk.connection', config('database.default'));
    $ticket->setConnection('help_desk_separate');

    $comment = app(CommentService::class)->addReply($ticket, $this->user, 'See the photo', $this->photo);
    app(CommentService::class)->addSystemComment($ticket, 'Merged');

    expect($comment->attachments)->toHaveCount(1)
        ->and(TicketComment::count())->toBe(0)
        ->and(TicketAttachment::count())->toBe(0)
        ->and(TicketComment::on('help_desk_separate')->count())->toBe(2)
        ->and(TicketAttachment::on('help_desk_separate')->count())->toBe(1);
});
