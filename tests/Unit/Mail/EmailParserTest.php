<?php

use JeffersonGoncalves\HelpDesk\Mail\EmailParser;

beforeEach(function () {
    $this->parser = new EmailParser;
});

it('extracts basic fields from email data', function () {
    $result = $this->parser->parse([
        'message_id' => '<test@example.com>',
        'from' => 'John Doe <john@example.com>',
        'to' => 'support@example.com',
        'subject' => 'Test Subject',
        'text_body' => 'Hello, I need help.',
    ]);

    expect($result['message_id'])->toBe('<test@example.com>')
        ->and($result['from_address'])->toBe('john@example.com')
        ->and($result['from_name'])->toBe('John Doe')
        ->and($result['to_addresses'])->toBe(['support@example.com'])
        ->and($result['subject'])->toBe('Test Subject')
        ->and($result['text_body'])->toBe('Hello, I need help.');
});

it('handles plain email address without name', function () {
    $result = $this->parser->parse([
        'from' => 'john@example.com',
        'to' => 'support@example.com',
    ]);

    expect($result['from_address'])->toBe('john@example.com')
        ->and($result['from_name'])->toBeNull();
});

it('handles multiple to addresses', function () {
    $result = $this->parser->parse([
        'from' => 'john@example.com',
        'to' => 'support@example.com, admin@example.com',
    ]);

    expect($result['to_addresses'])
        ->toHaveCount(2)
        ->sequence(
            fn ($item) => $item->toBe('support@example.com'),
            fn ($item) => $item->toBe('admin@example.com'),
        );
});

it('removes quoted reply from text body', function () {
    $body = "Thanks for the help.\n\nOn Mon, Jan 1, 2024 John Doe wrote:\n> Previous message";

    expect($this->parser->cleanTextBody($body))->toBe('Thanks for the help.');
});

it('removes the attribution line of a quoted reply', function (string $attribution) {
    expect($this->parser->cleanTextBody("Thanks, that works.\r\n\r\n{$attribution}\r\n\r\n> Did you try again?\r\n>\r\n> Support\r\n"))
        ->toBe('Thanks, that works.');
})->with([
    'one line' => 'On Mon, Jan 1, 2024 at 10:00 AM Support <support@example.com> wrote:',
    'without an address' => 'On 1/1/24 10:00, Support wrote:',
    'wrapped' => "On Mon, Jan 1, 2024 at 10:00\u{202F}AM Example Company Support Desk <\r\nsupport@example.com> wrote:",
    'wrapped before the address' => "On Mon, Jan 1, 2024 at 10:00 AM Example Company Support Desk\r\n<support@example.com> wrote:",
    'wrapped inside the name' => "On Monday, January 1, 2024 at 10:00 AM Example Company Customer Support\r\nDesk <support@example.com> wrote:",
    'wrapped at a narrow width' => "On Monday, March 4, 2024 at 9:15 AM Jane van der Berg\r\n<jane@example.com> wrote:",
    'wrapped over three lines' => "On Monday, March 4, 2024 at 9:15 AM Example\r\nCompany Support Desk <\r\nsupport@example.com> wrote:",
    'Portuguese' => 'Em seg., 1 de jan. de 2024 às 10:00, Suporte <support@example.com> escreveu:',
    'French' => "Le lun. 1 janv. 2024 à 10:00, Support <support@example.com> a écrit\u{00A0}:",
    'German, wrapped' => "Am Mo., 1. Jan. 2024 um 10:00 Uhr schrieb Example Company Support <\r\nsupport@example.com>:",
    'Dutch' => 'Op ma 1 jan 2024 om 10:00 schreef Support <support@example.com>:',
    'Spanish' => 'El lun, 1 ene 2024 a las 10:00, Support (<support@example.com>) escribió:',
    'Italian' => 'Il giorno lun 1 gen 2024 alle ore 10:00 Support <support@example.com> ha scritto:',
    'Swedish' => 'Den mån 1 jan. 2024 kl 10:00 skrev Support <support@example.com>:',
]);

