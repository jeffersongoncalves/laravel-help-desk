<?php

namespace JeffersonGoncalves\HelpDesk\Mail\Drivers;

use JeffersonGoncalves\HelpDesk\Contracts\EmailDriver;
use JeffersonGoncalves\HelpDesk\Models\EmailChannel;

class MailgunDriver implements EmailDriver
{
    public function poll(EmailChannel $channel): array
    {
        // Mailgun uses webhooks, not polling
        return [];
    }

    public function getDriverName(): string
    {
        return 'mailgun';
    }

    public function testConnection(EmailChannel $channel): array
    {
        return ['success' => true, 'message' => 'Webhook-based driver — nothing to test until a webhook is received.'];
    }

    public function parseWebhookPayload(array $payload): array
    {
        return [
            'message_id' => $payload['Message-Id'] ?? $payload['message-id'] ?? null,
            'in_reply_to' => $payload['In-Reply-To'] ?? null,
            'references' => $payload['References'] ?? null,
            'auto_submitted' => $payload['Auto-Submitted'] ?? $this->extractHeader($payload, 'Auto-Submitted'),
            'from' => $payload['from'] ?? $payload['sender'] ?? null,
            'to_addresses' => isset($payload['recipient']) ? [$payload['recipient']] : [],
            'cc_addresses' => [],
            'subject' => $payload['subject'] ?? $payload['Subject'] ?? null,
            'text_body' => $payload['body-plain'] ?? null,
            'html_body' => $payload['body-html'] ?? null,
            'raw_payload' => $payload,
        ];
    }

    /**
     * Mailgun posts every header as a list of name and value pairs: a JSON
     * string in a form post, an array in a JSON post.
     */
    protected function extractHeader(array $payload, string $name): ?string
    {
        $headers = $payload['message-headers'] ?? [];

        if (is_string($headers)) {
            $headers = json_decode($headers, true);
        }

        foreach (is_array($headers) ? $headers : [] as $header) {
            if (is_string($header[0] ?? null) && is_string($header[1] ?? null) && strcasecmp($header[0], $name) === 0) {
                return $header[1];
            }
        }

        return null;
    }
}
