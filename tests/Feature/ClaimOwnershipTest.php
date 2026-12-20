<?php

namespace Webrek\Outbox\Tests\Feature;

use Closure;
use Fiber;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Webrek\Outbox\Contracts\Publisher;
use Webrek\Outbox\Events\OutboxMessagePublished;
use Webrek\Outbox\MessageStatus;
use Webrek\Outbox\Models\OutboxMessage;
use Webrek\Outbox\Outbox;
use Webrek\Outbox\OutboxRelay;
use Webrek\Outbox\Support\Backoff;
use Webrek\Outbox\Tests\Support\RecordingPublisher;
use Webrek\Outbox\Tests\TestCase;

class ClaimOwnershipTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-16 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function relay(Publisher $publisher, int $attempts = 5): OutboxRelay
    {
        return new OutboxRelay($publisher, $this->app->make(Dispatcher::class), $attempts, 300, new Backoff(10, 3600));
    }

    private function callbackPublisher(Closure $callback): Publisher
    {
        return new class($callback) implements Publisher
        {
            public function __construct(private Closure $callback) {}

            public function publish(OutboxMessage $message): void
            {
                ($this->callback)($message);
            }
        };
    }

    public function test_expired_failure_cannot_revert_a_newer_publication(): void
    {
        $message = (new Outbox)->publish('message');
        $second = $this->relay(new RecordingPublisher);
        $first = $this->callbackPublisher(function () use ($second, $message): void {
            Carbon::setTestNow('2026-06-16 12:05:01');
            $this->assertSame(1, $second->drain(1));
            $this->assertSame(MessageStatus::Published, $message->fresh()->status);
            throw new RuntimeException('late failure');
        });

        $this->relay($first)->drain(1);

        $fresh = $message->fresh();
        $this->assertSame(MessageStatus::Published, $fresh->status);
        $this->assertSame(0, $fresh->attempts);
        $this->assertNull($fresh->claim_token);
        $this->assertNull($fresh->last_error);
    }

    public function test_expired_success_cannot_overwrite_a_newer_discard(): void
    {
        $message = (new Outbox)->publish('message');
        $second = $this->relay(new RecordingPublisher(failTimes: 1), attempts: 1);
        $first = $this->callbackPublisher(function () use ($second): void {
            Carbon::setTestNow('2026-06-16 12:05:01');
            $second->drain(1);
        });

        $this->relay($first)->drain(1);

        $fresh = $message->fresh();
        $this->assertSame(MessageStatus::Failed, $fresh->status);
        $this->assertSame(1, $fresh->attempts);
        $this->assertNull($fresh->dispatched_at);
        $this->assertNotNull($fresh->last_error);
    }

    public function test_unstarted_rows_in_an_expired_batch_are_not_published_by_the_old_owner(): void
    {
        (new Outbox)->publish('a');
        (new Outbox)->publish('b');
        $deliveredByOldOwner = [];
        $newPublisher = new RecordingPublisher;
        $second = $this->relay($newPublisher);
        $first = $this->callbackPublisher(function (OutboxMessage $message) use ($second, &$deliveredByOldOwner): void {
            $deliveredByOldOwner[] = $message->id;
            Carbon::setTestNow('2026-06-16 12:05:01');
            $second->drain(2);
        });

        $this->assertSame(1, $this->relay($first)->drain(2));
        $this->assertCount(1, $deliveredByOldOwner);
        $this->assertCount(2, $newPublisher->delivered);
        $this->assertSame(2, OutboxMessage::query()->where('status', MessageStatus::Published)->count());
    }

    public function test_publication_listener_failure_does_not_reschedule_the_message(): void
    {
        $message = (new Outbox)->publish('message');
        Event::listen(OutboxMessagePublished::class, fn () => throw new RuntimeException('listener failed'));

        try {
            $this->relay(new RecordingPublisher)->drain(1);
            $this->fail('Expected the listener failure to be reported.');
        } catch (RuntimeException $e) {
            $this->assertSame('listener failed', $e->getMessage());
        }

        $fresh = $message->fresh();
        $this->assertSame(MessageStatus::Published, $fresh->status);
        $this->assertSame(0, $fresh->attempts);
        $this->assertNull($fresh->last_error);
        $this->assertSame(0, $this->relay(new RecordingPublisher)->drain(1));
    }

    /** @return iterable<string, array{bool}> */
    public static function publisherOutcomes(): iterable
    {
        yield 'old publisher succeeds' => [false];
        yield 'old publisher fails' => [true];
    }

    #[DataProvider('publisherOutcomes')]
    public function test_refreshing_a_publishers_model_cannot_adopt_a_new_claim(bool $failure): void
    {
        $message = (new Outbox)->publish('message');
        $first = $this->relay($this->callbackPublisher(function (OutboxMessage $delivering) use ($failure): void {
            Fiber::suspend();
            $delivering->refresh();

            if ($failure) {
                throw new RuntimeException('old publisher failed after refreshing');
            }
        }));
        $second = $this->relay($this->callbackPublisher(fn () => Fiber::suspend()));
        $oldWorker = new Fiber(fn () => $first->drain(1));
        $newWorker = new Fiber(fn () => $second->drain(1));

        $oldWorker->start();
        Carbon::setTestNow('2026-06-16 12:05:01');
        $newWorker->start();
        $newToken = $message->fresh()->claim_token;
        $oldWorker->resume();

        $this->assertSame(MessageStatus::Processing, $message->fresh()->status);
        $this->assertSame($newToken, $message->fresh()->claim_token);
        $this->assertSame(0, $message->fresh()->attempts);

        $newWorker->resume();
        $this->assertSame(MessageStatus::Published, $message->fresh()->status);
    }

    public function test_upgrade_migration_adds_and_removes_claim_column(): void
    {
        Schema::table('outbox_messages', fn ($table) => $table->dropColumn('claim_token'));
        $migration = require __DIR__ . '/../../database/migrations/add_claim_token_to_outbox_messages_table.php.stub';
        $migration->up();
        $this->assertTrue(Schema::hasColumn('outbox_messages', 'claim_token'));
        $migration->down();
        $this->assertFalse(Schema::hasColumn('outbox_messages', 'claim_token'));
    }
}
