<?php

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use JeffersonGoncalves\HelpDesk\Enums\HistoryAction;
use JeffersonGoncalves\HelpDesk\Enums\TicketStatus;
use JeffersonGoncalves\HelpDesk\Events\AttachmentAdded;
use JeffersonGoncalves\HelpDesk\Events\CommentAdded;
use JeffersonGoncalves\HelpDesk\Events\TicketCreated;
use JeffersonGoncalves\HelpDesk\Events\TicketUpdated;
use JeffersonGoncalves\HelpDesk\HelpDeskServiceProvider;
use JeffersonGoncalves\HelpDesk\Listeners\LogTicketHistory;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketAttachment;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Models\TicketHistory;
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
    DB::connection('help_desk_separate')->setPdo(new class('sqlite::memory:') extends PDO
    {
        public bool $failOnCommit = false;

        public function commit(): bool
        {
            if ($this->failOnCommit) {
                parent::rollBack();

                throw new PDOException('Commit failed');
            }

            return parent::commit();
        }
    });
    $this->artisan('migrate', [
        '--database' => 'help_desk_separate',
        '--path' => PackageMigrations::stage($this->app, HelpDeskServiceProvider::class),
        '--realpath' => true,
    ])->run();

    $this->user = TestUser::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $department = Department::create(['name' => 'Support', 'slug' => 'support', 'is_active' => true]);

    $this->photo = ['attachments' => [UploadedFile::fake()->createWithContent('photo.txt', 'A photo')]];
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
    $changes = $ticket->getChanges();
    $other = Department::create(['name' => 'Sales', 'slug' => 'sales', 'is_active' => true]);

    Event::listen(TicketUpdated::class, function (TicketUpdated $event) {
        $event->ticket->load('department');

        throw new RuntimeException('Listener failed');
    });

    expect(fn () => app(TicketService::class)->update($ticket, ['status' => TicketStatus::Closed, 'department_id' => $other->id]))
        ->toThrow(RuntimeException::class, 'Listener failed')
        ->and($ticket->status)->toBe(TicketStatus::Open)
        ->and($ticket->closed_at)->toBeNull()
        ->and($ticket->department->name)->toBe('Support')
        ->and($ticket->getChanges())->toBe($changes)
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

    // A read replica that lags behind has the tables, but not the rows.
    $replica = new PDO('sqlite::memory:');
    foreach (DB::connection('help_desk_separate')->select('select sql from sqlite_master where type = ? and name not like ?', ['table', 'sqlite_%']) as $table) {
        $replica->exec($table->sql);
    }
    $ticket->getConnection()->setReadPdo($replica);

    // As a queued notification does on the sync queue.
    Event::listen(CommentAdded::class, fn () => $ticket->getConnection()->afterCommit(
        fn () => throw new RuntimeException('Mail failed')
    ));

    expect(fn () => app(CommentService::class)->addReply($ticket, $this->user, 'See the photo', $this->photo))
        ->toThrow(RuntimeException::class, 'Mail failed');

    $ticket->getConnection()->setReadPdo(null);

    expect(TicketComment::count())->toBe(1)
        ->and(TicketAttachment::count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1)
        ->and($ticket->last_replied_at)->not->toBeNull();
});

