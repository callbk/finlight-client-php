<?php

declare(strict_types=1);

namespace Finlight;

use Psr\Log\LoggerInterface;

/**
 * Drops duplicate article frames by eventId (contract 3.3) when you run your own socket loop.
 *
 *     $seen = new EventIdCache();                  // once per stream, outside the reconnect loop
 *     // for every article frame:
 *     $event = Frame::decode($text)->event();
 *     if ($event?->eventId !== null && !$seen->add($event->eventId)) {
 *         continue;                                // a replay: the initial push after a reconnect, say
 *     }
 *
 * One cache belongs to one logical subscription. Keep the same instance across reconnects and
 * rotation, and when you subscribe again with other filters on the same stream. Never share it
 * between parallel streams: two streams with different include values get the same eventId for
 * different data. A frame without eventId has nothing to dedupe on: deliver it.
 *
 * The cache holds at most DEDUPE_CACHE_SIZE ids and forgets the oldest first (FIFO: seeing an id
 * again does not renew it). Capacity 0 turns dedupe off.
 */
final class EventIdCache implements \Countable
{
    /** The most ids one cache keeps. */
    public const DEDUPE_CACHE_SIZE = 10000;

    private readonly int $capacity;

    /** @var array<string, true> insertion-ordered set */
    private array $ids = [];

    /**
     * A capacity above DEDUPE_CACHE_SIZE is capped to it and warns once: through $logger when you
     * pass one, else as E_USER_WARNING. A negative capacity counts as 0.
     */
    public function __construct(int $capacity = self::DEDUPE_CACHE_SIZE, ?LoggerInterface $logger = null)
    {
        if ($capacity > self::DEDUPE_CACHE_SIZE) {
            $message = sprintf('finlight: capacity %d is above the maximum; using %d', $capacity, self::DEDUPE_CACHE_SIZE);
            if ($logger !== null) {
                $logger->warning($message);
            } else {
                trigger_error($message, \E_USER_WARNING);
            }
            $capacity = self::DEDUPE_CACHE_SIZE;
        }
        $this->capacity = max(0, $capacity);
    }

    /**
     * Remember an eventId. True when it is new (deliver the frame), false when it was seen (drop it).
     */
    public function add(string $eventId): bool
    {
        if ($this->capacity === 0) {
            return true;
        }
        if (isset($this->ids[$eventId])) {
            return false;
        }
        $this->ids[$eventId] = true;
        if (count($this->ids) > $this->capacity) {
            unset($this->ids[array_key_first($this->ids)]);
        }

        return true;
    }

    /** Number of ids held. */
    public function count(): int
    {
        return count($this->ids);
    }

    /** The capacity in use, after capping. */
    public function capacity(): int
    {
        return $this->capacity;
    }

    /** Forget everything, for example when you end the stream for good. */
    public function clear(): void
    {
        $this->ids = [];
    }
}
