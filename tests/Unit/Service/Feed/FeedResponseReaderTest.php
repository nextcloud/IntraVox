<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Feed;

use OCA\IntraVox\Service\Feed\FeedResponseReader;
use PHPUnit\Framework\TestCase;

/**
 * The shared half of the six feed connectors.
 *
 * These were private helpers on FeedReaderService, reachable only through a
 * live HTTP call to an LMS, and therefore untested. Extracting them made them
 * testable against strings, which is most of the point.
 */
class FeedResponseReaderTest extends TestCase {
    private FeedResponseReader $reader;

    protected function setUp(): void {
        parent::setUp();
        $this->reader = new FeedResponseReader();
    }

    private function response(int $status, string $body = ''): object {
        return new class($status, $body) {
            public function __construct(private int $status, private string $body) {
            }
            public function getStatusCode(): int {
                return $this->status;
            }
            public function getBody(): string {
                return $this->body;
            }
        };
    }

    public function testSuccessfulStatusesPass(): void {
        foreach ([200, 201, 204, 299] as $status) {
            $this->reader->assertSuccessful($this->response($status));
        }
        $this->addToAssertionCount(4);
    }

    /**
     * The distinction is the point: an admin reading "Access denied (403)" knows
     * the token works and the account lacks rights, which "request failed" does
     * not tell them.
     */
    public function testEachFailureStatusKeepsItsOwnMessage(): void {
        foreach ([
            401 => 'Authentication failed (401)',
            403 => 'Access denied (403)',
            404 => 'Not found (404)',
            429 => 'Rate limited (429)',
            500 => 'Server error (500)',
            418 => 'HTTP error (418)',
        ] as $status => $expected) {
            try {
                $this->reader->assertSuccessful($this->response($status));
                $this->fail("status $status should throw");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
    }

    public function testTheContextPrefixesTheMessage(): void {
        try {
            $this->reader->assertSuccessful($this->response(404), 'SharePoint list');
            $this->fail('should throw');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('SharePoint list: ', $e->getMessage());
        }
    }

    /** A feed source is external; an unbounded body would exhaust memory. */
    public function testAnOversizedBodyIsRefusedRatherThanParsed(): void {
        $big = str_repeat('x', FeedResponseReader::MAX_RESPONSE_SIZE + 1);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/response too large/');
        $this->reader->decodeJson($this->response(200, $big));
    }

    public function testOrdinaryJsonDecodes(): void {
        $this->assertSame(
            ['items' => [1, 2]],
            $this->reader->decodeJson($this->response(200, '{"items":[1,2]}'))
        );
    }

    public function testExcerptStripsMarkupAndDecodesEntities(): void {
        $this->assertSame(
            'Hallo wereld & vrienden',
            $this->reader->excerpt('<p>Hallo <b>wereld</b> &amp; vrienden</p>')
        );
    }

    public function testExcerptTruncatesOnAWordBoundary(): void {
        $text = str_repeat('woord ', 200);
        $out = $this->reader->excerpt($text);

        $this->assertLessThanOrEqual(FeedResponseReader::EXCERPT_LENGTH + 3, mb_strlen($out));
        $this->assertStringEndsWith('...', $out);
        $this->assertStringNotContainsString('woor.', $out, 'must not cut mid-word');
    }

    /**
     * A single very long token has no space to snap back to. The 0.7 guard means
     * we accept a mid-word cut rather than truncating almost everything away.
     */
    public function testASingleLongTokenStillProducesAnExcerpt(): void {
        $out = $this->reader->excerpt(str_repeat('a', 1000));

        $this->assertSame(FeedResponseReader::EXCERPT_LENGTH + 3, mb_strlen($out));
    }

    public function testFirstImageIsFoundAndValidated(): void {
        $this->assertSame(
            'https://example.com/a.png',
            $this->reader->firstImageIn('<p>x</p><img src="https://example.com/a.png">')
        );
    }

    /**
     * The URL check is what stops a relative or javascript: source becoming an
     * image URL the proxy is then asked to sign.
     */
    public function testANonUrlImageSourceIsRefused(): void {
        $this->assertNull($this->reader->firstImageIn('<img src="/relative/a.png">'));
        $this->assertNull($this->reader->firstImageIn('<img src="javascript:alert(1)">'));
        $this->assertNull($this->reader->firstImageIn(''));
        $this->assertNull($this->reader->firstImageIn('<p>geen afbeelding</p>'));
    }

    /**
     * The shape Hugo and WordPress emit. FILTER_VALIDATE_URL refuses it, so
     * before the scheme was filled in these items reached the widget without a
     * picture the feed had actually sent. Real source: planet.kde.org.
     */
    public function testAProtocolRelativeImageSourceIsUpgradedToHttps(): void {
        $this->assertSame(
            'https://dvratil.cz/2026/09/akademy-2026/images/kmail-macos.png',
            $this->reader->firstImageIn('<img src="//dvratil.cz/2026/09/akademy-2026/images/kmail-macos.png">')
        );
    }

    /**
     * The upgrade fills in a scheme; it does not invent a host. A single slash
     * is still a path on the publisher's site, and we have no base URL here to
     * resolve it against, so it stays refused rather than becoming //-anything.
     */
    public function testASingleSlashPathIsNotTreatedAsProtocolRelative(): void {
        $this->assertNull($this->reader->firstImageIn('<img src="/images/a.png">'));
    }

    public function testDatesNormaliseToIso8601(): void {
        $this->assertStringStartsWith('2026-03-05', $this->reader->normaliseDate('2026-03-05T12:00:00Z'));
        $this->assertStringStartsWith('2026-03-05', $this->reader->normaliseDate('5 March 2026'));
    }

    /**
     * Talk and Deck timestamp in epoch seconds, and DateTime read "1757500000"
     * as the clock time 17:57:50 in the year 0000 — so every item from those
     * APIs sorted below the rest of the feed instead of at the top.
     */
    public function testEpochSecondsAreReadAsATimestamp(): void {
        foreach ([1757500000, 1700000000] as $epoch) {
            $this->assertSame($epoch, strtotime($this->reader->normaliseDate((string) $epoch)));
        }
    }

    /** A bare year is a date, not an epoch: it must not land in 1970. */
    public function testAShortNumberIsNotTreatedAsAnEpoch(): void {
        $this->assertStringStartsNotWith('1970', $this->reader->normaliseDate('2024'));
    }

    /**
     * A widget showing the time must only do so when the source gave one:
     * a date-only value becomes midnight UTC and a missing one becomes "now",
     * and neither is a clock time worth printing.
     */
    public function testOnlyARealTimeOfDayCountsAsHavingATime(): void {
        foreach (['2026-11-06T12:15:00Z', '2026-11-06T00:00:00+01:00', 'Fri, 06 Nov 2026 12:15:00 +0000', '1757500000'] as $input) {
            $this->assertTrue($this->reader->dateHasTime($input), "'$input' carries a time");
        }
        foreach (['', '2026-11-06', '6 November 2026', '2024', 'volstrekte onzin'] as $input) {
            $this->assertFalse($this->reader->dateHasTime($input), "'$input' carries no time");
        }
    }

    /** An unparseable date must not make the item disappear. */
    public function testAnUnparseableDateFallsBackToNowRatherThanFailing(): void {
        foreach (['', 'volstrekte onzin'] as $input) {
            $out = $this->reader->normaliseDate($input);
            $this->assertNotSame('', $out);
            $this->assertNotFalse(strtotime($out), "'$input' must still yield a usable date");
        }
    }

    /**
     * A feed item's link is followed by the reader's browser, so it may only be
     * a web link or a relative path. Browsers drop tabs and newlines inside a
     * URL and trim leading spaces, which is why "java\tscript:" still runs as
     * javascript: and must be refused as well.
     *
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function itemUrls(): array {
        return [
            'https' => ['https://jira.example.com/browse/KEY-1', 'https://jira.example.com/browse/KEY-1'],
            'http' => ['http://intranet.example.com/news/1', 'http://intranet.example.com/news/1'],
            'upper-case scheme' => ['HTTPS://example.com/a', 'HTTPS://example.com/a'],
            'relative path' => ['/apps/formvox/edit/12', '/apps/formvox/edit/12'],
            'relative, no slash' => ['news/12', 'news/12'],
            'surrounding spaces' => ['  https://example.com/a ', 'https://example.com/a'],
            'empty' => ['', ''],
            'null' => [null, ''],
            'array' => [['href' => '/x'], ''],
            'javascript' => ['javascript:alert(1)', ''],
            'mixed-case javascript' => ['JaVaScRiPt:alert(1)', ''],
            'javascript with a tab' => ["java\tscript:alert(1)", ''],
            'javascript with a newline' => ["java\nscript:alert(1)", ''],
            'leading space javascript' => [' javascript:alert(1)', ''],
            'data' => ['data:text/html,<script>alert(1)</script>', ''],
            'vbscript' => ['vbscript:msgbox(1)', ''],
            'mailto' => ['mailto:someone@example.com', ''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('itemUrls')]
    public function testItemLinksKeepOnlyWebSchemes(mixed $input, string $expected): void {
        $this->assertSame($expected, $this->reader->safeItemUrl($input));
    }

    /**
     * The Moodle, Canvas and Brightspace fetchers used to build their dates by
     * hand. They now pass the raw value through normaliseDate() and
     * dateHasTime() like every other source, so these are the shapes those
     * APIs send. Moodle reports "not set" as 0, which must read as "no date"
     * (now, without a time to show) rather than 1 January 1970.
     */
    public function testLmsDateShapesNormaliseAndReportTheirTime(): void {
        // Moodle: epoch seconds, cast to a string by the fetcher.
        $this->assertSame(1757500000, strtotime($this->reader->normaliseDate('1757500000')));
        $this->assertTrue($this->reader->dateHasTime('1757500000'));

        // Moodle's "not set" is 0, and a missing field arrives as ''.
        foreach (['0', ''] as $unset) {
            $out = $this->reader->normaliseDate($unset);
            $this->assertStringStartsNotWith('1970', $out, "'$unset' is not the epoch");
            $this->assertLessThan(5, abs(time() - strtotime($out)), "'$unset' falls back to now");
            $this->assertFalse($this->reader->dateHasTime($unset), "'$unset' has no time to show");
        }

        // Canvas sends Z, Brightspace adds fractional seconds: the same instant.
        foreach (['2026-11-06T14:30:00Z', '2026-11-06T14:30:00.000Z'] as $iso) {
            $out = $this->reader->normaliseDate($iso);
            $this->assertSame(strtotime('2026-11-06T14:30:00Z'), strtotime($out), "'$iso' keeps its instant");
            $this->assertTrue($this->reader->dateHasTime($iso), "'$iso' carries a time");
        }
    }

    public function testAUrlTemplateBuildsOneLinkOutOfSeveralFields(): void {
        $this->assertSame(
            '/call/a1b2c3d4#message_12345',
            $this->reader->expandUrlTemplate('/call/{token}#message_{id}', ['token' => 'a1b2c3d4', 'id' => 12345])
        );
        $this->assertSame(
            '/boards/7',
            $this->reader->expandUrlTemplate('/boards/{board.id}', ['board' => ['id' => 7]])
        );
        $this->assertSame('/apps/forms', $this->reader->expandUrlTemplate('/apps/forms', ['id' => 1]));
    }

    /**
     * A hole in the middle of the pattern would still be a link, and /call/#message_
     * goes somewhere — just not to the item the reader clicked.
     *
     * false is the one that bites in practice: it is scalar, and (string) false
     * is "", so it fills the slot with nothing unless it is refused by type.
     * Nextcloud's own OCS payloads use it freely for "no value here".
     */
    public function testATemplateWithAnUnresolvedPlaceholderYieldsNoUrl(): void {
        $template = '/call/{token}#message_{id}';

        foreach ([null, '', ['a'], false, true] as $id) {
            $item = ['token' => 'a1b2c3d4'];
            if ($id !== null) {
                $item['id'] = $id;
            }
            $this->assertSame('', $this->reader->expandUrlTemplate($template, $item), var_export($id, true));
        }
    }

    /**
     * The values come from an external API. A field may fill the slot it was
     * given; it may not add path segments or a query string to the pattern.
     */
    public function testATemplateValueIsEncodedIntoItsOwnSlot(): void {
        $this->assertSame(
            '/f/..%2F..%2Fadmin%3Fx%3D1',
            $this->reader->expandUrlTemplate('/f/{hash}', ['hash' => '../../admin?x=1'])
        );
    }

    /**
     * Encoding is not enough on its own. rawurlencode() leaves "." and ".."
     * untouched — they are unreserved characters — so a value that is nothing but
     * dots survives intact and the browser resolves it as "go up one level",
     * moving the link elsewhere on the host without adding a character the
     * encoder would have caught.
     */
    public function testATemplateValueCannotWalkUpTheUrl(): void {
        foreach (['..', '.', '...'] as $value) {
            $this->assertSame('', $this->reader->expandUrlTemplate('/call/{token}/x', ['token' => $value]), $value);
        }

        // Dots inside a longer value are just characters: slashes are encoded, so
        // the value can never break out of the one segment it was given.
        $this->assertSame('/call/a..b/x', $this->reader->expandUrlTemplate('/call/{token}/x', ['token' => 'a..b']));
    }

    /**
     * The regression that matters here: LMS feeds are personalised, so two users
     * must never share a cache entry.
     */
    public function testPersonalisedFeedsGetPerUserCacheKeys(): void {
        $config = ['url' => 'https://lms.example/api'];

        $a = $this->reader->cacheKey('moodle', $config, 'alice');
        $b = $this->reader->cacheKey('moodle', $config, 'bob');
        $anon = $this->reader->cacheKey('moodle', $config, null);

        $this->assertNotSame($a, $b, "one student's deadlines must not be served to another");
        $this->assertNotSame($a, $anon);
    }

    /** RSS is the same for everyone, so it is cached once. */
    public function testRssIsCachedOnceForEveryone(): void {
        $config = ['url' => 'https://example.com/feed.xml'];

        $this->assertSame(
            $this->reader->cacheKey('rss', $config, 'alice'),
            $this->reader->cacheKey('rss', $config, 'bob')
        );
    }

    public function testADifferentConfigIsADifferentKey(): void {
        $this->assertNotSame(
            $this->reader->cacheKey('rss', ['url' => 'https://a.example/f.xml']),
            $this->reader->cacheKey('rss', ['url' => 'https://b.example/f.xml'])
        );
    }

    /**
     * The bug this guards: libxml rejects a document whose prologue has a BOM
     * or leading whitespace, so one blank line in a WordPress theme took a whole
     * feed offline with "Could not load feed" while the feed had items.
     *
     * @dataProvider prologueNoiseProvider
     */
    public function testFeedsWithPrologueNoiseBecomeParseable(string $label, string $prefix): void {
        $feed = '<?xml version="1.0"?><rss><channel><item><title>a</title></item></channel></rss>';

        $this->assertFalse(
            @simplexml_load_string($prefix . $feed),
            "$label should be unparseable without the fix, otherwise this test proves nothing"
        );
        $this->assertNotFalse(
            @simplexml_load_string($this->reader->stripXmlPrologueNoise($prefix . $feed)),
            "$label should parse after stripping the prologue noise"
        );
    }

    public static function prologueNoiseProvider(): array {
        return [
            'leading newline'      => ['a leading newline', "\n"],
            'leading space'        => ['a leading space', ' '],
            'space, tab, newline'  => ['mixed whitespace', " \t\n"],
            'BOM then whitespace'  => ['a BOM followed by whitespace', "\xEF\xBB\xBF\n  "],
        ];
    }

    /** A clean feed must come through byte for byte. */
    public function testValidXmlIsLeftAlone(): void {
        $feed = '<?xml version="1.0"?><rss><channel><item><title>a</title></item></channel></rss>';

        $this->assertSame($feed, $this->reader->stripXmlPrologueNoise($feed));
    }

    /**
     * The fix must not turn "this is not a feed" into a silent pass: an HTML
     * error page served with status 200 should still fail to parse.
     */
    public function testHtmlErrorPagesStillFailToParse(): void {
        $html = "\n<!doctype html><html><body>Not a feed</body></html>";

        $this->assertFalse(
            @simplexml_load_string($this->reader->stripXmlPrologueNoise($html))
        );
    }

    /**
     * The cached body holds fully-formed image URLs, and those are
     * route-specific: a logged-in reader needs /apps/intravox/api/feed/image,
     * an anonymous visitor on a share needs /api/share/{token}/feed/image.
     * Sharing one cache entry meant whichever request arrived first decided
     * what the other one saw — so the images on a public share broke about
     * half the time, which is the worst kind of broken to debug.
     */
    public function testAShareGetsItsOwnCacheEntry(): void {
        $config = ['url' => 'https://example.com/feed.xml'];

        $ingelogd = $this->reader->cacheKey('rss', $config, 'alice');
        $share = $this->reader->cacheKey('rss', $config, null, 'tok123');

        $this->assertNotSame($ingelogd, $share, 'a share must not read the logged-in entry');
        $this->assertSame($share, $this->reader->cacheKey('rss', $config, null, 'tok123'), 'same share, same entry');
        $this->assertNotSame($share, $this->reader->cacheKey('rss', $config, null, 'tok456'), 'two shares are two entries');
    }

    /** No token is the old behaviour, unchanged. */
    public function testWithoutAShareTheKeyIsUnchanged(): void {
        $config = ['url' => 'https://example.com/feed.xml'];

        $this->assertSame(
            $this->reader->cacheKey('rss', $config, 'alice'),
            $this->reader->cacheKey('rss', $config, 'alice', null)
        );
        $this->assertSame(
            $this->reader->cacheKey('rss', $config, 'alice'),
            $this->reader->cacheKey('rss', $config, 'alice', '')
        );
    }
}
