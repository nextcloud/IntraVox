<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Feed;

use OCA\IntraVox\Service\Feed\FeedImageProxy;
use OCA\IntraVox\Service\Feed\FeedResponseReader;
use OCA\IntraVox\Service\FeedReaderService;
use PHPUnit\Framework\TestCase;

/**
 * Where a mapped field becomes a feed item.
 *
 * The URL template is exercised against the expander in FeedResponseReaderTest;
 * what is checked here is the seam above it — which of the two URL mappings wins,
 * and what the item looks like when the template cannot be filled. Both are
 * decisions mapJsonResponse makes, and neither is visible from the expander.
 *
 * Two collaborators are injected and the other 13 constructor arguments stay
 * unbuilt: mapJsonResponse touches nothing else. The image proxy arrives without
 * its own constructor because none of these items carry an image, so it is never
 * asked to sign anything.
 */
class FeedItemMappingTest extends TestCase {
    private const BASE = 'https://cloud.example.com';

    /** @param array<string,mixed> $mapping */
    private function map(array $data, array $mapping): array {
        $service = (new \ReflectionClass(FeedReaderService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(FeedReaderService::class, 'responses'))
            ->setValue($service, new FeedResponseReader());
        (new \ReflectionProperty(FeedReaderService::class, 'imageProxy'))
            ->setValue($service, (new \ReflectionClass(FeedImageProxy::class))->newInstanceWithoutConstructor());

        return (new \ReflectionMethod(FeedReaderService::class, 'mapJsonResponse'))
            ->invoke($service, $data, $mapping, self::BASE, 'Talk');
    }

    public function testATemplateWinsOverTheUrlFieldAndIsMadeAbsolute(): void {
        $items = $this->map(
            [['subject' => 'Standup', 'token' => 'a1b2c3d4', 'id' => 42, 'self' => '/api/v3/chat/1']],
            ['items' => '', 'title' => 'subject', 'url' => 'self', 'urlTemplate' => '/call/{token}#message_{id}']
        );

        $this->assertSame(self::BASE . '/call/a1b2c3d4#message_42', $items[0]['url']);
    }

    /** Without a template the field mapping keeps working exactly as before. */
    public function testWithoutATemplateTheUrlFieldStillDecides(): void {
        $items = $this->map(
            [['subject' => 'Standup', 'self' => '/api/v3/chat/1']],
            ['items' => '', 'title' => 'subject', 'url' => 'self', 'urlTemplate' => '']
        );

        $this->assertSame(self::BASE . '/api/v3/chat/1', $items[0]['url']);
    }

    /**
     * An item whose link cannot be composed keeps its place in the feed. A Talk
     * message is worth reading whether or not it can be linked to, so the item is
     * emitted without a URL rather than dropped — FeedItem.vue renders it as
     * something other than an anchor.
     */
    public function testAnItemSurvivesATemplateItCannotFill(): void {
        $items = $this->map(
            [['subject' => 'Standup', 'token' => 'a1b2c3d4']],
            ['items' => '', 'title' => 'subject', 'urlTemplate' => '/call/{token}#message_{id}']
        );

        $this->assertCount(1, $items);
        $this->assertSame('Standup', $items[0]['title']);
        $this->assertSame('', $items[0]['url']);
    }

    /**
     * A URL field that maps to something other than a string (an id, an
     * object) must not take the whole feed down. Under strict_types the
     * relative-URL check threw a TypeError that the feed's own error handling,
     * which catches \Exception, did not catch.
     */
    public function testANonStringUrlFieldYieldsAnItemWithoutALink(): void {
        $items = $this->map(
            [['subject' => 'Standup', 'self' => 42], ['subject' => 'Retro', 'self' => ['href' => '/x']]],
            ['items' => '', 'title' => 'subject', 'url' => 'self', 'urlTemplate' => '']
        );

        $this->assertCount(2, $items);
        $this->assertSame('', $items[0]['url']);
        $this->assertSame('', $items[1]['url']);
    }

    /**
     * Every list the service returns, fresh or from the cache, passes through
     * filterAndSortItems. That is where an item's link is held to http(s) or a
     * relative path: a widget can follow a link on a plain click, so a
     * javascript: link from an upstream system would run in the reader's
     * session. Such an item keeps its place without a link.
     */
    public function testTheReturnedListCarriesOnlyWebLinks(): void {
        $service = (new \ReflectionClass(FeedReaderService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(FeedReaderService::class, 'responses'))
            ->setValue($service, new FeedResponseReader());

        $items = (new \ReflectionMethod(FeedReaderService::class, 'filterAndSortItems'))->invoke($service, [
            ['title' => 'Safe', 'url' => 'https://jira.example.com/browse/KEY-1', 'date' => '2026-11-06T10:00:00+00:00'],
            ['title' => 'Script', 'url' => 'javascript:alert(document.cookie)', 'date' => '2026-11-05T10:00:00+00:00'],
            ['title' => 'Hidden', 'url' => "java\tscript:alert(1)", 'date' => '2026-11-04T10:00:00+00:00'],
        ], 'date', 'desc', '');

        $this->assertSame(['Safe', 'Script', 'Hidden'], array_column($items, 'title'));
        $this->assertSame(['https://jira.example.com/browse/KEY-1', '', ''], array_column($items, 'url'));
    }
}
