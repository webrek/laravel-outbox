<?php

namespace Webrek\Outbox;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use Webrek\Outbox\Contracts\Publisher;
use Webrek\Outbox\Events\OutboxMessageDiscarded;
use Webrek\Outbox\Events\OutboxMessageFailed;
use Webrek\Outbox\Events\OutboxMessagePublished;
use Webrek\Outbox\Models\OutboxMessage;
use Webrek\Outbox\Support\Backoff;

class OutboxRelay
{
    public function __construct(
        private readonly Publisher $publisher,
        private readonly Dispatcher $events,
        private readonly int $maxAttempts,
        private readonly int $claimTimeout,
        private readonly Backoff $backoff,
    ) {}

    /**
     * Claim and deliver a batch of ready messages. Returns the number processed.
     */
    public function drain(int $limit): int
    {
        $messages = $this->claim($limit);
        $processed = 0;

        foreach ($messages as $message) {
            if ($this->process($message)) {
                $processed++;
            }
        }

        return $processed;
    }

    /**
     * Atomically reserve up to $limit ready messages. An expired claim may be
     * reclaimed, so each completion must still prove ownership with its token.
     *
     * @return Collection<int, OutboxMessage>
     */
    private function claim(int $limit): Collection
    {
        $connection = (new OutboxMessage)->getConnection();

        return $connection->transaction(function () use ($limit): Collection {
            /** @var Collection<int, OutboxMessage> $ready */
            $ready = OutboxMessage::query()
                ->ready($this->maxAttempts, $this->claimTimeout)
                ->orderBy('available_at')
                ->orderBy('created_at')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            foreach ($ready as $message) {
                $saved = $message->forceFill([
                    'status' => MessageStatus::Processing,
                    'claim_token' => (string) Str::uuid(),
                    'updated_at' => Carbon::now(),
                ])->save();

                if (! $saved) {
                    throw new RuntimeException('The outbox model cancelled the claim save.');
                }
            }

            return $ready;
        });
    }

    private function process(OutboxMessage $message): bool
    {
        // A later row in a slow batch may already belong to another worker.
        // Renew only while we still own the claim, immediately before publishing.
        $renewal = ['claim_token' => (string) Str::uuid(), 'updated_at' => Carbon::now()];

        // Rotate the token so MySQL reports a changed row even when its timestamp
        // has second precision and the claim was created in the same second.
        if ($this->owned($message)->update($renewal) !== 1) {
            return false;
        }

        $message->forceFill($renewal)->syncOriginal();

        // Publishers may refresh or mutate their model. Keep claim identity,
        // connection, token and attempt count in a private snapshot they cannot
        // change, so refreshing never adopts another worker's claim.
        $claim = clone $message;
        $claim->setConnection($message->getConnection()->getName());
        $claim->setTable($message->getTable());

        try {
            $this->publisher->publish($message);
        } catch (Throwable $exception) {
            $this->reschedule($claim, $exception);

            return true;
        }

        if ($this->finish($claim, [
            'status' => MessageStatus::Published,
            'dispatched_at' => Carbon::now(),
            'last_error' => null,
        ])) {
            // A listener error must not turn a successful publication into a retry.
            $this->events->dispatch(new OutboxMessagePublished($claim));
        }

        return true;
    }

    private function reschedule(OutboxMessage $message, Throwable $exception): void
    {
        $attempts = $message->attempts + 1;

        if ($attempts >= $this->maxAttempts) {
            $saved = $this->finish($message, [
                'status' => MessageStatus::Failed,
                'attempts' => $attempts,
                'failed_at' => Carbon::now(),
                'last_error' => $this->errorMessage($exception),
            ]);

            if ($saved) {
                $this->events->dispatch(new OutboxMessageDiscarded($message, $exception));
            }

            return;
        }

        $saved = $this->finish($message, [
            'status' => MessageStatus::Pending,
            'attempts' => $attempts,
            'available_at' => Carbon::now()->addSeconds($this->backoff->secondsFor($attempts)),
            'last_error' => $this->errorMessage($exception),
        ]);

        if ($saved) {
            $this->events->dispatch(new OutboxMessageFailed($message, $exception));
        }
    }

    /** @return Builder<OutboxMessage> */
    private function owned(OutboxMessage $message): Builder
    {
        return $message->newQuery()->whereKey($message->getKey())
            ->where('status', MessageStatus::Processing)
            ->where('claim_token', $message->claim_token);
    }

    /** @param array<string, mixed> $attributes */
    private function finish(OutboxMessage $message, array $attributes): bool
    {
        $attributes['claim_token'] = null;
        $attributes['updated_at'] = Carbon::now();

        if ($this->owned($message)->update($attributes) !== 1) {
            return false;
        }

        $message->forceFill($attributes)->syncOriginal();

        return true;
    }

    private function errorMessage(Throwable $exception): string
    {
        return Str::limit($exception->getMessage(), 1000, '');
    }
}
