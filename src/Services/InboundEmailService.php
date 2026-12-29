<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Illuminate\Support\Arr;
use JeffersonGoncalves\HelpDesk\Events\InboundEmailReceived;
use JeffersonGoncalves\HelpDesk\Mail\ThreadResolver;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\Ticket;

class InboundEmailService
{
    public function store(array $data): InboundEmail
    {
        $existing = InboundEmail::where('message_id', $data['message_id'])->first();

        if ($existing) {
            return $existing;
        }

        // Not a column: only needed to decide what happens to the email.
        $autoSubmitted = Arr::pull($data, 'auto_submitted');

        if ($this->isAutomaticReply($autoSubmitted, $data['in_reply_to'] ?? null, $data['subject'] ?? null)) {
            $ticket = $this->ticketTheRequesterMayAnswer($autoSubmitted, $data);

            $data = array_merge($data, $ticket ? ['ticket_id' => $ticket->id] : [
                'status' => 'ignored',
                'error_message' => __('help-desk::emails.inbound.auto_reply'),
                'processed_at' => now(),
            ]);
        }

        $inboundEmail = InboundEmail::create($data);

        event(new InboundEmailReceived($inboundEmail));

        return $inboundEmail;
    }

    /**
     * An out-of-office answers the notifications of the help desk. As a comment
     * it would notify the operators, and as a ticket it would be answered again.
     */
    protected function isAutomaticReply(?string $autoSubmitted, ?string $inReplyTo, ?string $subject): bool
    {
        $keyword = $this->autoSubmittedKeyword($autoSubmitted);

        if ($keyword === 'auto-replied') {
            return true;
        }

        // Some mail servers mark an out-of-office like this, but so does a
        // monitoring system whose alerts should become tickets. Only an answer
        // to one of our own notifications is ignored.
        if ($keyword !== 'auto-generated' || blank($inReplyTo)) {
            return false;
        }

        $prefix = preg_quote(config('help-desk.ticket.reference_prefix', 'HD'), '/');

        return preg_match('/'.$prefix.'-\d+/', $subject ?? '') === 1
            // The Message-ID of a notification: the ticket's uuid and a suffix.
            || preg_match('/^<?[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}-/i', trim($inReplyTo)) === 1;
    }

    /**
     * Other help desks send what a person typed as "auto-generated" too, so an
     * answer of the requester is kept as a comment. That notifies the operators
     * but not the requester, so their out-of-office gets nothing to answer. The
     * email is stored with the ticket, so that it never opens another one.
     */
    protected function ticketTheRequesterMayAnswer(?string $autoSubmitted, array $data): ?Ticket
    {
        if ($this->autoSubmittedKeyword($autoSubmitted) !== 'auto-generated') {
            return null;
        }

        $sender = config('help-desk.models.user')::where('email', $data['from_address'] ?? '')->first();

        $ticket = $sender ? app(ThreadResolver::class)->resolve($data) : null;

        return $ticket?->isRequester($sender) ? $ticket : null;
    }

    protected function autoSubmittedKeyword(?string $autoSubmitted): string
    {
        // RFC 3834 allows parameters after the keyword.
        return strtolower(trim(explode(';', $autoSubmitted ?? '')[0]));
    }

    public function markProcessed(InboundEmail $inboundEmail, ?int $ticketId = null, ?int $commentId = null): void
    {
        $inboundEmail->markProcessed($ticketId, $commentId);
    }

    public function markFailed(InboundEmail $inboundEmail, string $errorMessage): void
    {
        $inboundEmail->markFailed($errorMessage);
    }

    public function markIgnored(InboundEmail $inboundEmail): void
    {
        $inboundEmail->markIgnored();
    }

    public function cleanOldEmails(?int $days = null): int
    {
        $days = $days ?? config('help-desk.email.inbound.retention_days', 30);

        return InboundEmail::where('created_at', '<', now()->subDays($days))
            ->whereIn('status', ['processed', 'ignored'])
            ->delete();
    }
}