it('removes an earlier message that is not marked as a quote', function (string $quote) {
    expect($this->parser->cleanTextBody("Thanks, that works.\n\n{$quote}"))->toBe('Thanks, that works.');
})->with([
    'attribution' => "On Monday, January 1, 2024 at 10:00:00 AM GMT+1, Support <support@example.com> wrote:\n\nDid you try again?",
    'separator' => "-----Original Message-----\nFrom: Support <support@example.com>\nSent: Monday, January 1, 2024 10:00 AM\n\nDid you try again?",
    'attribution, with a marked quote at the end' => "On Monday, January 1, 2024 at 10:00:00 AM GMT+1, Support <support@example.com> wrote:\n\nDid you try again?\n\n> It fails.",
    'attribution, with a marked quote in the middle' => "On Monday, January 1, 2024 at 10:00:00 AM GMT+1, Support <support@example.com> wrote:\n\nDid you try again?\n\n> It fails.\n\nSupport team",
]);

it('keeps everything the sender wrote', function (string $body) {
    expect($this->parser->cleanTextBody($body))->toBe($body);
})->with([
    'answer below the quote' => "On Mon, Jan 1, 2024 at 10:00 AM Support <support@example.com> wrote:\n> Did you try again?\n\nYes, it still fails.",
    'answers between the quoted lines' => "See below.\n\n> Which version?\n1.16\n\n> Which browser?\nFirefox",
    'answer below a quote without marks' => "Am Mo., 1. Jan. 2024 um 10:00 Uhr schrieb Support <support@example.com>:\nHaben Sie es noch einmal versucht?\n\nJa, es geht immer noch nicht.",
    'a pasted log line' => "The log says:\n2024-05-01 10:22:11 delivery to <jane@example.com> failed:\n550 User unknown\n\nCan you fix this before Friday?",
    'a sentence that looks like an attribution' => 'On Monday your colleague wrote: send us the invoice. Here it is.',
]);

it('keeps a line above a quote that only has the parts of an attribution', function () {
    $line = 'Delivery failed on 2024-05-01 at 10:22 for <jane@example.com>:';

    expect($this->parser->cleanTextBody("{$line}\n> 550 User unknown"))->toBe($line);
});

it('keeps a line of the sender directly above an attribution', function (string $line, string $attribution) {
    expect($this->parser->cleanTextBody("{$line}\n{$attribution}\n> When did you order?"))->toStartWith($line);
})->with([
    'long, ending with the time' => ['I ordered this product from your shop on Monday 12 March 2024 at 10:00 AM', 'Support <support@example.com> wrote:'],
    'long' => ['I ordered this product on 12 March 2024 at 10:00 and it has never arrived.', 'Support <support@example.com> wrote:'],
    'long, starting like an attribution' => ['On 12 March 2024 at 10:00 I ordered this product and it has never arrived', 'Support <support@example.com> wrote:'],
    'only a date and a time' => ['On 12 March 2024 at 10:00 AM', 'Support <support@example.com> wrote:'],
    'invalid UTF-8' => ["I ordered this caf\xE9 table on 12 March 2024 at 10:00 and it has never arrived.", 'Support <support@example.com> wrote:'],
    'English' => ['On 12 March 2024 at 10:00 I ordered it.', 'Support <support@example.com> wrote:'],
    'German' => ['Bestellt am 12.03.2024 um 10:00', 'Support <support@example.com> schrieb:'],
    'without a name' => ['Ordered 12.03.2024 at 10:00', '<support@example.com> wrote:'],
]);

it('generates message id when missing', function () {
    $result = $this->parser->parse([
        'from' => 'john@example.com',
        'to' => 'support@example.com',
    ]);

    expect($result['message_id'])
        ->toStartWith('<helpdesk-')
        ->toEndWith('@generated>');
});

it('handles in_reply_to and references headers', function () {
    $result = $this->parser->parse([
        'from' => 'john@example.com',
        'to' => 'support@example.com',
        'in_reply_to' => '<original@example.com>',
        'references' => '<ref1@example.com> <ref2@example.com>',
    ]);

    expect($result['in_reply_to'])->toBe('<original@example.com>')
        ->and($result['references'])->toBe('<ref1@example.com> <ref2@example.com>');
});
