<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use JeffersonGoncalves\HelpDesk\Contracts\AttachmentRepository;
use JeffersonGoncalves\HelpDesk\Events\AttachmentAdded;
use JeffersonGoncalves\HelpDesk\Events\AttachmentRemoved;
use JeffersonGoncalves\HelpDesk\Exceptions\TicketNotFoundException;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketAttachment;
use JeffersonGoncalves\HelpDesk\Models\TicketComment;
use JeffersonGoncalves\HelpDesk\Support\StoredFiles;
use RuntimeException;

class AttachmentService implements AttachmentRepository
{
    public function store(Ticket $ticket, UploadedFile $file, Model $uploadedBy, ?TicketComment $comment = null): TicketAttachment
    {
        $disk = config('help-desk.ticket.attachment_disk', 'local');
        $path = config('help-desk.ticket.attachment_path', 'help-desk/attachments');

        $attributes = [
            'comment_id' => $comment?->id,
            'uploaded_by_type' => $uploadedBy->getMorphClass(),
            'uploaded_by_id' => $uploadedBy->getKey(),
            'file_name' => $file->getClientOriginalName(),
            'disk' => $disk,
            'mime_type' => $file->getMimeType(),
            'file_size' => $file->getSize(),
            'metadata' => ['uploader' => TicketAttachment::snapshotOf($uploadedBy)],
        ];

        return $this->record($ticket, $attributes, fn () => $file->store($path.'/'.$ticket->uuid, $disk));
    }

    public function storeFromPath(Ticket $ticket, string $filePath, string $fileName, string $mimeType, int $fileSize, Model $uploadedBy, ?TicketComment $comment = null): TicketAttachment
    {
        $disk = config('help-desk.ticket.attachment_disk', 'local');
        $storagePath = config('help-desk.ticket.attachment_path', 'help-desk/attachments');

        // A generated name, as in store(): the source's basename can repeat
        // (tempnam() on Windows has ~65k names), overwriting an earlier file.
        $extension = pathinfo($filePath, PATHINFO_EXTENSION);
        $destination = $storagePath.'/'.$ticket->uuid.'/'.Str::random(40).($extension === '' ? '' : '.'.$extension);
        $attributes = [
            'comment_id' => $comment?->id,
            'uploaded_by_type' => $uploadedBy->getMorphClass(),
            'uploaded_by_id' => $uploadedBy->getKey(),
            'file_name' => $fileName,
            'disk' => $disk,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'metadata' => ['uploader' => TicketAttachment::snapshotOf($uploadedBy)],
        ];

        return $this->record($ticket, $attributes, function () use ($disk, $destination, $filePath) {
            return Storage::disk($disk)->put($destination, file_get_contents($filePath)) ? $destination : false;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  Closure(): (string|false)  $store  Stores the file and returns its path.
     */
    protected function record(Ticket $ticket, array $attributes, Closure $store): TicketAttachment
    {
        // The file is stored inside the transaction, so that one that cannot
        // begin leaves nothing behind.
        return $ticket->runInTransaction(function () use ($ticket, $attributes, $store) {
            $path = $store();

            if ($path === false) {
                throw new RuntimeException("Could not store the attachment [{$attributes['file_name']}] on disk [{$attributes['disk']}].");
            }

            StoredFiles::add($attributes['disk'], $path);
            $attributes['file_path'] = $path;

            $attachment = $ticket->attachments()->create($attributes);

            event(new AttachmentAdded($ticket, $attachment));

            return $attachment;
        });
    }

    public function contents(TicketAttachment $attachment, string $ticketUuid): string
    {
        // The API checks this server-side before serving the bytes. Here the
        // caller is the only thing between a mismatched pair and a file from
        // another ticket, so it is checked rather than assumed.
        if ($attachment->ticket->uuid !== $ticketUuid) {
            throw TicketNotFoundException::withUuid($ticketUuid);
        }

        return Storage::disk($attachment->disk)->get($attachment->file_path) ?? '';
    }

    public function delete(TicketAttachment $attachment, ?Model $removedBy = null): bool
    {
        Storage::disk($attachment->disk)->delete($attachment->file_path);

        /** @var Ticket $ticket */
        $ticket = $attachment->ticket;

        event(new AttachmentRemoved($ticket, $attachment, $removedBy));

        return $attachment->delete();
    }

    public function isAllowedExtension(string $extension): bool
    {
        $allowed = config('help-desk.ticket.allowed_extensions', []);

        return in_array(strtolower($extension), $allowed);
    }

    public function isWithinSizeLimit(int $sizeInKb): bool
    {
        $maxSize = config('help-desk.ticket.max_file_size', 10240);

        return $sizeInKb <= $maxSize;
    }
}
