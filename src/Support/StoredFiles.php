<?php

namespace JeffersonGoncalves\HelpDesk\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Storage;
use JeffersonGoncalves\HelpDesk\Models\TicketAttachment;

/**
 * The files stored for attachments while a transaction is open: a rollback
 * takes the rows away, but not the files.
 *
 * Kept per transaction and not per ticket, because a listener can store a
 * file through another instance of the same ticket.
 *
 * @internal
 */
final class StoredFiles
{
    /** @var list<self> */
    private static array $open = [];

    /** @var list<array{0: string, 1: string}> */
    private array $files = [];

    private function __construct(private readonly Connection $connection) {}

    public static function open(Connection $connection): self
    {
        return self::$open[] = new self($connection);
    }

    /** Remember a file for the innermost open transaction. */
    public static function add(string $disk, string $path): void
    {
        $current = end(self::$open);

        if ($current !== false) {
            $current->files[] = [$disk, $path];
        }
    }

    /**
     * Keep the files. A surrounding transaction on the same connection takes
     * them over, because it can still roll the rows back.
     */
    public function keep(): void
    {
        $this->close();

        foreach (array_reverse(self::$open) as $outer) {
            if ($outer->connection === $this->connection) {
                array_push($outer->files, ...$this->files);

                return;
            }
        }
    }

    /**
     * Delete the files without an attachment, and keep the others. Always
     * asked of the database: after a deadlock Laravel may leave the rows of a
     * nested transaction, and one upload stored twice has one path.
     */
    public function deleteOrphans(): void
    {
        $this->close();

        $this->files = array_values(array_filter($this->files, fn (array $file) => ! rescue(function () use ($file) {
            [$disk, $path] = $file;

            // Not from a read replica: one that lags does not have the row yet.
            $orphaned = TicketAttachment::on($this->connection->getName())->useWritePdo()
                ->where('disk', $disk)
                ->where('file_path', $path)
                ->doesntExist();

            return $orphaned && Storage::disk($disk)->delete($path);
        }, false)));

        $this->keep();
    }

    private function close(): void
    {
        self::$open = array_values(array_filter(self::$open, fn (self $files) => $files !== $this));
    }
}
