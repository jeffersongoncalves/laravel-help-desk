<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use JeffersonGoncalves\HelpDesk\Contracts\TicketRepository;
use JeffersonGoncalves\HelpDesk\Enums\TicketPriority;
use JeffersonGoncalves\HelpDesk\Enums\TicketStatus;
use JeffersonGoncalves\HelpDesk\Events\TicketAssigned;
use JeffersonGoncalves\HelpDesk\Events\TicketClosed;
use JeffersonGoncalves\HelpDesk\Events\TicketCreated;
use JeffersonGoncalves\HelpDesk\Events\TicketDeleted;
use JeffersonGoncalves\HelpDesk\Events\TicketPriorityChanged;
use JeffersonGoncalves\HelpDesk\Events\TicketReopened;
use JeffersonGoncalves\HelpDesk\Events\TicketStatusChanged;
use JeffersonGoncalves\HelpDesk\Events\TicketUpdated;
use JeffersonGoncalves\HelpDesk\Exceptions\InvalidStatusTransitionException;
use JeffersonGoncalves\HelpDesk\Exceptions\TicketNotFoundException;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use JeffersonGoncalves\HelpDesk\Models\TicketWatcher;
use JeffersonGoncalves\HelpDesk\Services\Concerns\RunsTicketTransactions;

class TicketService implements TicketRepository
{
    use RunsTicketTransactions;

    public function create(array $data, Model $user): Ticket
    {
        return (new Ticket)->getConnection()->transaction(function () use ($data, $user) {
            // Not a column: the package has no companies table, so the label
            // travels in metadata the way the requester's name does.
            $companyName = $data['company_name'] ?? null;
            unset($data['company_name']);

            $ticket = new Ticket;
            $ticket->fill($data);
            $ticket->user_type = $user->getMorphClass();
            $ticket->user_id = $user->getKey();

            // Copied, not joined: another application sharing this database
            // cannot load the requester, and a later rename or delete must not
            // rewrite who opened the ticket.
            $ticket->metadata = array_merge($ticket->metadata ?? [], [
                'requester' => Ticket::snapshotOf($user),
            ], filled($companyName) ? ['company' => ['name' => (string) $companyName]] : []);

            if (! isset($data['source'])) {
                $ticket->source = 'web';
            }

            $ticket->save();
            $ticket->load(['department', 'category']);

            event(new TicketCreated($ticket));

            return $ticket;
        });
    }

    public function update(Ticket $ticket, array $data, ?Model $performer = null): Ticket
    {
        return $this->ticketTransaction($ticket, function () use ($ticket, $data, $performer) {
            if (isset($data['status'])) {
                $newStatus = $data['status'] instanceof TicketStatus
                    ? $data['status']
                    : TicketStatus::from($data['status']);

                if ($newStatus !== $ticket->status && ! $ticket->status->canTransitionTo($newStatus)) {
                    throw InvalidStatusTransitionException::make($ticket->status, $newStatus);
                }
            }

            $oldStatus = $ticket->status;
            $oldPriority = $ticket->priority;

            $ticket->fill($data);
            $changes = $ticket->getDirty();
            $ticket->save();

            if (isset($changes['status']) && $oldStatus !== $ticket->status) {
                event(new TicketStatusChanged($ticket, $oldStatus, $ticket->status, $performer));

                if ($ticket->status === TicketStatus::Closed) {
                    $ticket->update(['closed_at' => now()]);
                    event(new TicketClosed($ticket, $performer));
                }

                if ($oldStatus === TicketStatus::Closed && $ticket->status === TicketStatus::Open) {
                    $ticket->update(['closed_at' => null]);
                    event(new TicketReopened($ticket, $performer));
                }
            }

            if (isset($changes['priority']) && $oldPriority !== $ticket->priority) {
                event(new TicketPriorityChanged($ticket, $oldPriority, $ticket->priority, $performer));
            }

            event(new TicketUpdated($ticket, $changes, $performer));

            return $ticket->refresh();
        });
    }

