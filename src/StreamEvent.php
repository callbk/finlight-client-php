<?php

declare(strict_types=1);

namespace Finlight;

/**
 * An article frame (or an unknown event) decoded by Frame::decode().
 *
 * kind is created, updated or other (StreamEventKind). event is the wire name (open; null for a
 * frame without one). data is the article for created and updated, null for other. rawJson() gives
 * the whole frame.
 *
 * eventId, occurredAt, payloadVersion and changedFields are the envelope fields of an article frame
 * (contract 3.3), as the frame sent them: null when the frame has no such key or it has another type.
 * eventId is the key to dedupe on (see EventIdCache); changedFields is only on article.updated.
 */
final class StreamEvent
{
    /**
     * @param array<string, mixed> $frame
     * @param list<string>|null    $changedFields
     */
    public function __construct(
        public readonly string $kind,
        public readonly ?string $event,
        public readonly ?Article $data,
        private readonly array $frame,
        public readonly ?string $eventId = null,
        public readonly ?string $occurredAt = null,
        public readonly ?int $payloadVersion = null,
        public readonly ?array $changedFields = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function rawJson(): array
    {
        return $this->frame;
    }
}
