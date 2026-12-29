<?php

use Illuminate\Support\Facades\Event;
use JeffersonGoncalves\HelpDesk\Events\CommentAdded;
use JeffersonGoncalves\HelpDesk\Events\TicketCreated;
use JeffersonGoncalves\HelpDesk\Events\TicketUpdated;
use JeffersonGoncalves\HelpDesk\HelpDeskServiceProvider;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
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

    $this->data = ['department_id' => $department->id, 'title' => 'Printer on fire', 'description' => 'Help'];
});

afterEach(function () {
    Event::forget(TicketCreated::class);
    Event::forget(TicketUpdated::class);
    Event::forget(CommentAdded::class);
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
        ->and(TicketComment::count())->toBe(0);
});