it('leaves no file or changed ticket behind when the commit fails', function () {
    Storage::fake('local');
    $ticket = app(TicketService::class)->create($this->data, $this->user);

    $ticket->getConnection()->getPdo()->failOnCommit = true;

    expect(fn () => app(CommentService::class)->addReply($ticket, $this->user, 'See the photo', $this->photo))
        ->toThrow(PDOException::class, 'Commit failed')
        ->and(TicketComment::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([])
        ->and($ticket->last_replied_at)->toBeNull()
        ->and(fn () => app(TicketService::class)->update($ticket, ['title' => 'Printer is fine']))
        ->toThrow(PDOException::class, 'Commit failed')
        ->and($ticket->title)->toBe('Printer on fire');
});

it('keeps unsaved values when the commit fails, so that a retry saves them', function () {
    $ticket = app(TicketService::class)->create($this->data, $this->user)->fresh();
    $ticket->description = 'Not saved yet';

    $ticket->getConnection()->getPdo()->failOnCommit = true;

    expect(fn () => app(TicketService::class)->update($ticket, ['title' => 'Printer is fine']))
        ->toThrow(PDOException::class, 'Commit failed')
        ->and($ticket->getChanges())->toBe([]);

    $ticket->getConnection()->getPdo()->failOnCommit = false;
    app(TicketService::class)->update($ticket, ['title' => 'Printer is fine']);

    expect($ticket->fresh())
        ->title->toBe('Printer is fine')
        ->description->toBe('Not saved yet');
});

it('leaves a new ticket unsaved when the commit fails, so that saving it again inserts it', function () {
    Event::listen(TicketCreated::class, function (TicketCreated $event) {
        $this->ticket = $event->ticket;
    });
    DB::connection('help_desk_separate')->getPdo()->failOnCommit = true;

    expect(fn () => app(TicketService::class)->create($this->data, $this->user))
        ->toThrow(PDOException::class, 'Commit failed')
        ->and($this->ticket->exists)->toBeFalse();

    DB::connection('help_desk_separate')->getPdo()->failOnCommit = false;
    $this->ticket->fill($this->data)->forceFill(['user_type' => $this->user->getMorphClass(), 'user_id' => $this->user->id])->save();

    expect(Ticket::sole()->title)->toBe('Printer on fire');
});

it('leaves no file behind when the transaction cannot begin', function () {
    Storage::fake('local');
    $ticket = app(TicketService::class)->create($this->data, $this->user);

    $ticket->getConnection()->beforeStartingTransaction(fn () => throw new RuntimeException('Database is away'));

    expect(fn () => app(AttachmentService::class)->store($ticket, $this->photo['attachments'][0], $this->user))
        ->toThrow(RuntimeException::class, 'Database is away')
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('keeps the file of a stored attachment when a later change on another connection fails', function () {
    Storage::fake('local');
    $ticket = app(TicketService::class)->create($this->data, $this->user);
    app(AttachmentService::class)->store($ticket, $this->photo['attachments'][0], $this->user);

    failOn(TicketUpdated::class);
    $ticket->setConnection(config('database.default'));

    expect(fn () => app(TicketService::class)->update($ticket, ['title' => 'Printer is fine']))
        ->toThrow(RuntimeException::class, 'Listener failed')
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('leaves no file of a listener behind when a later listener fails', function (string $event, Closure $change) {
    Storage::fake('local');
    $ticket = app(TicketService::class)->create($this->data, $this->user);

    Event::listen($event, fn (object $event) => app(AttachmentService::class)
        ->store(Ticket::findOrFail($event->ticket->id), $this->photo['attachments'][0], $this->user));
    failOn($event);

    expect(fn () => $change->call($this, $ticket))
        ->toThrow(RuntimeException::class, 'Listener failed')
        ->and(TicketAttachment::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'a new ticket' => [TicketCreated::class, fn () => app(TicketService::class)->create($this->data, $this->user)],
    'an update' => [TicketUpdated::class, fn ($ticket) => app(TicketService::class)->update($ticket, ['title' => 'Printer is fine'])],
    'a reply' => [CommentAdded::class, fn ($ticket) => app(CommentService::class)->addReply($ticket, $this->user, 'Any news?')],
]);

it('writes a reply on the connection of the ticket when that is another one', function () {
    Storage::fake('local');
    $ticket = app(TicketService::class)->create($this->data, $this->user);

    // The suite boots with help-desk.register_default_listeners off.
    Event::subscribe(LogTicketHistory::class);
    config()->set('help-desk.connection', config('database.default'));
    $ticket->setConnection('help_desk_separate');

    $comment = app(CommentService::class)->addReply($ticket, $this->user, 'See the photo', $this->photo);
    app(CommentService::class)->addSystemComment($ticket, 'Merged');

    $attachment = $comment->fresh()->attachments->sole();

    expect($comment->attachments)->toHaveCount(1)
        ->and(app(AttachmentService::class)->contents($attachment, $ticket->uuid))->toBe('A photo')
        ->and(TicketComment::count())->toBe(0)
        ->and(TicketAttachment::count())->toBe(0)
        ->and(TicketComment::on('help_desk_separate')->count())->toBe(2)
        ->and(TicketAttachment::on('help_desk_separate')->count())->toBe(1)
        ->and(TicketHistory::count())->toBe(0)
        ->and($ticket->history->pluck('action')->all())->toContain(HistoryAction::CommentAdded, HistoryAction::AttachmentAdded);
});

it('keeps the file of a stored reply when the same upload is sent again and that fails', function () {
    Storage::fake('local');
    $ticket = app(TicketService::class)->create($this->data, $this->user);

    app(CommentService::class)->addReply($ticket, $this->user, 'See the photo', $this->photo);
    failOn(CommentAdded::class);

    expect(fn () => app(CommentService::class)->addReply($ticket, $this->user, 'See the photo', $this->photo))
        ->toThrow(RuntimeException::class, 'Listener failed')
        ->and(TicketAttachment::count())->toBe(1)
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('stores no attachment when the disk refuses the file', function (Closure $store) {
    $ticket = app(TicketService::class)->create($this->data, $this->user);
    Storage::set('local', Mockery::mock(Filesystem::class, ['put' => false, 'putFileAs' => false]));
    Event::fake([AttachmentAdded::class]);

    expect(fn () => $store->call($this, $ticket))
        ->toThrow(RuntimeException::class, 'Could not store the attachment [photo.txt] on disk [local].')
        ->and(TicketAttachment::count())->toBe(0);
    Event::assertNotDispatched(AttachmentAdded::class);
})->with([
    'an upload' => [fn ($ticket) => app(AttachmentService::class)->store($ticket, $this->photo['attachments'][0], $this->user)],
    'a path' => [fn ($ticket) => app(AttachmentService::class)->storeFromPath($ticket, __FILE__, 'photo.txt', 'text/plain', 1, $this->user)],
]);

it('can save again after a failed commit when a relation cannot be loaded', function () {
    $ticket = app(TicketService::class)->create($this->data, $this->user)->fresh();
    $ticket->setRelation('user', $this->user);

    $ticket->getConnection()->getPdo()->failOnCommit = true;
    expect(fn () => $ticket->runInTransaction(fn () => $ticket->update(['title' => 'Printer is fine'])))
        ->toThrow(PDOException::class, 'Commit failed');

    $ticket->getConnection()->getPdo()->failOnCommit = false;
    $ticket->update(['title' => 'Printer is fine']);

    expect($ticket->fresh()->title)->toBe('Printer is fine');
});
