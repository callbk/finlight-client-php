<?php

declare(strict_types=1);

namespace Finlight\Tests\Unit;

use Finlight\FinlightValidationException;
use Finlight\Frame;
use Finlight\Internal\Params;
use Finlight\Subscribe;
use Finlight\Tests\Support\MockHttpClient;
use Finlight\Tests\Support\TestClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One filter list for search, stream and raw (contract 2.2, 3.2), the local key errors in the
 * words of the contract, and the frame metadata of 3.3.
 */
final class ChannelParityTest extends TestCase
{
    /** Copied by hand from contract.md 2.2 (not derived from the SDK). */
    private const ARTICLE_FILTERS = [
        'query', 'sources', 'optInSources', 'excludeSources', 'sourceTypes', 'excludeSourceTypes', 'languages',
        'tickers', 'countries', 'categories', 'hasContent', 'roles', 'minRelevance', 'eventTypes',
        'eventDirections', 'minImportance', 'sectors', 'companyCountries', 'exchanges',
    ];

    /** contract.md 3.2: the raw filters. */
    private const RAW_FILTERS = ['query', 'sources', 'excludeSources', 'sourceTypes', 'excludeSourceTypes', 'languages'];

    private const SEARCH_CHANNEL = ['from', 'to', 'orderBy', 'order', 'limit', 'cursor', 'include'];

    /** One value per filter, in the shape of its kind. */
    private const VALUES = [
        'query' => 'ticker:XMPL', 'sources' => ['a.example'], 'optInSources' => ['b.example'], 'excludeSources' => ['c.example'],
        'sourceTypes' => ['newswire'], 'excludeSourceTypes' => ['blog'], 'languages' => ['en', 'de'], 'tickers' => ['XMPL'],
        'countries' => ['US'], 'categories' => ['markets'], 'hasContent' => false, 'roles' => ['target'],
        'minRelevance' => 0, 'eventTypes' => ['mna'], 'eventDirections' => ['positive'], 'minImportance' => 'low',
        'sectors' => ['Energy'], 'companyCountries' => ['US'], 'exchanges' => ['XNAS'],
    ];

    public function testTheKeyTablesAreDerivedFromOneFilterList(): void
    {
        self::assertSame(self::ARTICLE_FILTERS, array_keys(Params::FILTERS));
        self::assertSame(self::RAW_FILTERS, array_keys(Params::RAW_FILTERS));
        foreach (Params::RAW_FILTERS as $key => $kind) {
            self::assertSame(Params::FILTERS[$key], $kind, $key . ' has the kind of the shared list');
        }
        self::assertSame([...self::ARTICLE_FILTERS, ...self::SEARCH_CHANNEL], array_keys(Params::SEARCH));
        self::assertSame([...self::ARTICLE_FILTERS, 'include', 'includeUpdates'], array_keys(Params::STREAM));
        self::assertSame([...self::RAW_FILTERS, 'includeUpdates'], array_keys(Params::RAW_STREAM));
        foreach ([Params::SEARCH, Params::STREAM, Params::RAW_STREAM] as $table) {
            foreach ($table as $key => $kind) {
                if (isset(Params::FILTERS[$key])) {
                    self::assertSame(Params::FILTERS[$key], $kind, $key);
                }
            }
        }
    }

    public function testEveryFilterReachesTheStreamFrame(): void
    {
        $frame = json_decode(Subscribe::enriched(self::VALUES + ['include' => ['content'], 'includeUpdates' => true], 'n'), true);
        self::assertEquals(['payloadVersion' => 3] + self::VALUES + ['include' => ['content'], 'includeUpdates' => true, 'clientNonce' => 'n'], $frame);
        self::assertIsArray($frame);
        self::assertCount(19, array_intersect_key(self::VALUES, $frame));
    }

    public function testEveryRawFilterReachesTheRawFrame(): void
    {
        $values = array_intersect_key(self::VALUES, array_flip(self::RAW_FILTERS));
        $frame = json_decode(Subscribe::raw($values + ['includeUpdates' => true], 'n'), true);
        self::assertEquals(['payloadVersion' => 3] + $values + ['includeUpdates' => true, 'clientNonce' => 'n'], $frame);
    }

