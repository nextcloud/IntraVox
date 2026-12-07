<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Feed;

use OCA\IntraVox\Service\Feed\FeedImageProxy;
use OCA\IntraVox\Service\Feed\FeedResponseReader;
use OCA\IntraVox\Service\FeedReaderService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * The saved connection is part of the feed cache key.
 *
 * The key used to hold only the request (the connection id and the widget's
 * selectors) and the user. After an administrator changed a connection, readers
 * and Test connection got the result of the old settings for up to CACHE_TTL:
 * on a test install, "Connection OK — 0 items" for a mapping that was already
 * right. With the stored connection in the key a save reaches them at once, and
 * the old entries expire on their own. The circuit breaker and the article
 * bodies hang off the same key, so they start over too.
 */
class FeedCacheKeyTest extends TestCase {
    private const REQUEST = ['connectionId' => 'c1', 'courseId' => '', 'contentType' => ''];

    /** feed_connections as appconfig holds it */
    private string $stored = '[]';

    private function service(): FeedReaderService {
        $service = (new \ReflectionClass(FeedReaderService::class))->newInstanceWithoutConstructor();

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(fn (): string => $this->stored);
        (new \ReflectionProperty(FeedReaderService::class, 'config'))->setValue($service, $config);
        (new \ReflectionProperty(FeedReaderService::class, 'responses'))->setValue($service, new FeedResponseReader());
        (new \ReflectionProperty(FeedReaderService::class, 'imageProxy'))
            ->setValue($service, (new \ReflectionClass(FeedImageProxy::class))->newInstanceWithoutConstructor());

        return $service;
    }

    private function store(array ...$connections): void {
        $this->stored = json_encode($connections);
    }

    private function key(FeedReaderService $service, string $sourceType, array $config): string {
        return (new \ReflectionMethod(FeedReaderService::class, 'buildCacheKey'))->invoke($service, $sourceType, $config, 'admin');
    }

    private static function connection(string $id, string $itemsPath): array {
        return ['id' => $id, 'type' => 'custom', 'baseUrl' => 'https://api.example.com', 'responseMapping' => ['items' => $itemsPath, 'title' => 'title']];
    }

    public function testASavedChangeToTheConnectionGivesANewKey(): void {
        $service = $this->service();
        $this->store(self::connection('c1', ''));
        $before = $this->key($service, 'custom', self::REQUEST);

        $this->store(self::connection('c1', 'hits'));

        $this->assertNotSame($before, $this->key($service, 'custom', self::REQUEST));
    }

    /** Otherwise every request would miss the cache. */
    public function testAnUnchangedConnectionKeepsItsKey(): void {
        $service = $this->service();
        $this->store(self::connection('c1', 'hits'), self::connection('c2', ''));
        $before = $this->key($service, 'custom', self::REQUEST);

        $this->assertSame($before, $this->key($service, 'custom', self::REQUEST));

        // A change to another connection leaves this one's cache alone.
        $this->store(self::connection('c1', 'hits'), self::connection('c2', 'data'));
        $this->assertSame($before, $this->key($service, 'custom', self::REQUEST));
    }

    /** RSS has no connection: its key is what it was, so the update empties no RSS cache. */
    public function testAnRssKeyIsUnchanged(): void {
        $service = $this->service();
        $this->store(self::connection('c1', 'hits'));
        $config = ['url' => 'https://example.com/feed.xml'];

        $this->assertSame(
            (new FeedResponseReader())->cacheKey('rss', $config, 'admin', null),
            $this->key($service, 'rss', $config)
        );
    }
}
