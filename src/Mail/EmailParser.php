<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

class EmailParser
{
    public function parse(array $rawData): array
    {
        return [
            'message_id' => $this->extractMessageId($rawData),
            'in_reply_to' => $rawData['in_reply_to'] ?? $rawData['In-Reply-To'] ?? null,
            'references' => $rawData['references'] ?? $rawData['References'] ?? null,
            'auto_submitted' => $rawData['auto_submitted'] ?? $rawData['Auto-Submitted'] ?? null,
            'from_address' => $this->extractFromAddress($rawData),
            'from_name' => $this->extractFromName($rawData),
            'to_addresses' => $this->extractAddresses($rawData, 'to'),
            'cc_addresses' => $this->extractAddresses($rawData, 'cc'),
            'subject' => $rawData['subject'] ?? $rawData['Subject'] ?? null,
            'text_body' => $this->extractTextBody($rawData),
            'html_body' => $rawData['html_body'] ?? $rawData['body-html'] ?? $rawData['html'] ?? null,
            'attachments' => $rawData['attachments'] ?? [],
        ];
    }

    protected function extractMessageId(array $data): string
    {
        return $data['message_id']
            ?? $data['Message-Id']
            ?? $data['Message-ID']
            ?? '<'.uniqid('helpdesk-', true).'@generated>';
    }

    protected function extractFromAddress(array $data): ?string
    {
        if (isset($data['from_address'])) {
            return $data['from_address'];
        }

        if (isset($data['from']) && is_string($data['from'])) {
            return $this->parseEmailFromString($data['from']);
        }

        if (isset($data['From'])) {
            return $this->parseEmailFromString($data['From']);
        }

        if (isset($data['sender'])) {
            return $this->parseEmailFromString($data['sender']);
        }

        return null;
    }

    protected function extractFromName(array $data): ?string
    {
        if (isset($data['from_name'])) {
            return $data['from_name'];
        }

        $from = $data['from'] ?? $data['From'] ?? null;

        if ($from && is_string($from)) {
            return $this->parseNameFromString($from);
        }

        return null;
    }

    protected function extractAddresses(array $data, string $field): array
    {
        $key = $field.'_addresses';
        if (isset($data[$key]) && is_array($data[$key])) {
            return $data[$key];
        }

        $value = $data[$field] ?? $data[ucfirst($field)] ?? null;

        if (is_string($value)) {
            return array_map('trim', explode(',', $value));
        }

        if (is_array($value)) {
            return $value;
        }

        return [];
    }

    protected function extractTextBody(array $data): ?string
    {
        $body = $data['text_body']
            ?? $data['body-plain']
            ?? $data['text']
            ?? $data['body']
            ?? null;

        if ($body) {
            return $this->cleanTextBody($body);
        }

        return null;
    }

    /**
     * Remove the earlier message a mail client quotes below a reply. Text the
     * sender wrote below or between quoted lines is kept, with the quote.
     */
    public function cleanTextBody(string $body): string
    {
        $lines = explode("\n", $body);

        foreach ($lines as $i => $line) {
            // Some clients do not mark the earlier message with ">", although
            // it can contain a marked quote of its own further down
            $unmarkedQuote = $this->isEnglishAttribution($line)
                && $this->isAttribution($line)
                && ! preg_match('/^\s*>/', implode("\n", array_slice($lines, $i + 1)));

            if ($unmarkedQuote || preg_match('/^---+\s*Original Message/i', trim($line))) {
                $lines = array_slice($lines, 0, $i);

                break;
            }
        }

        $end = count($lines);

        while ($end > 0 && preg_match('/^\s*(>|$)/', $lines[$end - 1])) {
            $end--;
        }

        // Without a quote at the end there is no attribution to remove
        if (! preg_grep('/^\s*>/', array_slice($lines, $end))) {
            return trim(implode("\n", $lines));
        }

        // Mail clients wrap a long "On ... wrote:" over two or three lines
        for ($length = 1; $length <= min(3, $end) && trim($lines[$end - $length]) !== ''; $length++) {
            $parts = array_map('trim', array_slice($lines, $end - $length, $length));
            $attribution = implode(' ', $parts);

            if (($length === 1 && $this->isEnglishAttribution($attribution))
                || ($this->isAttribution($attribution) && $this->hasOnlyNameBeforeAddress($attribution) && $this->isWrapped($parts))) {
                $end -= $length;

                break;
            }
        }

        return trim(implode("\n", array_slice($lines, 0, $end)));
    }

    /**
     * Whether a line reads like "On Mon, Jan 1, 2024 at 10:00 AM Jane Doe
     * <jane@example.com> wrote:", in any language: a year, a time and an
     * address in angle brackets, closed with a colon.
     */
    protected function isAttribution(string $line): bool
    {
        $line = trim($line);

        return strlen($line) <= 300
            && str_ends_with($line, ':')
            && preg_match('/\b\d{4}\b/', $line)
            && preg_match('/\d[:.]\d{2}/', $line)
            && preg_match('/<\s*[^\s<>@]+@[^\s<>@]+>/', $line);
    }

    /**
     * Whether only a name stands between the time and the address. A lowercase
     * word there, as in "at 10:00 and it never arrived. Support <...>", means
     * the sender wrote it. German, Dutch and Scandinavian clients put their
     * "wrote" in that place. A name in lowercase is not recognised: a leftover
     * attribution line does less harm than a lost sentence.
     */
    protected function hasOnlyNameBeforeAddress(string $line): bool
    {
        return (bool) preg_match('/\d[:.]\d{2},?(\s+(schrieb|schreef|skrev|[ap]\.?m\.?,?|(?!\p{Ll})[^\s<]+))*\s*<\s*[^\s<>@]+@/u', $line);
    }

    /**
     * Whether the lines are one line that a mail client wrapped: each was too
     * long to take the next word. A shorter line above is text of the sender.
     *
     * @param  list<string>  $lines
     */
    protected function isWrapped(array $lines): bool
    {
        for ($i = 1; $i < count($lines); $i++) {
            if (mb_strlen($lines[$i - 1].' '.strtok($lines[$i], ' ')) <= 70) {
                return false;
            }
        }

        return true;
    }

    protected function isEnglishAttribution(string $line): bool
    {
        return (bool) preg_match('/^On .+ wrote:$/i', trim($line));
    }

    protected function parseEmailFromString(string $value): ?string
    {
        if (preg_match('/<([^>]+)>/', $value, $matches)) {
            return $matches[1];
        }

        if (filter_var(trim($value), FILTER_VALIDATE_EMAIL)) {
            return trim($value);
        }

        return null;
    }

    protected function parseNameFromString(string $value): ?string
    {
        if (preg_match('/^(.+?)\s*</', $value, $matches)) {
            return trim($matches[1], ' "\'');
        }

        return null;
    }
}
