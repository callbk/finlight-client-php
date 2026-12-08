<?php

declare(strict_types=1);

namespace Finlight\Tests\Unit;

use Finlight\EventIdCache;
use Finlight\FinlightConfig;
use Finlight\Frame;
use Finlight\Tests\Support\MemoryLogger;
use PHPUnit\Framework\TestCase;

/**
 * Dedupe on eventId (contract 3.3) for a caller who runs their own transport: one cache per logical
 * subscription, kept across reconnects and rotation, never shared between parallel streams.
 */
final class EventIdCacheTest extends TestCase
{
    private static function created(string $eventId, string $articleId = 'a1'): string
    {
        return json_encode([
            'eventId' => $eventId,
            'event' => 'article.created',
            'occurredAt' => '2026-09-18T12:03:05.123Z',
            'payloadVersion' => 3,
            'data' => ['id' => $articleId, 'link' => 'https://news.example.com/' . $articleId, 'source' => ['domain' => 'news.example.com'], 'title' => 't'],
        ], \JSON_THROW_ON_ERROR);
    }

    private static function updated(string $eventId, string $articleId = 'a1'): string
    {
        $frame = json_decode(self::created($eventId, $articleId), true);
        self::assertIsArray($frame);
        $frame['event'] = 'article.updated';
        $frame['changedFields'] = ['title'];

        return json_encode($frame, \JSON_THROW_ON_ERROR);
    }

    /**
     * The loop of a caller: decode, drop what the cache has seen, hand the rest on.
     *
     * @param list<string> $frames
     *
     * @return list<array{string, string}> delivered (kind, eventId)
     */
    private static function deliver(EventIdCache $cache, array $frames): array
    {
        $out = [];
        foreach ($frames as $text) {
            $event = Frame::decode($text)->event();
            self::assertNotNull($event);
            if ($event->eventId !== null && !$cache->add($event->eventId)) {
                continue;
            }
            $out[] = [$event->kind, (string) $event->eventId];
        }

        return $out;
    }

    public function testTheDefaultCapacityIsTenThousand(): void
    {
        self::assertSame(10000, EventIdCache::DEDUPE_CACHE_SIZE);
        $cache = new EventIdCache();
        self::assertSame(10000, $cache->capacity());
        self::assertSame(0, $cache->count());
    }

    public function testAddReportsNewAndDuplicate(): void
    {
        $cache = new EventIdCache();
        self::assertTrue($cache->add('evt_1'));
        self::assertFalse($cache->add('evt_1'));
        self::assertTrue($cache->add('evt_2'));
        self::assertSame(2, $cache->count());
        $cache->clear();
        self::assertSame(0, $cache->count());
        self::assertTrue($cache->add('evt_1'));
    }

    public function testAReplayAfterAReconnectIsDroppedWhenTheCallerKeepsTheInstance(): void
    {
        $cache = new EventIdCache();
        // first connection
        $first = self::deliver($cache, [self::created('evt_1')]);
        // the server closes with 1001, the loop reconnects: the initial push replays evt_1, then an update
        $second = self::deliver($cache, [self::created('evt_1'), self::updated('evt_2')]);

        self::assertSame([['created', 'evt_1']], $first);
        self::assertSame([['updated', 'evt_2']], $second);
    }

    public function testTwoInstancesDoNotShareWhatTheyHaveSeen(): void
    {
        $withCompanies = new EventIdCache();
        $withEvents = new EventIdCache();
        $frame = self::created('evt_same');

        self::assertSame([['created', 'evt_same']], self::deliver($withCompanies, [$frame]));
        self::assertSame([['created', 'evt_same']], self::deliver($withEvents, [$frame]));
        self::assertSame([], self::deliver($withCompanies, [$frame]));
    }

    public function testTheCacheIsBoundedAndForgetsTheOldestFirst(): void
    {
        $cache = new EventIdCache();
        for ($n = 1; $n <= 10001; ++$n) {
            self::assertTrue($cache->add('evt_' . $n), 'evt_' . $n);
        }
        self::assertSame(10000, $cache->count());
        self::assertFalse($cache->add('evt_2'), 'still held');
        self::assertFalse($cache->add('evt_10001'), 'still held');
        self::assertTrue($cache->add('evt_1'), 'the oldest was evicted');
    }

