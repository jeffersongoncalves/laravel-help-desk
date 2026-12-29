<?php

namespace JeffersonGoncalves\HelpDesk\Concerns;

use Illuminate\Notifications\Messages\MailMessage;

trait MarksMailAsAutomated
{
    /**
     * Tell the receiving side that no person wrote this email, so an
     * out-of-office does not answer it (RFC 3834). Exchange reads its own
     * header, which is not set to "All" because that suppresses bounces too.
     */
    protected function markAsAutomated(MailMessage $message): MailMessage
    {
        return $message->withSymfonyMessage(function ($symfonyMessage) {
            $symfonyMessage->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
            $symfonyMessage->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'OOF, AutoReply');
        });
    }
}