    public function testAbsentFalseAndEmptyAreThreeDifferentThingsOnTheWire(): void
    {
        $set = ['query' => 'q', 'hasContent' => false, 'tickers' => [], 'sources' => [], 'roles' => [], 'minRelevance' => 0];
        self::assertSame(
            ['payloadVersion' => 3, 'query' => 'q', 'sources' => [], 'tickers' => [], 'hasContent' => false, 'roles' => [], 'minRelevance' => 0, 'clientNonce' => 'n'],
            json_decode(Subscribe::enriched($set, 'n'), true),
        );
        self::assertSame(
            ['payloadVersion' => 3, 'sources' => [], 'excludeSourceTypes' => [], 'clientNonce' => 'n'],
            json_decode(Subscribe::raw(['sources' => [], 'excludeSourceTypes' => []], 'n'), true),
        );
        self::assertSame(['payloadVersion' => 3, 'clientNonce' => 'n'], json_decode(Subscribe::enriched([], 'n'), true));
        self::assertSame(['payloadVersion' => 3, 'clientNonce' => 'n'], json_decode(Subscribe::raw([], 'n'), true));
        self::assertSame(
            ['payloadVersion' => 3, 'clientNonce' => 'n'],
            json_decode(Subscribe::enriched(['hasContent' => null, 'roles' => null, 'minRelevance' => null], 'n'), true),
            'null means not set',
        );
    }

    /**
     * The local checks search already had, now on the streams too (contract 6).
     */
    public function testEmptyLanguagesAndMinRelevanceOutOfRangeAreRefusedLocally(): void
    {
        foreach ([['stream', Subscribe::enriched(...)], ['raw stream', Subscribe::raw(...)]] as [$label, $build]) {
            try {
                $build(['languages' => []]);
                self::fail($label . ' accepted empty languages');
            } catch (FinlightValidationException $e) {
                self::assertSame('languages', $e->param());
            }
        }
        foreach ([2, -0.1] as $value) {
            try {
                Subscribe::enriched(['minRelevance' => $value]);
                self::fail('accepted ' . $value);
            } catch (FinlightValidationException $e) {
                self::assertSame('minRelevance', $e->param());
            }
        }
    }

    /**
     * Texts of contract 3.2 (streams) and 2.1 (search), word for word after the prefix.
     *
     * @return array<string, array{string, string, string}> channel, key, issue
     */
    public static function keyIssues(): array
    {
        $rows = [];
        $add = static function (string $channel, string $key, string $issue) use (&$rows): void {
            $rows[$channel . ' ' . $key] = [$channel, $key, $issue];
        };
        foreach (['search', 'stream', 'raw'] as $channel) {
            $add($channel, 'language', 'renamed to languages');
            $add($channel, 'excludeEmptyContent', 'renamed to hasContent');
            $add($channel, 'source', 'renamed to sources');
            $add($channel, 'madeUpKey', 'unknown field');
        }
        foreach (['includeContent', 'includeEntities', 'includeEvents', 'extended'] as $key) {
            $add('search', $key, 'use include with payloadVersion 3');
            $add('stream', $key, 'use include with payloadVersion 3');
            $add('raw', $key, 'unknown field');
        }
        foreach (['from', 'to', 'orderBy', 'order', 'limit', 'cursor'] as $key) {
            $add('stream', $key, 'not available on a stream');
            $add('raw', $key, 'not available on a stream');
        }
        $add('search', 'payloadVersion', 'unknown field');
        $add('stream', 'payloadVersion', 'set by the SDK; leave it out');
        $add('raw', 'payloadVersion', 'set by the SDK; leave it out');
        $add('search', 'includeUpdates', 'unknown field');
        foreach (['stream', 'raw'] as $channel) {
            $add($channel, 'clientNonce', 'pass it as the clientNonce argument');
        }
        foreach (['optInSources', 'tickers', 'countries', 'categories', 'hasContent', 'roles', 'minRelevance', 'eventTypes', 'eventDirections', 'minImportance', 'sectors', 'companyCountries', 'exchanges'] as $key) {
            $add('raw', $key, 'not available on raw: raw is delivered before tagging');
        }

        return $rows;
    }

    #[DataProvider('keyIssues')]
    public function testLocalKeyErrorsUseTheTextsOfTheContract(string $channel, string $key, string $issue): void
    {
        $value = 'x';
        $labels = ['search' => 'search', 'stream' => 'stream', 'raw' => 'raw stream'];
        $t = new TestClient();
        try {
            match ($channel) {
                'search' => $t->client->articles->search([$key => $value]),
                'stream' => Subscribe::enriched([$key => $value]),
                default => Subscribe::raw([$key => $value]),
            };
            self::fail('accepted');
        } catch (FinlightValidationException $e) {
            self::assertSame(sprintf('finlight: %s parameter "%s": %s', $labels[$channel], $key, $issue), $e->getMessage());
            self::assertSame($key, $e->param());
        }
        self::assertSame([], $t->http->requests, 'nothing was sent');
    }