    public function testAHitDoesNotRefreshThePosition(): void
    {
        $cache = new EventIdCache(2);
        $cache->add('a');
        $cache->add('b');
        self::assertFalse($cache->add('a'), 'FIFO, not LRU: this does not move a');
        self::assertTrue($cache->add('c'), 'evicts a');
        self::assertTrue($cache->add('a'), 'a is gone');
        self::assertSame(2, $cache->count());
    }

    public function testCapacityZeroTurnsDedupeOffAndNegativeIsZero(): void
    {
        foreach ([0, -5] as $capacity) {
            $cache = new EventIdCache($capacity);
            self::assertSame(0, $cache->capacity());
            self::assertTrue($cache->add('evt_1'));
            self::assertTrue($cache->add('evt_1'));
            self::assertSame(0, $cache->count());
        }
    }

    public function testACapacityAboveTheCapIsCappedAndWarnsOnce(): void
    {
        $logger = new MemoryLogger();
        $cache = new EventIdCache(50000, $logger);
        self::assertSame(10000, $cache->capacity());
        self::assertCount(1, $logger->lines);
        self::assertSame('warning', $logger->lines[0][0]);
        self::assertSame('finlight: capacity 50000 is above the maximum; using 10000', $logger->lines[0][1]);

        $quiet = new MemoryLogger();
        new EventIdCache(10000, $quiet);
        new EventIdCache(0, $quiet);
        new EventIdCache(500, $quiet);
        self::assertSame([], $quiet->lines);
        self::assertSame(500, (new EventIdCache(500))->capacity());
    }

    public function testWithoutALoggerTheCapIsSilent(): void
    {
        $seen = [];
        set_error_handler(static function (int $level, string $message) use (&$seen): bool {
            $seen[] = [$level, $message];

            return true;
        });
        try {
            $cache = new EventIdCache(10001);
            $config = new FinlightConfig('k', dedupeCacheSize: 50000);
        } finally {
            restore_error_handler();
        }
        self::assertSame(10000, $cache->capacity());
        self::assertSame(10000, $config->dedupeCacheSize);
        self::assertSame([], $seen, 'no logger, no warning');
    }

    public function testTheConfigKeyDefaultsToTheConstantAndIsCappedWithOneWarning(): void
    {
        self::assertSame(EventIdCache::DEDUPE_CACHE_SIZE, (new FinlightConfig('k'))->dedupeCacheSize);

        $logger = new MemoryLogger();
        $config = new FinlightConfig('k', dedupeCacheSize: 50000, logger: $logger);
        self::assertSame(10000, $config->dedupeCacheSize);
        self::assertCount(1, $logger->lines);
        self::assertSame(['warning', 'finlight: dedupeCacheSize 50000 is above the maximum; using 10000'], [$logger->lines[0][0], $logger->lines[0][1]]);

        $quiet = new MemoryLogger();
        self::assertSame(10000, (new FinlightConfig('k', dedupeCacheSize: 10000, logger: $quiet))->dedupeCacheSize);
        self::assertSame(0, (new FinlightConfig('k', dedupeCacheSize: 0, logger: $quiet))->dedupeCacheSize);
        self::assertSame(500, (new FinlightConfig('k', dedupeCacheSize: 500, logger: $quiet))->dedupeCacheSize);
        self::assertSame([], $quiet->lines);
        self::assertSame(10000, (new EventIdCache($config->dedupeCacheSize, $logger))->capacity());
        self::assertCount(1, $logger->lines, 'a capped config value does not warn again');
    }

    public function testAFrameWithoutAnEventIdIsDeliveredWithoutDedupe(): void
    {
        $cache = new EventIdCache();
        $frame = json_decode(self::created('x'), true);
        self::assertIsArray($frame);
        unset($frame['eventId']);
        $text = json_encode($frame, \JSON_THROW_ON_ERROR);

        self::assertCount(2, self::deliver($cache, [$text, $text]));
        self::assertSame(0, $cache->count());
    }
}
