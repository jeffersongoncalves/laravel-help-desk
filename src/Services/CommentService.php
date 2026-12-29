<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use JeffersonGoncalves\HelpDesk\Contracts\CommentRepository;
use JeffersonGoncalves\HelpDesk\Enums\CommentType;
use JeffersonGoncalves\HelpDesk\Events\CommentAdded;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketAttachment;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Services\Concerns\RunsTicketTransactions;

class CommentService implements CommentRepository
{
    use RunsTicketTransactions;

    public function __construct(
        protected AttachmentService $attachmentService,
    ) {}

    public function addReply(Ticket $ticket, Model $author, string $body, array $options = []): TicketComment
    {
        return $this->addComment($ticket, $author, $body, CommentType::Reply, $options);
    }

    public function addNote(Ticket $ticket, Model $author, string $body, array $options = []): TicketComment
    {
        return $this->addComment($ticket, $author, $body, CommentType::Note, array_merge($options, ['is_internal' => true]));
    }

    public function addSystemComment(Ticket $ticket, string $body, array $options = []): TicketComment
    {
        return $ticket->getConnection()->transaction(function () use ($ticket, $body, $options) {
            $comment = $this->createComment($ticket, [
                'author_type' => null,
                'author_id' => null,
                'body' => $body,
                'type' => CommentType::System,
                'is_internal' => $options['is_internal'] ?? false,
                'email_message_id' => $options['email_message_id'] ?? null,
                'metadata' => $options['metadata'] ?? null,
            ]);

            return $comment;
        });
    }

    public function addComment(Ticket $ticket, Model $author, string $body, CommentType $type, array $options = []): TicketComment
    {
        /** @var list<TicketAttachment> $attachments */
        $attachments = [];

        return $this->ticketTransaction($ticket, function () use ($ticket, $author, $body, $type, $options, &$attachments) {
            $comment = $this->createComment($ticket, [
                'author_type' => $author->getMorphClass(),
                'author_id' => $author->getKey(),
                'body' => $body,
                'type' => $type,
                'is_internal' => $options['is_internal'] ?? false,
                'email_message_id' => $options['email_message_id'] ?? null,
                'metadata' => array_merge($options['metadata'] ?? [], [
                    'author' => TicketComment::snapshotOf($author),
                ]),
            ]);

            foreach ($options['attachments'] ?? [] as $file) {
                $attachments[] = $this->attachmentService->store($ticket, $file, $author, $comment);
            }

            $ticket->update(['last_replied_at' => now()]);

            event(new CommentAdded($ticket, $comment));

            return $comment->setRelation('attachments', $comment->attachments()->getRelated()->newCollection($attachments));
        }, function () use (&$attachments) {
            foreach ($attachments as $attachment) {
                rescue(fn () => Storage::disk($attachment->disk)->delete($attachment->file_path));
            }
        });
    }

    /**
     * On the ticket's connection, where the transaction is: a relation takes
     * the configured one, also for a ticket that was given another.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function createComment(Ticket $ticket, array $attributes): TicketComment
    {
        $comment = $ticket->comments()->make($attributes);
        $comment->setConnection($ticket->getConnectionName())->save();

        return $comment;
    }

    public function delete(TicketComment $comment): bool
    {
        return $comment->delete();
    }
}