    public function testIncludeOnRawIsRefusedBeforeAnythingElseWithTheValues(): void
    {
        $cases = [
            [['content', 'events'], 'finlight: raw stream parameter "include": raw delivers the skeleton only: content, events'],
            [['content'], 'finlight: raw stream parameter "include": raw delivers the skeleton only: content'],
            [[], 'finlight: raw stream parameter "include": raw delivers the skeleton only'],
        ];
        foreach ($cases as [$include, $message]) {
            try {
                Subscribe::raw(['include' => $include, 'roles' => ['target']]);
                self::fail('raw accepted include');
            } catch (FinlightValidationException $e) {
                self::assertSame($message, $e->getMessage());
                self::assertSame('include', $e->param());
            }
        }
    }

    public function testIncludeNullOnRawCountsAsNotSet(): void
    {
        self::assertSame(['payloadVersion' => 3, 'clientNonce' => 'n'], json_decode(Subscribe::raw(['include' => null], 'n'), true));
        $this->expectException(FinlightValidationException::class);
        Subscribe::raw(['include' => []]);
    }

    public function testRawRefusesEveryEnrichmentFilter(): void
    {
        foreach (array_diff(self::ARTICLE_FILTERS, self::RAW_FILTERS) as $key) {
            try {
                Subscribe::raw([$key => self::VALUES[$key]]);
                self::fail('raw accepted ' . $key);
            } catch (FinlightValidationException $e) {
                self::assertSame($key, $e->param());
                self::assertStringEndsWith('not available on raw: raw is delivered before tagging', $e->getMessage());
            }
        }
    }

    public function testSearchStillTakesTheSameFiltersInTheirOldOrderOfMeaning(): void
    {
        $t = new TestClient();
        $t->http->push(MockHttpClient::json(200, ['articles' => [], 'pagination' => ['limit' => 1, 'returned' => 0, 'hasMore' => false, 'nextCursor' => null]]));
        $t->client->articles->search(self::VALUES + ['limit' => 5]);
        $body = json_decode((string) $t->http->last()->getBody(), true);
        self::assertEquals(self::VALUES + ['limit' => 5], $body);
    }

    public function testFrameMetadataIsExposedOnTheItem(): void
    {
        $text = '{"eventId":"evt_9","event":"article.updated","occurredAt":"2026-09-18T14:30:00.000Z","payloadVersion":3,"changedFields":["title","summary"],"data":{"id":"a","link":"l","source":{"domain":"d"},"title":"t"}}';
        $event = Frame::decode($text)->event();
        self::assertNotNull($event);
        self::assertSame('evt_9', $event->eventId);
        self::assertSame('2026-09-18T14:30:00.000Z', $event->occurredAt);
        self::assertSame(3, $event->payloadVersion);
        self::assertSame(['title', 'summary'], $event->changedFields);
        self::assertSame('updated', $event->kind);
        self::assertSame('article.updated', $event->event);
    }

    public function testMissingOrMistypedMetadataIsNullAndNeverThrows(): void
    {
        $article = '"data":{"id":"a","link":"l","source":{"domain":"d"},"title":"t"}';
        $bare = Frame::decode('{"event":"article.created","payloadVersion":3,' . $article . '}')->event();
        self::assertNotNull($bare);
        self::assertNull($bare->eventId);
        self::assertNull($bare->occurredAt);
        self::assertSame(3, $bare->payloadVersion);
        self::assertNull($bare->changedFields);

        $odd = Frame::decode('{"eventId":7,"event":"article.updated","occurredAt":[],"payloadVersion":"3","changedFields":["a",1],' . $article . '}')->event();
        self::assertNotNull($odd);
        self::assertNull($odd->eventId);
        self::assertNull($odd->occurredAt);
        self::assertNull($odd->payloadVersion);
        self::assertNull($odd->changedFields);

        $unknown = Frame::decode('{"eventId":"evt_1","event":"article.deleted","payloadVersion":3,"data":{}}');
        self::assertSame(Frame::OTHER, $unknown->kind());
    }
}
