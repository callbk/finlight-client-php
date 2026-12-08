<?php

declare(strict_types=1);

namespace Finlight\Internal;

use Finlight\FinlightValidationException;

/**
 * The error for a key a method does not take, with the issue text of the contract word for word
 * (3.2 for streams, 2.1 for search). Params are arrays with wire keys, so a rename hint names the
 * wire key (`renamed to hasContent`). Nothing here is sent; the message is local.
 *
 * @internal
 */
final class KeyIssues
{
    public const SEARCH = 'search';
    public const STREAM = 'stream';
    public const RAW = 'raw';

    private const LABELS = [self::SEARCH => 'search', self::STREAM => 'stream', self::RAW => 'raw stream'];

    private const RENAMED = ['language' => 'languages', 'excludeEmptyContent' => 'hasContent', 'source' => 'sources'];

    /** The v2 switches, replaced by include (contract 2.1, 3.2). */
    private const V2_SWITCHES = ['includeContent', 'includeEntities', 'includeEvents', 'extended'];

    private const REST_ONLY = ['from', 'to', 'orderBy', 'order', 'limit', 'cursor'];

    public static function error(string $channel, string $key): FinlightValidationException
    {
        return new FinlightValidationException(
            sprintf('finlight: %s parameter "%s": %s', self::LABELS[$channel], $key, self::issue($channel, $key)),
            $key,
        );
    }

    /** include on a raw stream: any value, an empty list too. Names the values the caller passed. */
    public static function rawInclude(mixed $value): FinlightValidationException
    {
        $values = [];
        foreach (is_array($value) ? $value : [$value] as $item) {
            if ($item !== null && $item !== '') {
                $values[] = is_scalar($item) ? (string) $item : get_debug_type($item);
            }
        }
        $issue = 'raw delivers the skeleton only' . ($values === [] ? '' : ': ' . implode(', ', $values));

        return new FinlightValidationException(sprintf('finlight: %s parameter "include": %s', self::LABELS[self::RAW], $issue), 'include');
    }

    private static function issue(string $channel, string $key): string
    {
        if (isset(self::RENAMED[$key])) {
            return 'renamed to ' . self::RENAMED[$key];
        }
        if (in_array($key, self::V2_SWITCHES, true)) {
            return $channel === self::RAW ? 'unknown field' : 'use include with payloadVersion 3';
        }
        if ($channel !== self::SEARCH) {
            if (in_array($key, self::REST_ONLY, true)) {
                return 'not available on a stream';
            }
            if ($key === 'payloadVersion') {
                return 'set by the SDK; leave it out'; // the server accepts the key; this SDK sets it itself
            }
            if ($key === 'clientNonce') {
                return 'pass it as the clientNonce argument';
            }
        }
        if ($channel === self::RAW && isset(Params::FILTERS[$key])) {
            return 'not available on raw: raw is delivered before tagging';
        }

        return 'unknown field';
    }
}
