<?php

use JeffersonGoncalves\HelpDesk\Enums\CommentType;
use JeffersonGoncalves\HelpDesk\Enums\TicketStatus;
use JeffersonGoncalves\HelpDesk\Models\Department;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Notifications\NewCommentNotification;
use JeffersonGoncalves\HelpDesk\Services\CommentService;
use JeffersonGoncalves\HelpDesk\Tests\TestUser;

beforeEach(function () {
    $this->requester = TestUser::create(['name' => 'Jane', 'email' => 'jane@example.com']);
    $department = Department::create(['name' => 'Support', 'slug' => 'support', 'is_active' => true]);

    $this->ticket = Ticket::create([
        'department_id' => $department->id,
        'user_type' => $this->requester->getMorphClass(),
        'user_id' => $this->requester->id,
        'title' => 'Printer on fire',
        'description' => 'Help',
        'status' => TicketStatus::Open,
    ]);

    $this->authorLine = fn (TicketComment $comment): array => (new NewCommentNotification($this->ticket, $comment->fresh()))
        ->toMail($this->requester)
        ->introLines;
});

it('names the author of the comment', function () {
    $author = TestUser::create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $comment = app(CommentService::class)->addReply($this->ticket, $author, 'On it');

    expect(($this->authorLine)($comment))
        ->toContain(__('help-desk::notifications.comment_added.author', ['author' => 'Alice']));
});

it('names an author whose account was deleted', function () {
    $author = TestUser::create(['name' => 'Alice', 'email' => 'alice@example.com']);
    $comment = app(CommentService::class)->addReply($this->ticket, $author, 'On it');
    $author->delete();

    expect(($this->authorLine)($comment))
        ->toContain(__('help-desk::notifications.comment_added.author', ['author' => 'Alice']));
});

it('names an author whose model is not installed here', function () {
    $comment = $this->ticket->comments()->create([
        'author_type' => 'App\Models\OtherApplicationUser',
        'author_id' => 1,
        'body' => 'Hello from the other application',
        'type' => CommentType::Reply,
        'metadata' => ['author' => ['name' => 'Bob']],
    ]);

    expect(($this->authorLine)($comment))
        ->toContain(__('help-desk::notifications.comment_added.author', ['author' => 'Bob']));
});

it('falls back to System for a comment without an author', function () {
    $comment = app(CommentService::class)->addSystemComment($this->ticket, 'Reopened');

    expect(($this->authorLine)($comment))
        ->toContain(__('help-desk::notifications.comment_added.author', ['author' => 'System']));
});
