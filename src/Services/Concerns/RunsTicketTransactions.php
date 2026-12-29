<?php

namespace JeffersonGoncalves\HelpDesk\Services\Concerns;

use Closure;
use JeffersonGoncalves\HelpDesk\Models\Ticket;
use Throwable;

trait RunsTicketTransactions
{
    /**
     * Run the callback in a transaction on the ticket's connection. When it is
     * rolled back, the given instance gets back the values it came with:
     * otherwise it would claim changes the database does not have, and saving
     * them again would find nothing to save.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @param  (Closure(): void)|null  $onRollback
     * @return TReturn
     */
    protected function ticketTransaction(Ticket $ticket, Closure $callback, ?Closure $onRollback = null): mixed
    {
        $attributes = $ticket->getAttributes();
        $original = $ticket->getRawOriginal();
        $completed = false;

        try {
            return $ticket->getConnection()->transaction(function () use ($callback, &$completed) {
                $result = $callback();
                $completed = true;

                return $result;
            });
        } catch (Throwable $exception) {
            // Thrown after the callback finished, by a listener that waited for
            // the commit: the rows are stored, so there is nothing to undo.
            if ($completed) {
                throw $exception;
            }

            $ticket->setRawAttributes($original, true)->setRawAttributes($attributes);

            if ($onRollback !== null) {
                $onRollback();
            }

            throw $exception;
        }
    }
}
