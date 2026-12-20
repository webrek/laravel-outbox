# Laravel Outbox

[![Latest Version on Packagist](https://img.shields.io/packagist/v/webrek/laravel-outbox.svg?style=flat-square)](https://packagist.org/packages/webrek/laravel-outbox)
[![Total Downloads](https://img.shields.io/packagist/dt/webrek/laravel-outbox.svg?style=flat-square)](https://packagist.org/packages/webrek/laravel-outbox)
[![Tests](https://img.shields.io/github/actions/workflow/status/webrek/laravel-outbox/tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/webrek/laravel-outbox/actions/workflows/tests.yml)
[![PHP Version](https://img.shields.io/packagist/php-v/webrek/laravel-outbox.svg?style=flat-square)](https://php.net)
[![License](https://img.shields.io/packagist/l/webrek/laravel-outbox.svg?style=flat-square)](LICENSE)

A *transactional outbox* for Laravel. Write a message **inside the same database
transaction** as your business write, and a *relay* delivers it afterwards with
retries and *backoff*. The write and the message commit together —either both
land or neither does— so you never publish an event for a change that was rolled
back, nor lose an event for a change that was committed.

Delivery is *at least once*. Consumers must deduplicate by the stable message ID
and make their effects idempotent. Ownership tokens protect the outbox row from
stale workers; they cannot undo an external delivery that finished after a lease
expired or prevent a duplicate after a crash between delivery and acknowledgment.

## Why

Dispatching a queued *job*, firing a *webhook*, or publishing to a *broker*
*after* saving a model is a *dual write*: if the process dies between the commit
and the dispatch, the side effect is lost. Doing it *before* the commit is
worse: the effect fires even if the transaction is rolled back. The *outbox*
pattern closes that gap by writing the intent to the same database, within the
same transaction, and delivering it from there.

```php
use Illuminate\Support\Facades\DB;
use Webrek\Outbox\Facades\Outbox;

DB::transaction(function () use ($request) {
    $order = Order::create($request->validated());

    // Commits atomically with the order. No order, no message — and vice versa.
    Outbox::publish('order.placed', ['order_id' => $order->id]);
});
```

## Installation

```bash
composer require webrek/laravel-outbox
```

Publish and run the migration:

```bash
php artisan vendor:publish --tag=outbox-migrations
php artisan migrate
```

Optionally publish the configuration:

```bash
php artisan vendor:publish --tag=outbox-config
```

> The *outbox* table must live on the **same connection** as the data you write
> the messages alongside —atomicity only spans a single-connection transaction.
> Set `outbox.connection` accordingly (it defaults to your default connection).

## Delivering messages through the relay

### Upgrading an existing outbox table

The relay now requires a nullable `claim_token` UUID column. New installations
receive it in `outbox-migrations`. For an existing table, stop **all** old relay
workers, publish the separate upgrade migration, migrate, and then start the
updated workers:

```bash
php artisan vendor:publish --tag=outbox-upgrade-migrations
php artisan migrate
```

Do not publish the upgrade migration for a fresh table that already includes
the column. Keep the configured table name and connection unchanged while
migrating. Old and new relay versions must not run together: old workers do not
check claim ownership. Existing processing rows can be reclaimed after their
normal timeout. Roll back only with workers stopped.

Run the *relay* as a long-running *worker* (like `queue:work`):

```bash
php artisan outbox:work
```

It claims due messages with a *row lock* —it is safe to run several *workers* in
parallel—, delivers each one to a **publisher**, and marks it as published. A
failed delivery is retried with exponential *backoff* up to `max_attempts`,
after which the message is discarded. A message left in `processing` by a
*worker* that crashed is reclaimed once `claim_timeout` passes.

Each row has a claim token. Before publishing, the relay renews only its own
claim; rows reclaimed while waiting in a slow batch are skipped. Success and
failure writes also require the same token, so late results cannot overwrite a
newer worker's state. Set the publisher's timeout below `claim_timeout`; a single
publication can still outlive its lease, so consumers must remain idempotent.
`drain()` counts publication attempts, excluding rows skipped after losing ownership.

Lifecycle notification listeners run after the delivery state is stored. If a
listener throws, the error propagates to the worker without rescheduling an
already published message or consuming another attempt. Repair/retry the
notification separately instead of republishing the business message.

Process a single batch and exit (useful for scheduled tasks or tests):

```bash
php artisan outbox:work --once
```

Prune already-delivered messages on a schedule:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('outbox:prune')->daily();   // keeps the last `prune.retention_hours`
```

## Delivering messages to the outside world

How a message reaches the outside world depends on a **publisher**. Out of the
box the package ships `EventPublisher`, which turns each message into an
`OutboxMessageReady` event you can listen for:

```php
use Webrek\Outbox\Events\OutboxMessageReady;

Event::listen(OutboxMessageReady::class, function (OutboxMessageReady $event) {
    $message = $event->message;

    Http::post('https://example.test/hooks', $message->payload)->throw();
});
```

Delivery is synchronous: if the *listener* throws an exception, the message is
rescheduled; if it returns, the message is marked as published.

Prefer a dedicated class? Implement the contract and point the configuration at
it:

```php
use Webrek\Outbox\Contracts\Publisher;
use Webrek\Outbox\Models\OutboxMessage;

class BrokerPublisher implements Publisher
{
    public function publish(OutboxMessage $message): void
    {
        // push to Kafka / RabbitMQ / SNS / an HTTP endpoint…
        // throw an exception to retry, return to acknowledge.
    }
}
```

```php
// config/outbox.php
'publisher' => App\Outbox\BrokerPublisher::class,
```

## Observability

The *relay* fires lifecycle events you can hook into for metrics and alerting:

| Event | When |
| --- | --- |
| `OutboxMessagePublished` | A message was delivered successfully. |
| `OutboxMessageFailed` | An attempt failed; the message will be retried. |
| `OutboxMessageDiscarded` | The retry budget was exhausted; the message is abandoned. |

Each one carries the `OutboxMessage`; the failure events also carry the `Throwable`.

## Recovering discarded messages

A message that exhausts its retry budget is marked as `failed` and left in the
table for inspection —it is never discarded silently. Once you have fixed the
*downstream* system, move the messages back to `pending` so the *relay* tries
them again with a fresh budget:

```bash
php artisan outbox:retry --all          # all discarded messages
php artisan outbox:retry <id> <id> …    # specific messages
```

To spread out the retries of a large *backlog* so they don't all fire at once,
raise `retry.jitter` (0–1) before reprocessing.

## Inspecting the outbox

See at a glance how many messages are in each state —and how far behind the
oldest `pending` one is:

```bash
php artisan outbox:status
```

## Faking it in tests

`Outbox::fake()` swaps the *outbox* for an in-memory recorder, so your
application tests can assert what would be published without writing to the
database or running the *relay*:

```php
use Webrek\Outbox\Facades\Outbox;

Outbox::fake();

$this->post('/orders', [...]);

Outbox::assertPublished('order.placed', fn ($message) => $message->payload['id'] === $order->id);
Outbox::assertPublishedTimes('order.placed', 1);
Outbox::assertNothingPublished();   // or verify that nothing leaked
```

## Configuration

```php
return [
    'connection' => env('OUTBOX_CONNECTION'),   // same connection as your business data
    'table' => 'outbox_messages',
    'publisher' => Webrek\Outbox\Publishers\EventPublisher::class,
    'max_attempts' => 10,                        // attempts before discarding
    'batch_size' => 100,                         // messages claimed per relay pass
    'claim_timeout' => 300,                       // seconds before reclaiming a stuck message
    'retry' => [
        'base_seconds' => 10,                     // delay = base * multiplier^(attempt - 1)
        'max_seconds' => 3600,
        'multiplier' => 2,
        'jitter' => 0.0,                          // 0–1: spreads retries to avoid a thundering herd
    ],
    'prune' => [
        'retention_hours' => 168,
    ],
];
```

## Requirements

| Component | Version |
| --------- | ------- |
| PHP | 8.2+ |
| Laravel | 12.x / 13.x |
| Database | Any with transaction support (PostgreSQL, MySQL/MariaDB, SQLite, SQL Server) |

## Testing

```bash
composer install
composer test
```

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## Security

Review the [security policy](SECURITY.md) before reporting a vulnerability.

## License

Released under the [MIT license](LICENSE).