    public function changeStatus(Ticket $ticket, TicketStatus $newStatus, ?Model $performer = null): Ticket
    {
        $oldStatus = $ticket->status;

        if (! $oldStatus->canTransitionTo($newStatus)) {
            throw InvalidStatusTransitionException::make($oldStatus, $newStatus);
        }

        return $this->update($ticket, ['status' => $newStatus], $performer);
    }

    public function assign(Ticket $ticket, Model $operator, ?Model $assignedBy = null): Ticket
    {
        $ticket->assigned_to_type = $operator->getMorphClass();
        $ticket->assigned_to_id = $operator->getKey();
        $ticket->save();

        event(new TicketAssigned($ticket, $operator, $assignedBy));

        return $ticket;
    }

    public function unassign(Ticket $ticket, ?Model $performer = null): Ticket
    {
        $ticket->assigned_to_type = null;
        $ticket->assigned_to_id = null;
        $ticket->save();

        event(new TicketUpdated($ticket, ['assigned_to_id' => null], $performer));

        return $ticket;
    }

    public function close(Ticket $ticket, ?Model $performer = null): Ticket
    {
        return $this->changeStatus($ticket, TicketStatus::Closed, $performer);
    }

    public function reopen(Ticket $ticket, ?Model $performer = null): Ticket
    {
        return $this->changeStatus($ticket, TicketStatus::Open, $performer);
    }

    public function delete(Ticket $ticket, ?Model $performer = null): bool
    {
        event(new TicketDeleted($ticket, $performer));

        return $ticket->delete();
    }

    public function findByUuid(string $uuid): Ticket
    {
        // Postgres's native uuid column rejects a malformed literal with a raw
        // SQL error instead of just finding no rows, so validate the format first.
        $ticket = Str::isUuid($uuid) ? Ticket::where('uuid', $uuid)->first() : null;

        if (! $ticket) {
            throw TicketNotFoundException::withUuid($uuid);
        }

        return $ticket;
    }

    public function findByReference(string $reference): Ticket
    {
        $ticket = Ticket::where('reference_number', $reference)->first();

        if (! $ticket) {
            throw TicketNotFoundException::withReference($reference);
        }

        return $ticket;
    }

    /**
     * @param  array<int, TicketStatus|string>|TicketStatus|string|null  $status
     * @param  array<int, TicketPriority|string>|TicketPriority|string|null  $priority
     * @return LengthAwarePaginator<int, Ticket>
     */
    public function forActor(
        Model $user,
        int $perPage = 25,
        int $page = 1,
        array|TicketStatus|string|null $status = null,
        array|TicketPriority|string|null $priority = null,
        ?string $search = null,
        ?string $sort = null,
        string $direction = 'desc',
    ): LengthAwarePaginator {
        // Both conditions, always. The type alone would match another model
        // class's row with the same key; the key alone would match another
        // user entirely. This mirrors what the API scopes server-side, except
        // here nothing else enforces it.
        //
        // The filters go on after them, so none of them can widen the scope.
        return Ticket::query()
            ->where('user_type', $user->getMorphClass())
            ->where('user_id', $user->getKey())
            ->statusIn($status)
            ->priorityIn($priority)
            ->search($search)
            ->sorted($sort, $direction)
            ->paginate(perPage: $perPage, page: $page);
    }

    public function addWatcher(Ticket $ticket, Model $watcher): void
    {
        $ticket->watchers()->firstOrCreate([
            'watcher_type' => $watcher->getMorphClass(),
            'watcher_id' => $watcher->getKey(),
        ], [
            'metadata' => ['watcher' => TicketWatcher::snapshotOf($watcher)],
        ]);
    }

    public function removeWatcher(Ticket $ticket, Model $watcher): void
    {
        $ticket->watchers()
            ->where('watcher_type', $watcher->getMorphClass())
            ->where('watcher_id', $watcher->getKey())
            ->delete();
    }
}
