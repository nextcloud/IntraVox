<?php

declare(strict_types=1);

namespace OCA\IntraVox\Service;

use OCA\IntraVox\AppInfo\Application;
use OCA\IntraVox\Service\Feed\FeedArticleStore;
use OCA\IntraVox\Service\Feed\FeedImageProxy;
use OCA\IntraVox\Service\Feed\FeedResponseReader;
use OCA\IntraVox\Service\Feed\FeedTokenResolver;
use OCA\IntraVox\Service\Sanitize\MediaSanitizer;
use OCA\IntraVox\Service\Sanitize\OutboundUrlValidator;
use OCP\Http\Client\IClientService;
use OCP\ICacheFactory;
use OCP\ICache;
use OCP\IConfig;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

/**
 * Service for fetching and normalizing external feeds.
 *
 * Supports RSS/Atom feeds and LMS APIs (Moodle, Canvas, Brightspace).
 * All sources are normalized to a common FeedItem format.
 */
class FeedReaderService {
    /** How long a cached feed counts as fresh. */
    private const CACHE_TTL = 900; // 15 minutes

    /**
     * How long a cached feed may still be served after it goes stale.
     *
     * Stale-while-revalidate. Without it, the moment an entry expires every
     * reader arriving at that page queues behind one fetch: measured, a waiting
     * request polls Redis every 100 ms for up to 5 s, so 999 concurrent readers
     * meant ~5,000 extra Redis reads and 999 PHP workers blocked for ~450 ms
     * each. Apache here allows 150 (MaxRequestWorkers), so the pool is gone and
     * the whole instance stalls — including pages with no feeds on them.
     *
     * With it, a stale entry is returned immediately (0.03 ms) and exactly one
     * request refreshes it. Readers see content up to an hour old only when the
     * source has been unreachable that long, which beats seeing an error.
     */
    private const CACHE_STALE_TTL = 3600; // 1 hour

    /**
     * How long one refresh may run before another caller may try again.
     *
     * Comfortably above HTTP_TIMEOUT so a slow source does not invite a second
     * fetch while the first is still in flight.
     */
    private const REFRESH_LOCK_TTL = 30;
    /**
     * Seconds to wait on an external source.
     *
     * Raised from 5 to 8 after measuring the dashboard's own feeds from the
     * server: newscientist.nl needed 3.3 s and amsterdamcentraal.nl 4.2 s, so
     * both sat close enough to a 5 s ceiling to fail intermittently — which is
     * why "could not load" appeared to move between feeds rather than sticking
     * to one.
     *
     * The cost of a higher ceiling is bounded elsewhere: the circuit breaker
     * takes a source out after three failures, and stale-while-revalidate means
     * a slow fetch no longer holds up readers.
     */
    private const HTTP_TIMEOUT = 8;

    /** The RSS content module, where a feed puts the article itself. */
    private const NS_CONTENT = 'http://purl.org/rss/1.0/modules/content/';

    private ?FeedTokenResolver $tokenResolver = null;
    private const MAX_ITEMS = 50;
    /**
     * Still here for the XML path, which parses with simplexml rather than
     * json_decode and therefore does not go through FeedResponseReader.
     * Same ceiling, deliberately: see FeedResponseReader::MAX_RESPONSE_SIZE.
     */
    private const MAX_RESPONSE_SIZE = 10 * 1024 * 1024; // 10 MB

    /** @var array Connection type presets with default configuration */
    public const PRESETS = [
        'moodle' => ['label' => 'Moodle', 'hasContentTypes' => true],
        'canvas' => ['label' => 'Canvas', 'hasContentTypes' => true],
        'brightspace' => ['label' => 'Brightspace', 'hasContentTypes' => true],
        'jira' => [
            'label' => 'Jira',
            'authMethod' => 'bearer',
            'customEndpoint' => '/rest/api/2/search?jql=ORDER+BY+updated+DESC&maxResults=20',
            'responseMapping' => ['items' => 'issues', 'title' => 'fields.summary', 'url' => 'key', 'excerpt' => 'fields.description', 'date' => 'fields.updated', 'author' => 'fields.assignee.displayName'],
        ],
        'confluence' => [
            'label' => 'Confluence',
            'authMethod' => 'bearer',
            'customEndpoint' => '/rest/api/content?type=page&orderby=lastmodified&limit=10&expand=history.lastUpdated',
            'responseMapping' => ['items' => 'results', 'title' => 'title', 'url' => '_links.webui', 'date' => 'history.lastUpdated.when', 'author' => 'history.lastUpdated.by.displayName'],
        ],
        'sharepoint' => [
            'label' => 'SharePoint (Graph API)',
            'authMethod' => 'client_credentials',
            'customEndpoint' => '/v1.0/sites/root/pages?$orderby=lastModifiedDateTime+desc&$top=10',
            'responseMapping' => ['items' => 'value', 'title' => 'title', 'url' => 'webUrl', 'excerpt' => 'description', 'date' => 'lastModifiedDateTime', 'image' => 'thumbnailWebUrl', 'author' => 'lastModifiedBy.user.displayName'],
        ],
        'openproject' => [
            'label' => 'OpenProject',
            'authMethod' => 'basic',
            'customEndpoint' => '/api/v3/work_packages?sortBy=[["updatedAt","desc"]]&pageSize=20',
            'responseMapping' => ['items' => '_embedded.elements', 'title' => 'subject', 'url' => '_links.self.href', 'excerpt' => 'description.raw', 'date' => 'updatedAt', 'author' => '_links.assignee.title'],
        ],
        'afas' => [
            'label' => 'AFAS',
            'authMethod' => 'bearer',
            'customEndpoint' => '/profitrestservices/connectors/',
            'responseMapping' => ['items' => 'rows', 'title' => 'Naam'],
        ],
        'topdesk' => [
            'label' => 'TOPdesk',
            'authMethod' => 'bearer',
            'customEndpoint' => '/tas/api/incidents?pageSize=20&order_by=creation_date+desc',
            'responseMapping' => ['items' => '', 'title' => 'briefDescription', 'url' => '_links.self.href', 'date' => 'creationDate', 'author' => 'caller.dynamicName'],
        ],
        'custom' => ['label' => 'Custom'],
    ];

    private ?ICache $cache = null;
    private string $acceptLanguage = 'en';

    /**
     * 100ms steps fetchFeed() may sleep waiting for the singleflight lock
     * holder. 50 = 5s, which is right when one feed IS the request.
     *
     * A batch sets it to 0: the wait is paid per feed and the feeds run in
     * series, so 20 widgets could sleep 20 x 5s without issuing one request —
     * and blocking contradicts the stale-while-revalidate design above. The
     * cost is that an uncached feed being fetched right now yields an empty
     * slot instead of content after 5s; once anything is cached,
     * CACHE_STALE_TTL covers it and FeedRefreshJob warms it.
     */
    private int $singleflightWaitSteps = 50;

    /**
     * Run $werk with the singleflight wait disabled, then restore it.
     *
     * Set and unset around one piece of work rather than left on: this is
     * instance state on a service shared by every route in the request.
     *
     * @template T
     * @param callable(): T $werk
     * @return T
     */
    public function withoutSingleflightWait(callable $werk) {
        $vorige = $this->singleflightWaitSteps;
        $this->singleflightWaitSteps = 0;
        try {
            return $werk();
        } finally {
            $this->singleflightWaitSteps = $vorige;
        }
    }

    private const MAX_IMAGE_SIZE = 5 * 1024 * 1024; // 5 MB

    public function __construct(
        private IClientService $httpClient,
        private ICacheFactory $cacheFactory,
        private IConfig $config,
        private ICrypto $crypto,
        private LoggerInterface $logger,
        private LmsTokenService $lmsTokenService,
        private LmsOAuthService $lmsOAuthService,
        private OutboundUrlValidator $urlValidator,
        private MediaSanitizer $mediaSanitizer,
        private FeedResponseReader $responses,
        private FeedImageProxy $imageProxy,
        private FeedArticleStore $articleStore,
        private ?OidcTokenBridge $oidcTokenBridge = null,
    ) {
        if ($this->cacheFactory->isAvailable()) {
            $this->cache = $this->cacheFactory->createDistributed('intravox-feeds');
        }

        // The proxy re-attaches the Moodle token server-side when it fetches a
        // file (IV-04); it needs the connection list and the token resolver,
        // both of which live here. Passed as callables so the proxy does not
        // depend back on this service.
        $this->imageProxy->setMoodleTokenLookup(
            fn (): array => $this->getConnections(),
            fn (string $id, ?string $uid): ?array => $this->tokens()->resolveToken($id, $uid),
        );
    }

    /**
     * Fetch feed items from any supported source type.
     *
     * @param string $sourceType One of: rss, moodle, canvas, brightspace
     * @param array $config Source-specific configuration
     * @param int $limit Maximum items to return
     * @param string|null $userId Current user ID for personalized feeds
     * @return array{items: array, source: string, cached: bool}
     */
    /**
     * @param string $sortBy Sort field: 'date' (default), 'title'
     * @param string $sortOrder Sort order: 'desc' (default), 'asc'
     * @param string $filterKeyword Filter items by keyword in title/excerpt (case-insensitive)
     */
    public function fetchFeed(string $sourceType, array $config, int $limit = 5, ?string $userId = null, string $sortBy = 'date', string $sortOrder = 'desc', string $filterKeyword = '', bool $forceRefresh = false): array {
        $this->acceptLanguage = $this->buildAcceptLanguage($userId);
        $limit = min(max($limit, 1), self::MAX_ITEMS);
        $cacheKey = $this->buildCacheKey($sourceType, $config, $userId);

        // Try cache first.
        //
        // An entry lives for CACHE_STALE_TTL but counts as fresh only for
        // CACHE_TTL. Past that it is still served — immediately — and one
        // request goes on to refresh it. Blocking readers behind a refetch is
        // what takes an instance down when a busy page's entry expires; see
        // CACHE_STALE_TTL.
        if ($this->cache !== null && !$forceRefresh) {
            $cached = $this->cache->get($cacheKey);
            if ($cached !== null) {
                $decoded = json_decode($cached, true);
                if ($decoded !== null) {
                    $leeftijd = time() - (int)($decoded['fetchedAt'] ?? 0);
                    $vers = $leeftijd <= self::CACHE_TTL;

                    // Stale: hand back what we have, unless we are the one
                    // request that gets to refresh it. tryAcquireRefreshLock()
                    // lets exactly one through per stale window.
                    if ($vers || !$this->tryAcquireRefreshLock($cacheKey)) {
                        $decoded['items'] = $this->filterAndSortItems($decoded['items'], $sortBy, $sortOrder, $filterKeyword);
                        $decoded['items'] = array_slice($decoded['items'], 0, $limit);
                        $decoded['cached'] = true;
                        $decoded['stale'] = !$vers;
                        return $decoded;
                    }
                    // We hold the refresh lock: fall through and fetch. The
                    // stale copy stays in place until the new one replaces it,
                    // so a failed refresh costs nobody their content.
                }
            }
        }

        // Circuit breaker: skip sources that have repeatedly failed
        $circuitKey = 'circuit_' . $cacheKey;
        if ($this->cache !== null) {
            $circuitData = $this->cache->get($circuitKey);
            if ($circuitData !== null) {
                $circuit = json_decode($circuitData, true);
                if (is_array($circuit) && ($circuit['failures'] ?? 0) >= 3) {
                    return [
                        'items' => [],
                        'source' => '',
                        'cached' => false,
                        'error' => 'Source temporarily unavailable (circuit breaker open)',
                    ];
                }
            }
        }

        // Singleflight: use a distributed lock to prevent thundering herd on cache miss.
        // Only the first request fetches; concurrent requests wait and read from cache.
        // Use a unique request ID to detect if WE set the lock (avoids non-atomic get+set race).
        $lockKey = 'lock_' . $cacheKey;
        $requestId = bin2hex(random_bytes(8));
        $acquired = false;
        if ($this->cache !== null) {
            // Set lock unconditionally, then check if our value won
            $existing = $this->cache->get($lockKey);
            if ($existing === null) {
                $this->cache->set($lockKey, $requestId, 30); // 30s lock TTL
                // Re-read to verify we won (reduces race window significantly)
                $acquired = $this->cache->get($lockKey) === $requestId;
            }

            if (!$acquired) {
                // Another request is fetching. Wait for it to populate the cache
                // — but only when this feed is the whole request. See
                // $singleflightWaitSteps for why a batch does not wait.
                for ($i = 0; $i < $this->singleflightWaitSteps; $i++) {
                    usleep(100_000); // 100ms
                    $cached = $this->cache->get($cacheKey);
                    if ($cached !== null) {
                        $decoded = json_decode($cached, true);
                        if ($decoded !== null) {
                            $decoded['items'] = $this->filterAndSortItems($decoded['items'], $sortBy, $sortOrder, $filterKeyword);
                            $decoded['items'] = array_slice($decoded['items'], 0, $limit);
                            $decoded['cached'] = true;
                            return $decoded;
                        }
                    }
                }
                // Lock holder might have failed — fall through and fetch ourselves
            }
        }

        try {
            $result = match ($sourceType) {
                'rss' => $this->fetchRss($config['url'] ?? ''),
                default => $this->fetchConnection($sourceType, $config, $userId),
            };

            // Resolve connection type for metadata enrichment
            $connectionType = 'rss';
            if ($sourceType !== 'rss') {
                $conn = $this->getConnection($config['connectionId'] ?? '');
                $connectionType = $conn['type'] ?? 'custom';
            }

            // Decode HTML entities and enrich items with connection/file type metadata
            foreach ($result['items'] as &$item) {
                foreach (['title', 'author'] as $field) {
                    if (!empty($item[$field])) {
                        $item[$field] = html_entity_decode($item[$field], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                }
                $item['connectionType'] = $item['connectionType'] ?? $connectionType;
                $item['fileType'] = $item['fileType'] ?? $this->detectFileType($item['title'] ?? '');
            }
            unset($item);

            // Move the article bodies into their own cache entries and out of
            // the list, before the list is cached. Order matters: putAll()
            // strips `contentHtml` and sets `hasArticle`, so doing this after
            // the set() below would cache the bodies twice — once per item and
            // once inside the list.
            $result['items'] = $this->articleStore->putAll($cacheKey, $result['items']);

            // Cache the full unfiltered result
            if ($this->cache !== null) {
                // Stored with the stale ceiling; freshness is decided on read
                // from fetchedAt, not by letting the entry vanish.
                $result['fetchedAt'] = time();
                $this->cache->set($cacheKey, json_encode($result), self::CACHE_STALE_TTL);
                $this->cache->remove($lockKey);
                $this->cache->remove($circuitKey); // Reset circuit breaker on success
            }

            // Apply filter and sort after caching (so cache contains all items)
            $result['items'] = $this->filterAndSortItems($result['items'], $sortBy, $sortOrder, $filterKeyword);
            $result['items'] = array_slice($result['items'], 0, $limit);
            $result['cached'] = false;
            return $result;
        } catch (\Exception $e) {
            // Release singleflight lock on failure so other requests can retry
            if ($this->cache !== null) {
                $this->cache->remove($lockKey);

                // Record failure for circuit breaker
                $circuitData = $this->cache->get($circuitKey);
                $circuit = $circuitData !== null ? json_decode($circuitData, true) : [];
                $failures = ($circuit['failures'] ?? 0) + 1;
                $this->cache->set($circuitKey, json_encode(['failures' => $failures]), 300); // 5 min cooldown
            }
            $this->logger->error('IntraVox: Feed fetch failed', [
                'sourceType' => $sourceType,
                'error' => $e->getMessage(),
            ]);
            return [
                'items' => [],
                'source' => '',
                'cached' => false,
                // Return a fixed generic string rather than the raw exception text:
                // the underlying validator's distinct messages would otherwise reveal
                // whether a host resolves and how, so the detail stays in the log
                // above only.
                'error' => 'Failed to fetch feed',
            ];
        }
    }

    /**
     * Filter items by keyword and sort by field/order.
     */
    private function filterAndSortItems(array $items, string $sortBy, string $sortOrder, string $filterKeyword): array {
        // Every list this service returns passes through here, fresh or from
        // the cache, so this is where an item's link is held to http(s) or a
        // relative path. Doing it at fetch time would leave lists cached before
        // the check unchecked until they expire.
        foreach ($items as &$item) {
            if (is_array($item)) {
                $item['url'] = $this->responses->safeItemUrl($item['url'] ?? '');
            }
        }
        unset($item);

        // Filter by keyword (case-insensitive search in title + excerpt)
        if ($filterKeyword !== '') {
            $keyword = mb_strtolower($filterKeyword);
            $items = array_values(array_filter($items, function ($item) use ($keyword) {
                $title = mb_strtolower($item['title'] ?? '');
                $excerpt = mb_strtolower($item['excerpt'] ?? '');
                $author = mb_strtolower($item['author'] ?? '');
                return str_contains($title, $keyword) || str_contains($excerpt, $keyword) || str_contains($author, $keyword);
            }));
        }

        // Sort
        usort($items, function ($a, $b) use ($sortBy, $sortOrder) {
            if ($sortBy === 'title') {
                $cmp = strcasecmp($a['title'] ?? '', $b['title'] ?? '');
            } else {
                // Default: sort by date
                $cmp = strtotime($a['date'] ?? '0') - strtotime($b['date'] ?? '0');
            }
            return $sortOrder === 'asc' ? $cmp : -$cmp;
        });

        return $items;
    }

    /**
     * Route a connection-based feed request to the appropriate fetch strategy.
     * LMS types (moodle, canvas, brightspace) use dedicated logic.
     * All other types use the generic REST API approach.
     */
    private function fetchConnection(string $sourceType, array $config, ?string $userId): array {
        $connectionId = $config['connectionId'] ?? '';

        // Check if connection exists at all (including inactive)
        $connectionAny = $this->getConnection($connectionId, true);
        if ($connectionAny === null) {
            throw new \RuntimeException('Connection not found');
        }

        // Check if connection is active
        $connection = $this->getConnection($connectionId);
        if ($connection === null) {
            throw new \RuntimeException('Connection is inactive');
        }

        $connectionType = $connection['type'] ?? 'custom';

        return match ($connectionType) {
            'moodle' => $this->fetchMoodle($config, $userId),
            'canvas' => $this->fetchCanvas($config, $userId),
            'brightspace' => $this->fetchBrightspace($config, $userId),
            'sharepoint' => $this->fetchSharePoint($config, $userId),
            default => $this->fetchGenericRestApi($config, $userId),
        };
    }

    /**
     * Make a POST request to Moodle's web service API.
     * Uses POST body for the token instead of URL query string to prevent token leakage in logs.
     */
    private function moodlePost($client, string $baseUrl, string $token, string $wsfunction, array $extraParams = []) {
        $params = array_merge([
            'wstoken' => $token,
            'moodlewsrestformat' => 'json',
            'wsfunction' => $wsfunction,
        ], $extraParams);

        return $client->post($baseUrl . '/webservice/rest/server.php', [
            'timeout' => self::HTTP_TIMEOUT,
            'body' => $params,
            'headers' => ['Accept-Language' => $this->acceptLanguage],
        ]);
    }

    /**
     * Convert a Moodle pluginfile URL to a webservice-accessible one.
     *
     * Moodle's /pluginfile.php requires session auth; /webservice/pluginfile.php
     * accepts a token instead. That token is NOT appended here: the result is
     * handed to the image proxy, which signs it and puts the whole URL in a
     * query parameter that the browser receives. A token in this string would
     * therefore be readable by every visitor of the page, in the page source,
     * in browser history and in any intermediate access log — and for a Moodle
     * connection configured with an admin webservice token, that is a leak of
     * administrator rights on the LMS.
     *
     * The token is attached server-side instead, in {@see attachMoodleToken()},
     * at the moment the proxy fetches the file. It never leaves the server.
     */
    private function moodleFileUrl(?string $url, string $baseUrl, string $token): ?string {
        if ($url === null) {
            return null;
        }
        if (str_contains($url, '/pluginfile.php/')) {
            $url = str_replace('/pluginfile.php/', '/webservice/pluginfile.php/', $url);
        }
        return $url;
    }

    /**
     * Safely decrypt the admin token from a connection config.
     */
    /**
     * Sanitize a course/org unit ID. Returns null if empty or invalid.
     */
    /**
     * Fetch available courses for a connection, using the current user's token.
     *
     * @return array{courses: array<array{id: string, name: string}>}
     */
    /**
     * The article body behind one item of a feed.
     *
     * Takes the same arguments that produced the list, so the caller cannot
     * reach an article belonging to a feed it did not ask for: the cache key is
     * derived here, from this feed and this user, exactly as it was on the way
     * in. Passing the key itself would let a caller name someone else's.
     *
     * Null when there is nothing to show — the entry expired with its feed, or
     * the item never carried a body. Callers render the link instead.
     */
    public function fetchArticle(string $sourceType, array $config, string $itemId, ?string $userId = null): ?string {
        return $this->articleStore->get(
            $this->buildCacheKey($sourceType, $config, $userId),
            $itemId
        );
    }

    public function getCourses(string $connectionId, ?string $userId): array {
        $connection = $this->getConnection($connectionId);
        if ($connection === null) {
            throw new \RuntimeException('Connection not found');
        }

        // Only use the user's personal token for course listing — never admin token.
        // This ensures users only see courses they have access to.
        if ($userId === null) {
            return ['courses' => []];
        }

        $userToken = $this->lmsTokenService->getUserToken($userId, $connectionId);
        if ($userToken === null) {
            return ['courses' => []];
        }

        $token = $userToken['access_token'];
        $baseUrl = rtrim($connection['baseUrl'], '/');
        $type = $connection['type'] ?? '';

        try {
            return match ($type) {
                'canvas' => $this->getCanvasCourses($baseUrl, $token),
                'moodle' => $this->getMoodleCourses($baseUrl, $token),
                'brightspace' => $this->getBrightspaceCourses($baseUrl, $token),
                default => ['courses' => []],
            };
        } catch (\Exception $e) {
            $this->logger->warning('IntraVox: Failed to fetch courses', [
                'connectionId' => $connectionId,
                'type' => $type,
            ]);
            return ['courses' => []];
        }
    }

    private function getCanvasCourses(string $baseUrl, string $token): array {
        $client = $this->httpClient->newClient();
        $response = $client->get($baseUrl . '/api/v1/courses?' . http_build_query([
            'per_page' => 100,
            'enrollment_state' => 'active',
        ]), [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
        ]);

        $data = json_decode($response->getBody(), true);
        if (!is_array($data)) {
            return ['courses' => []];
        }

        $courses = [];
        foreach ($data as $course) {
            if (isset($course['id'])) {
                $courses[] = [
                    'id' => (string)$course['id'],
                    'name' => $course['name'] ?? $course['course_code'] ?? 'Course ' . $course['id'],
                ];
            }
        }

        usort($courses, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return ['courses' => $courses];
    }

    private function getMoodleCourses(string $baseUrl, string $token): array {
        $client = $this->httpClient->newClient();
        $response = $this->moodlePost($client, $baseUrl, $token, 'core_course_get_courses');

        $data = json_decode($response->getBody(), true);
        if (!is_array($data) || isset($data['exception'])) {
            return ['courses' => []];
        }

        $courses = [];
        foreach ($data as $course) {
            // Skip Moodle's site-level course (id=1)
            if (($course['id'] ?? 0) <= 1) {
                continue;
            }
            $courses[] = [
                'id' => (string)$course['id'],
                'name' => $course['fullname'] ?? $course['shortname'] ?? 'Course ' . $course['id'],
            ];
        }

        usort($courses, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return ['courses' => $courses];
    }

    /**
     * Get available forums for a Moodle course.
     */
    public function getMoodleForums(string $connectionId, string $courseId): array {
        $connection = $this->getConnection($connectionId);
        if ($connection === null) {
            return ['forums' => []];
        }

        $baseUrl = rtrim($connection['baseUrl'], '/');
        try {
            $token = !empty($connection['token']) ? $this->crypto->decrypt($connection['token']) : '';
        } catch (\Exception $e) {
            return ['forums' => []];
        }

        $client = $this->httpClient->newClient();
        $response = $this->moodlePost($client, $baseUrl, $token, 'mod_forum_get_forums_by_courses', [
            'courseids[0]' => $courseId,
        ]);

        $data = json_decode($response->getBody(), true);
        if (!is_array($data) || isset($data['exception'])) {
            return ['forums' => []];
        }

        $forums = [];
        foreach ($data as $forum) {
            $forums[] = [
                'id' => (string)($forum['id'] ?? ''),
                'name' => $forum['name'] ?? 'Forum',
            ];
        }

        usort($forums, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return ['forums' => $forums];
    }

    private function getBrightspaceCourses(string $baseUrl, string $token): array {
        $client = $this->httpClient->newClient();
        $response = $client->get($baseUrl . '/d2l/api/lp/1.43/enrollments/myenrollments/?' . http_build_query([
            'isActive' => 'true',
            'pageSize' => 100,
        ]), [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
        ]);

        $data = json_decode($response->getBody(), true);
        $enrollments = $data['Items'] ?? [];
        if (!is_array($enrollments)) {
            return ['courses' => []];
        }

        $courses = [];
        foreach ($enrollments as $enrollment) {
            $orgUnit = $enrollment['OrgUnit'] ?? [];
            $orgUnitId = $orgUnit['Id'] ?? '';
            if (empty($orgUnitId)) {
                continue;
            }
            $courses[] = [
                'id' => (string)$orgUnitId,
                'name' => $orgUnit['Name'] ?? 'Course ' . $orgUnitId,
            ];
        }

        usort($courses, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return ['courses' => $courses];
    }

    private function sanitizeCourseId(?string $courseId): ?string {
        if (empty($courseId)) {
            return null;
        }
        // Only allow alphanumeric, underscore, hyphen (max 64 chars)
        if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $courseId)) {
            $this->logger->warning('IntraVox: Invalid courseId rejected', ['courseId' => substr($courseId, 0, 20)]);
            return null;
        }
        return $courseId;
    }



    /**
     * Fetch and parse an RSS or Atom feed.
     */
    private function fetchRss(string $url): array {
        if (empty($url)) {
            throw new \InvalidArgumentException('Feed URL is required');
        }
        $this->validateUrl($url);

        $client = $this->httpClient->newClient();
        $response = $client->get($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => [
                'Accept' => 'application/rss+xml, application/atom+xml, application/xml, text/xml',
                'Accept-Language' => $this->acceptLanguage,
                'User-Agent' => 'IntraVox/1.0 (Nextcloud Feed Reader)',
            ],
        ]);
        $this->validateHttpResponse($response, 'RSS feed');

        $body = $response->getBody();
        if (strlen($body) > self::MAX_RESPONSE_SIZE) {
            throw new \RuntimeException('Feed response too large');
        }

        // A BOM or a stray newline before the XML declaration makes libxml
        // reject the whole document, so one blank line in a publisher's theme
        // takes a working feed offline (PR #37).
        $body = $this->responses->stripXmlPrologueNoise($body);

        $xml = @simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        if ($xml === false) {
            throw new \RuntimeException('Failed to parse feed XML');
        }

        return $this->parseXmlFeed($xml);
    }

    /**
     * Parse RSS 2.0 or Atom feed XML into normalized items.
     */
    private function parseXmlFeed(\SimpleXMLElement $xml): array {
        $items = [];
        $source = '';
        $feedImage = null;

        // Detect feed type and parse accordingly
        if (isset($xml->channel)) {
            // RSS 2.0
            $source = (string)($xml->channel->title ?? '');
            foreach ($xml->channel->item as $item) {
                $items[] = $this->normalizeRssItem($item);
            }

            // Extract feed-level image
            if (isset($xml->channel->image->url)) {
                $feedImage = (string)$xml->channel->image->url;
            }
            if ($feedImage === null) {
                $itunes = $xml->channel->children('itunes', true);
                if (isset($itunes->image) && isset($itunes->image['href'])) {
                    $feedImage = (string)$itunes->image['href'];
                }
            }
        } elseif ($xml->getName() === 'feed') {
            // Atom
            $source = (string)($xml->title ?? '');
            foreach ($xml->entry as $entry) {
                $items[] = $this->normalizeAtomEntry($entry);
            }

            // Extract feed-level image
            if (isset($xml->icon)) {
                $feedImage = (string)$xml->icon;
            } elseif (isset($xml->logo)) {
                $feedImage = (string)$xml->logo;
            }
        } else {
            throw new \RuntimeException('Unrecognized feed format');
        }

        // Sort by date descending
        usort($items, fn($a, $b) => strtotime($b['date']) - strtotime($a['date']));

        return [
            'items' => array_slice($items, 0, self::MAX_ITEMS),
            'source' => $source,
            'feedImage' => $this->imageProxy->proxyImageUrl($feedImage),
        ];
    }

    private function normalizeRssItem(\SimpleXMLElement $item): array {
        // content:encoded holds the article, description only a teaser, so the
        // first wins — 384 bytes against 12,577 on nextcloud.com/feed. Atom
        // already read content before summary; this brings RSS in line, and
        // gives extractImageFromHtml() the article body to look in.
        // Matched by URI: children('content', true) resolves the prefix, which
        // a feed is free to choose. See RssContentSelectionTest.
        $encoded = (string)($item->children(self::NS_CONTENT)->encoded ?? '');
        $content = $encoded !== '' ? $encoded : (string)($item->description ?? '');

        // Try to extract image from content or enclosure
        $image = null;
        if (isset($item->enclosure) && str_starts_with((string)$item->enclosure['type'], 'image/')) {
            $image = (string)$item->enclosure['url'];
        }
        if ($image === null) {
            $image = $this->extractImageFromHtml($content);
        }

        // Try media:content namespace
        if ($image === null) {
            $media = $item->children('media', true);
            if (isset($media->content) && isset($media->content['url'])) {
                $image = (string)$media->content['url'];
            }
            if ($image === null && isset($media->thumbnail) && isset($media->thumbnail['url'])) {
                $image = (string)$media->thumbnail['url'];
            }
        }

        return [
            'id' => (string)($item->guid ?? $item->link ?? md5((string)$item->title)),
            'title' => (string)($item->title ?? ''),
            'url' => (string)($item->link ?? ''),
            'excerpt' => $this->sanitizeExcerpt($content),
            // The article as the feed sent it. Stripped from the list and
            // moved into its own cache entry by FeedArticleStore::putAll();
            // it is here only because this is where the text is parsed.
            'contentHtml' => $content,
            'image' => $this->imageProxy->proxyImageUrl($image),
            ...$this->dateFields((string)($item->pubDate ?? '')),
            'source' => '',
            'author' => (string)($item->author ?? $item->children('dc', true)->creator ?? ''),
        ];
    }

    private function normalizeAtomEntry(\SimpleXMLElement $entry): array {
        // Find the best link
        $url = '';
        foreach ($entry->link as $link) {
            $rel = (string)($link['rel'] ?? 'alternate');
            if ($rel === 'alternate' || $rel === '') {
                $url = (string)$link['href'];
                break;
            }
        }
        if (empty($url) && isset($entry->link['href'])) {
            $url = (string)$entry->link['href'];
        }

        $content = (string)($entry->content ?? $entry->summary ?? '');
        $image = $this->extractImageFromHtml($content);

        return [
            'id' => (string)($entry->id ?? $url ?? md5((string)$entry->title)),
            'title' => (string)($entry->title ?? ''),
            'url' => $url,
            'excerpt' => $this->sanitizeExcerpt($content),
            // The article as the feed sent it. Stripped from the list and
            // moved into its own cache entry by FeedArticleStore::putAll();
            // it is here only because this is where the text is parsed.
            'contentHtml' => $content,
            'image' => $this->imageProxy->proxyImageUrl($image),
            ...$this->dateFields((string)($entry->updated ?? $entry->published ?? '')),
            'source' => '',
            'author' => (string)($entry->author->name ?? ''),
        ];
    }

    /**
     * Fetch personalized data from Moodle REST API.
     *
     * Supports content types: news (default), my-courses, deadlines.
     */
    private function fetchMoodle(array $config, ?string $userId = null): array {
        $connectionId = $config['connectionId'] ?? '';
        $connection = $this->getConnection($connectionId);
        if ($connection === null) {
            throw new \RuntimeException('LMS connection not found');
        }

        $baseUrl = rtrim($connection['baseUrl'], '/');
        $this->validateUrl($baseUrl);
        $resolved = $this->tokens()->resolveToken($connectionId, $userId);
        if ($resolved === null) {
            throw new \RuntimeException('No Moodle token available. Please connect your account.');
        }
        $token = $resolved['token'];
        $courseId = $this->sanitizeCourseId($config['courseId'] ?? null);

        $client = $this->httpClient->newClient();
        $contentType = $config['contentType'] ?? 'news';

        $moodleForumId = $config['moodleForumId'] ?? null;
        if ($moodleForumId !== null && !preg_match('/^[0-9]{1,10}$/', (string)$moodleForumId)) {
            $moodleForumId = null;
        }

        return match ($contentType) {
            'courses', 'my-courses' => $this->fetchMoodleCourses($client, $baseUrl, $token, $connection),
            'assignments' => $this->fetchMoodleAssignments($client, $baseUrl, $token, $connection, $courseId),
            'deadlines' => $this->fetchMoodleDeadlines($client, $baseUrl, $token, $connection),
            default => $this->fetchMoodleNews($client, $baseUrl, $token, $connection, $courseId, $moodleForumId),
        };
    }

    /**
     * Fetch news/forum discussions from Moodle.
     */
    private function fetchMoodleNews($client, string $baseUrl, string $token, array $connection, ?string $courseId, ?string $moodleForumId = null): array {
        $items = [];

        if ($courseId) {
            if ($moodleForumId) {
                // Fetch discussions from a specific forum
                $items = $this->fetchMoodleForumDiscussions($client, $baseUrl, $token, (int)$moodleForumId);
            } else {
                // Fetch forum discussions for a specific course (all forums)
                $response = $this->moodlePost($client, $baseUrl, $token, 'mod_forum_get_forums_by_courses', [
                    'courseids[0]' => $courseId,
                ]);

                $forums = json_decode($response->getBody(), true);
                if (is_array($forums) && !isset($forums['exception'])) {
                    foreach (array_slice($forums, 0, 3) as $forum) {
                        $discussionItems = $this->fetchMoodleForumDiscussions($client, $baseUrl, $token, (int)$forum['id']);
                        $items = array_merge($items, $discussionItems);
                    }
                }
            }
        } else {
            // Fetch site-level courses
            $response = $this->moodlePost($client, $baseUrl, $token, 'core_course_get_courses_by_field');
            $data = json_decode($response->getBody(), true);
            $courses = $data['courses'] ?? [];
            if (is_array($courses) && !isset($data['exception'])) {
                foreach (array_slice($courses, 0, self::MAX_ITEMS) as $course) {
                    $image = $course['overviewfiles'][0]['fileurl'] ?? $course['courseimage'] ?? null;
                    $items[] = [
                        'id' => 'moodle-course-' . $course['id'],
                        'title' => $course['fullname'] ?? $course['shortname'] ?? '',
                        'url' => $baseUrl . '/course/view.php?id=' . $course['id'],
                        'excerpt' => $this->sanitizeExcerpt($course['summary'] ?? ''),
                        'image' => $this->imageProxy->proxyImageUrl($this->moodleFileUrl($image, $baseUrl, $token)),
                        ...$this->dateFields((string) ($course['timemodified'] ?? '')),
                        'source' => $connection['name'] ?? 'Moodle',
                        'author' => null,
                    ];
                }
            }
        }

        usort($items, fn($a, $b) => strtotime($b['date']) - strtotime($a['date']));

        return [
            'items' => array_slice($items, 0, self::MAX_ITEMS),
            'source' => $connection['name'] ?? 'Moodle',
        ];
    }

    /**
     * Fetch available courses from Moodle (organizational catalog view).
     */
    private function fetchMoodleCourses($client, string $baseUrl, string $token, array $connection): array {
        // Get user ID via site info first
        $siteResponse = $this->moodlePost($client, $baseUrl, $token, 'core_webservice_get_site_info');
        $siteInfo = json_decode($siteResponse->getBody(), true);
        $moodleUserId = $siteInfo['userid'] ?? null;

        if ($moodleUserId === null) {
            return ['items' => [], 'source' => $connection['name'] ?? 'Moodle'];
        }

        $response = $this->moodlePost($client, $baseUrl, $token, 'core_enrol_get_users_courses', [
            'userid' => $moodleUserId,
        ]);

        $courses = json_decode($response->getBody(), true);
        if (!is_array($courses) || isset($courses['exception'])) {
            return ['items' => [], 'source' => $connection['name'] ?? 'Moodle'];
        }

        $items = [];
        foreach ($courses as $course) {
            $courseId = $course['id'] ?? 0;
            if ($courseId <= 1) {
                continue; // Skip Moodle's site-level course
            }

            $items[] = [
                'id' => 'moodle-course-' . $courseId,
                'title' => $course['fullname'] ?? $course['shortname'] ?? '',
                'url' => $baseUrl . '/course/view.php?id=' . $courseId,
                'excerpt' => $course['shortname'] ?? '',
                'image' => $this->imageProxy->proxyImageUrl($this->moodleFileUrl($course['overviewfiles'][0]['fileurl'] ?? $course['courseimage'] ?? null, $baseUrl, $token)),
                ...$this->dateFields((string) ($course['startdate'] ?? '')),
                'source' => $connection['name'] ?? 'Moodle',
                'author' => null,
            ];
        }

        return [
            'items' => $items,
            'source' => $connection['name'] ?? 'Moodle',
        ];
    }

    /**
     * Fetch upcoming calendar events/deadlines from Moodle.
     */
    private function fetchMoodleDeadlines($client, string $baseUrl, string $token, array $connection): array {
        $response = $this->moodlePost($client, $baseUrl, $token, 'core_calendar_get_calendar_upcoming_view');

        $data = json_decode($response->getBody(), true);
        $events = $data['events'] ?? [];
        if (!is_array($events)) {
            return ['items' => [], 'source' => $connection['name'] ?? 'Moodle'];
        }

        $items = [];
        foreach ($events as $event) {
            $eventId = $event['id'] ?? '';
            if (empty($eventId)) {
                continue;
            }

            $items[] = [
                'id' => 'moodle-deadline-' . $eventId,
                'title' => $event['name'] ?? '',
                'url' => $event['url'] ?? ($baseUrl . '/calendar/view.php?id=' . $eventId),
                'excerpt' => $this->sanitizeExcerpt($event['description'] ?? ''),
                'image' => null,
                ...$this->dateFields((string) ($event['timestart'] ?? '')),
                'source' => $event['course']['fullname'] ?? $connection['name'] ?? 'Moodle',
                'author' => null,
            ];
        }

        // Sort by date (earliest deadline first)
        usort($items, fn($a, $b) => strtotime($a['date']) - strtotime($b['date']));

        return [
            'items' => $items,
            'source' => $connection['name'] ?? 'Moodle',
        ];
    }

    /**
     * Fetch assignments overview from Moodle (organizational — shows what assignments exist, not personal submissions).
     */
    private function fetchMoodleAssignments($client, string $baseUrl, string $token, array $connection, ?string $courseId): array {
        $params = [];
        if ($courseId) {
            $params['courseids[0]'] = $courseId;
        }

        $response = $this->moodlePost($client, $baseUrl, $token, 'mod_assign_get_assignments', $params);
        $data = json_decode($response->getBody(), true);

        if (!is_array($data) || isset($data['exception'])) {
            return ['items' => [], 'source' => $connection['name'] ?? 'Moodle'];
        }

        $items = [];
        foreach ($data['courses'] ?? [] as $course) {
            $courseName = $course['fullname'] ?? '';
            foreach ($course['assignments'] ?? [] as $assignment) {
                $items[] = [
                    'id' => 'moodle-assign-' . ($assignment['id'] ?? ''),
                    'title' => $assignment['name'] ?? '',
                    'url' => $baseUrl . '/mod/assign/view.php?id=' . ($assignment['cmid'] ?? $assignment['id'] ?? ''),
                    'excerpt' => $this->sanitizeExcerpt($assignment['intro'] ?? ''),
                    'image' => null,
                    ...$this->dateFields((string) (isset($assignment['duedate']) && $assignment['duedate'] > 0
                        ? $assignment['duedate']
                        : ($assignment['timemodified'] ?? ''))),
                    'source' => $courseName ?: ($connection['name'] ?? 'Moodle'),
                    'author' => null,
                ];
            }
        }

        usort($items, fn($a, $b) => strtotime($b['date']) - strtotime($a['date']));

        return [
            'items' => array_slice($items, 0, self::MAX_ITEMS),
            'source' => $connection['name'] ?? 'Moodle',
        ];
    }

    private function fetchMoodleForumDiscussions($client, string $baseUrl, string $token, int $forumId): array {
        $response = $this->moodlePost($client, $baseUrl, $token, 'mod_forum_get_forum_discussions', [
            'forumid' => $forumId,
            'sortorder' => -1,
            'perpage' => 10,
        ]);

        $data = json_decode($response->getBody(), true);
        if (!is_array($data) || isset($data['exception']) || !isset($data['discussions'])) {
            return [];
        }

        $items = [];
        foreach ($data['discussions'] as $discussion) {
            $items[] = [
                'id' => 'moodle-discussion-' . $discussion['discussion'],
                'title' => $discussion['name'] ?? $discussion['subject'] ?? '',
                'url' => $baseUrl . '/mod/forum/discuss.php?d=' . $discussion['discussion'],
                'excerpt' => $this->sanitizeExcerpt($discussion['message'] ?? ''),
                'image' => $this->imageProxy->proxyImageUrl($this->extractImageFromHtml($discussion['message'] ?? '')),
                ...$this->dateFields((string) ($discussion['timemodified'] ?? $discussion['created'] ?? '')),
                'source' => $discussion['forum'] ?? 'Moodle',
                'author' => ($discussion['userfullname'] ?? null),
            ];
        }

        return $items;
    }

    /**
     * Fetch personalized data from Canvas REST API.
     *
     * Supports content types: news (default), my-courses, deadlines.
     */
    private function fetchCanvas(array $config, ?string $userId = null): array {
        $connectionId = $config['connectionId'] ?? '';
        $connection = $this->getConnection($connectionId);
        if ($connection === null) {
            throw new \RuntimeException('LMS connection not found');
        }

        $baseUrl = rtrim($connection['baseUrl'], '/');
        $this->validateUrl($baseUrl);
        $resolved = $this->tokens()->resolveToken($connectionId, $userId);
        if ($resolved === null) {
            throw new \RuntimeException('No Canvas token available. Please connect your account.');
        }
        $token = $resolved['token'];
        $courseId = $this->sanitizeCourseId($config['courseId'] ?? null);

        $client = $this->httpClient->newClient();
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
            'Accept-Language' => $this->acceptLanguage,
        ];

        $contentType = $config['contentType'] ?? 'news';

        return match ($contentType) {
            'my-courses' => $this->fetchCanvasMyCourses($client, $headers, $baseUrl, $connection),
            'deadlines' => $this->fetchCanvasDeadlines($client, $headers, $baseUrl, $connection),
            default => $this->fetchCanvasNews($client, $headers, $baseUrl, $connection, $courseId),
        };
    }

    /**
     * Fetch announcements from Canvas.
     */
    private function fetchCanvasNews($client, array $headers, string $baseUrl, array $connection, ?string $courseId): array {
        if ($courseId) {
            $contextCodes = ['course_' . $courseId];
        } else {
            // Canvas requires context_codes — fetch the user's courses first
            $coursesUrl = $baseUrl . '/api/v1/courses?' . http_build_query([
                'per_page' => 50,
                'enrollment_state' => 'active',
            ]);
            $coursesResponse = $client->get($coursesUrl, [
                'timeout' => self::HTTP_TIMEOUT,
                'headers' => $headers,
            ]);
            $courses = json_decode($coursesResponse->getBody(), true);
            if (!is_array($courses) || empty($courses)) {
                return ['items' => [], 'source' => $connection['name'] ?? 'Canvas'];
            }
            $contextCodes = array_map(fn($c) => 'course_' . $c['id'], $courses);
        }

        // Build URL with multiple context_codes[]
        $params = ['per_page' => self::MAX_ITEMS];
        $query = http_build_query($params);
        foreach ($contextCodes as $code) {
            $query .= '&' . urlencode('context_codes[]') . '=' . urlencode($code);
        }
        $url = $baseUrl . '/api/v1/announcements?' . $query;

        $response = $client->get($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
        ]);

        $announcements = json_decode($response->getBody(), true);
        if (!is_array($announcements)) {
            return ['items' => [], 'source' => $connection['name'] ?? 'Canvas'];
        }

        $items = [];
        foreach ($announcements as $announcement) {
            $items[] = [
                'id' => 'canvas-' . ($announcement['id'] ?? md5($announcement['title'] ?? '')),
                'title' => $announcement['title'] ?? '',
                'url' => $announcement['html_url'] ?? '',
                'excerpt' => $this->sanitizeExcerpt($announcement['message'] ?? ''),
                'image' => $this->imageProxy->proxyImageUrl($this->extractImageFromHtml($announcement['message'] ?? '')),
                ...$this->dateFields((string) ($announcement['posted_at'] ?? $announcement['created_at'] ?? '')),
                'source' => $connection['name'] ?? 'Canvas',
                'author' => $announcement['author']['display_name'] ?? null,
            ];
        }

        return [
            'items' => $items,
            'source' => $connection['name'] ?? 'Canvas',
        ];
    }

    /**
     * Fetch the current user's enrolled courses from Canvas.
     */
    private function fetchCanvasMyCourses($client, array $headers, string $baseUrl, array $connection): array {
        $query = http_build_query([
            'enrollment_state' => 'active',
            'per_page' => self::MAX_ITEMS,
        ]) . '&' . urlencode('include[]') . '=course_image';
        $url = $baseUrl . '/api/v1/courses?' . $query;

        $response = $client->get($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
        ]);

        $courses = json_decode($response->getBody(), true);
        if (!is_array($courses)) {
            return ['items' => [], 'source' => $connection['name'] ?? 'Canvas'];
        }

        $items = [];
        foreach ($courses as $course) {
            $courseId = $course['id'] ?? '';
            if (empty($courseId)) {
                continue;
            }

            $items[] = [
                'id' => 'canvas-course-' . $courseId,
                'title' => $course['name'] ?? '',
                'url' => $baseUrl . '/courses/' . $courseId,
                'excerpt' => $course['course_code'] ?? '',
                'image' => $this->imageProxy->proxyImageUrl($course['image_download_url'] ?? null),
                ...$this->dateFields((string) ($course['created_at'] ?? '')),
                'source' => $connection['name'] ?? 'Canvas',
                'author' => null,
            ];
        }

        return [
            'items' => $items,
            'source' => $connection['name'] ?? 'Canvas',
        ];
    }

    /**
     * Fetch upcoming assignment deadlines from Canvas.
     */
    private function fetchCanvasDeadlines($client, array $headers, string $baseUrl, array $connection): array {
        $now = new \DateTime('now', new \DateTimeZone('UTC'));
        $end = (clone $now)->modify('+30 days');

        // Canvas calendar_events requires context_codes — fetch courses first
        $coursesUrl = $baseUrl . '/api/v1/courses?' . http_build_query([
            'per_page' => 50,
            'enrollment_state' => 'active',
        ]);
        $coursesResponse = $client->get($coursesUrl, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
        ]);
        $courses = json_decode($coursesResponse->getBody(), true);
        if (!is_array($courses) || empty($courses)) {
            return ['items' => [], 'source' => $connection['name'] ?? 'Canvas'];
        }

        $params = [
            'type' => 'assignment',
            'start_date' => $now->format('Y-m-d'),
            'end_date' => $end->format('Y-m-d'),
            'per_page' => self::MAX_ITEMS,
        ];
        $query = http_build_query($params);
        foreach ($courses as $course) {
            $query .= '&' . urlencode('context_codes[]') . '=' . urlencode('course_' . $course['id']);
        }
        $url = $baseUrl . '/api/v1/calendar_events?' . $query;

        $response = $client->get($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
        ]);

        $events = json_decode($response->getBody(), true);
        if (!is_array($events)) {
            return ['items' => [], 'source' => $connection['name'] ?? 'Canvas'];
        }

        $items = [];
        foreach ($events as $event) {
            $eventId = $event['id'] ?? '';
            if (empty($eventId)) {
                continue;
            }

            $items[] = [
                'id' => 'canvas-deadline-' . $eventId,
                'title' => $event['title'] ?? '',
                'url' => $event['html_url'] ?? '',
                'excerpt' => $this->sanitizeExcerpt($event['description'] ?? ''),
                'image' => null,
                ...$this->dateFields((string) ($event['end_at'] ?? $event['start_at'] ?? '')),
                'source' => $connection['name'] ?? 'Canvas',
                'author' => null,
            ];
        }

        // Sort by date (earliest deadline first)
        usort($items, fn($a, $b) => strtotime($a['date']) - strtotime($b['date']));

        return [
            'items' => $items,
            'source' => $connection['name'] ?? 'Canvas',
        ];
    }

    /**
     * Fetch personalized data from Brightspace REST API.
     *
     * Supports content types: news (default), my-courses, deadlines.
     */
    private function fetchBrightspace(array $config, ?string $userId = null): array {
        $connectionId = $config['connectionId'] ?? '';
        $connection = $this->getConnection($connectionId);
        if ($connection === null) {
            throw new \RuntimeException('LMS connection not found');
        }

        $baseUrl = rtrim($connection['baseUrl'], '/');
        $this->validateUrl($baseUrl);
        $resolved = $this->tokens()->resolveToken($connectionId, $userId);
        if ($resolved === null) {
            throw new \RuntimeException('No Brightspace token available. Please connect your account.');
        }
        $token = $resolved['token'];
        $courseId = $this->sanitizeCourseId($config['courseId'] ?? null);

        $client = $this->httpClient->newClient();
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
            'Accept-Language' => $this->acceptLanguage,
        ];

        $contentType = $config['contentType'] ?? 'news';

        return match ($contentType) {
            'my-courses' => $this->fetchBrightspaceMyCourses($client, $headers, $baseUrl, $connection),
            'deadlines' => $this->fetchBrightspaceDeadlines($client, $headers, $baseUrl, $connection),
            default => $this->fetchBrightspaceNews($client, $headers, $baseUrl, $connection, $courseId),
        };
    }

    /**
     * Fetch news/announcements from a Brightspace org unit.
     */
    private function fetchBrightspaceNews($client, array $headers, string $baseUrl, array $connection, ?string $orgUnitId): array {
        if ($orgUnitId) {
            $url = $baseUrl . '/d2l/api/le/1.67/' . $orgUnitId . '/news/';
        } else {
            // Organization-level news
            $url = $baseUrl . '/d2l/api/lp/1.43/organization/info';
            $response = $client->get($url, [
                'timeout' => self::HTTP_TIMEOUT,
                'headers' => $headers,
            ]);
            $orgInfo = json_decode($response->getBody(), true);
            $orgId = $this->sanitizeCourseId((string)($orgInfo['Identifier'] ?? '6606')) ?? '6606';
            $url = $baseUrl . '/d2l/api/le/1.67/' . $orgId . '/news/';
        }

        $response = $client->get($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
        ]);

        $newsItems = json_decode($response->getBody(), true);
        if (!is_array($newsItems)) {
            return ['items' => [], 'source' => $connection['name'] ?? 'Brightspace'];
        }

        $items = [];
        foreach ($newsItems as $newsItem) {
            $items[] = [
                'id' => 'brightspace-' . ($newsItem['Id'] ?? md5($newsItem['Title'] ?? '')),
                'title' => $newsItem['Title'] ?? '',
                'url' => $baseUrl . '/d2l/le/news/' . ($orgUnitId ?? '') . '/' . ($newsItem['Id'] ?? ''),
                'excerpt' => $this->sanitizeExcerpt($newsItem['Body']['Html'] ?? $newsItem['Body']['Text'] ?? ''),
                'image' => $this->imageProxy->proxyImageUrl($this->extractImageFromHtml($newsItem['Body']['Html'] ?? '')),
                ...$this->dateFields((string) ($newsItem['StartDate'] ?? $newsItem['CreatedDate'] ?? '')),
                'source' => $connection['name'] ?? 'Brightspace',
                'author' => null,
            ];
        }

        return [
            'items' => $items,
            'source' => $connection['name'] ?? 'Brightspace',
        ];
    }

    /**
     * Fetch the current user's enrolled courses from Brightspace.
     */
    private function fetchBrightspaceMyCourses($client, array $headers, string $baseUrl, array $connection): array {
        $url = $baseUrl . '/d2l/api/lp/1.43/enrollments/myenrollments/?' . http_build_query([
            'sortBy' => '-StartDate',
            'isActive' => 'true',
            'pageSize' => self::MAX_ITEMS,
        ]);

        $response = $client->get($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
        ]);

        $data = json_decode($response->getBody(), true);
        $enrollments = $data['Items'] ?? [];
        if (!is_array($enrollments)) {
            return ['items' => [], 'source' => $connection['name'] ?? 'Brightspace'];
        }

        $items = [];
        foreach ($enrollments as $enrollment) {
            $orgUnit = $enrollment['OrgUnit'] ?? [];
            $orgUnitId = $orgUnit['Id'] ?? '';
            if (empty($orgUnitId)) {
                continue;
            }

            $items[] = [
                'id' => 'brightspace-course-' . $orgUnitId,
                'title' => $orgUnit['Name'] ?? '',
                'url' => $baseUrl . '/d2l/home/' . $orgUnitId,
                'excerpt' => $orgUnit['Code'] ?? '',
                'image' => null,
                ...$this->dateFields((string) ($enrollment['Access']['StartDate'] ?? '')),
                'source' => $connection['name'] ?? 'Brightspace',
                'author' => null,
            ];
        }

        return [
            'items' => $items,
            'source' => $connection['name'] ?? 'Brightspace',
        ];
    }

    /**
     * Fetch upcoming calendar events/deadlines from Brightspace.
     */
    private function fetchBrightspaceDeadlines($client, array $headers, string $baseUrl, array $connection): array {
        $now = new \DateTime('now', new \DateTimeZone('UTC'));
        $end = (clone $now)->modify('+30 days');

        $url = $baseUrl . '/d2l/api/le/1.67/calendar/events/myEvents/?' . http_build_query([
            'startDateTime' => $now->format('Y-m-d\TH:i:s.000\Z'),
            'endDateTime' => $end->format('Y-m-d\TH:i:s.000\Z'),
        ]);

        $response = $client->get($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
        ]);

        $events = json_decode($response->getBody(), true);
        if (!is_array($events)) {
            return ['items' => [], 'source' => $connection['name'] ?? 'Brightspace'];
        }

        $items = [];
        foreach ($events as $event) {
            $eventId = $event['CalendarEventId'] ?? '';
            if (empty($eventId)) {
                continue;
            }

            $items[] = [
                'id' => 'brightspace-deadline-' . $eventId,
                'title' => $event['Title'] ?? '',
                'url' => $baseUrl . '/d2l/le/calendar/' . ($event['OrgUnitId'] ?? ''),
                'excerpt' => $this->sanitizeExcerpt($event['Description'] ?? ''),
                'image' => null,
                ...$this->dateFields((string) ($event['EndDateTime'] ?? $event['StartDateTime'] ?? '')),
                'source' => $connection['name'] ?? 'Brightspace',
                'author' => null,
            ];
        }

        // Sort by date (earliest deadline first)
        usort($items, fn($a, $b) => strtotime($a['date']) - strtotime($b['date']));

        return [
            'items' => $items,
            'source' => $connection['name'] ?? 'Brightspace',
        ];
    }

    /**
     * Fetch items from SharePoint via Microsoft Graph API.
     * Supports content types: pages, news, documents, list.
     */
    private function fetchSharePoint(array $config, ?string $userId): array {
        $connectionId = $config['connectionId'] ?? '';
        $connection = $this->getConnection($connectionId);
        if ($connection === null) {
            throw new \RuntimeException('SharePoint connection not found');
        }

        $siteUrl = $connection['siteUrl'] ?? '';
        if (empty($siteUrl)) {
            // Backward compat: fall back to generic REST API if no siteUrl
            return $this->fetchGenericRestApi($config, $userId);
        }

        $resolved = $this->tokens()->resolveToken($connectionId, $userId);
        if ($resolved === null) {
            throw new \RuntimeException('No SharePoint token available');
        }
        $token = $resolved['token'];

        $siteId = $this->resolveSharePointSiteId($siteUrl, $token);
        $contentType = $config['contentType'] ?? 'pages';
        $limit = min((int)($config['limit'] ?? 10), self::MAX_ITEMS);

        $client = $this->httpClient->newClient();
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
            'Accept-Language' => $this->acceptLanguage,
        ];
        $graphBase = 'https://graph.microsoft.com/v1.0';
        $sourceName = $connection['name'] ?? 'SharePoint';

        return match ($contentType) {
            'news' => $this->fetchSharePointPages($client, $headers, $graphBase, $siteId, $sourceName, $limit, true),
            'documents' => $this->fetchSharePointListItems($client, $headers, $graphBase, $siteId, $config['listId'] ?? '', $sourceName, $limit, true),
            'list' => $this->fetchSharePointListItems($client, $headers, $graphBase, $siteId, $config['listId'] ?? '', $sourceName, $limit, false),
            default => $this->fetchSharePointPages($client, $headers, $graphBase, $siteId, $sourceName, $limit, false),
        };
    }

    private function fetchSharePointPages($client, array $headers, string $graphBase, string $siteId, string $sourceName, int $limit, bool $newsOnly): array {
        $fetchLimit = $newsOnly ? 50 : $limit; // Fetch more for news filtering
        $url = $graphBase . '/sites/' . $siteId . '/pages?$orderby=lastModifiedDateTime+desc&$top=' . $fetchLimit;

        $response = $client->get($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
        ]);

        $data = json_decode($response->getBody(), true);
        $items = [];

        foreach ($data['value'] ?? [] as $page) {
            if ($newsOnly && ($page['promotionKind'] ?? '') !== 'newsPost') {
                continue;
            }
            $items[] = [
                'id' => 'sp-page-' . ($page['id'] ?? md5($page['title'] ?? '')),
                'title' => $page['title'] ?? '',
                'url' => $page['webUrl'] ?? '',
                'excerpt' => $this->sanitizeExcerpt($page['description'] ?? ''),
                'image' => $this->imageProxy->proxyImageUrl($page['thumbnailWebUrl'] ?? null),
                ...$this->dateFields($page['lastModifiedDateTime'] ?? ''),
                'source' => $sourceName,
                'author' => $page['lastModifiedBy']['user']['displayName'] ?? null,
            ];
        }

        return [
            'items' => array_slice($items, 0, $limit),
            'source' => $sourceName,
        ];
    }

    private function fetchSharePointListItems($client, array $headers, string $graphBase, string $siteId, string $listId, string $sourceName, int $limit, bool $isDocumentLibrary): array {
        if (empty($listId)) {
            return ['items' => [], 'source' => $sourceName];
        }

        // Sanitize listId (GUID format)
        if (!preg_match('/^[a-zA-Z0-9-]{1,64}$/', $listId)) {
            throw new \RuntimeException('Invalid list ID');
        }

        $expand = $isDocumentLibrary ? 'fields,driveItem' : 'fields';
        $url = $graphBase . '/sites/' . $siteId . '/lists/' . $listId . '/items?$expand=' . $expand . '&$top=' . $limit;

        $response = $client->get($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
        ]);
        $this->validateHttpResponse($response, 'SharePoint list');

        $data = json_decode($response->getBody(), true);
        $items = [];

        foreach ($data['value'] ?? [] as $item) {
            $fields = $item['fields'] ?? [];

            // Skip folders in document libraries
            if ($isDocumentLibrary && ($fields['ContentType'] ?? '') === 'Folder') {
                continue;
            }

            $title = $isDocumentLibrary
                ? ($fields['FileLeafRef'] ?? $fields['Title'] ?? '')
                : ($fields['Title'] ?? '');

            if (empty($title)) {
                continue;
            }

            // Build proper web UI URL
            $itemUrl = $item['webUrl'] ?? '';
            if ($isDocumentLibrary) {
                // Documents: use driveItem.webUrl to open in Office Online
                $itemUrl = $item['driveItem']['webUrl'] ?? $itemUrl;
            } elseif (!empty($itemUrl)) {
                // List items: convert direct URL to DispForm.aspx view
                $lastSlash = strrpos($itemUrl, '/');
                if ($lastSlash !== false) {
                    $itemUrl = substr($itemUrl, 0, $lastSlash) . '/DispForm.aspx?ID=' . ($item['fields']['id'] ?? $item['id'] ?? '');
                }
            }

            $items[] = [
                'id' => 'sp-item-' . ($item['id'] ?? md5($title)),
                'title' => $title,
                'url' => $itemUrl,
                'excerpt' => $this->sanitizeExcerpt($fields['Body'] ?? $fields['_ExtendedDescription'] ?? ''),
                'image' => null,
                ...$this->dateFields($item['lastModifiedDateTime'] ?? $fields['Modified'] ?? ''),
                'source' => $sourceName,
                'author' => $item['lastModifiedBy']['user']['displayName'] ?? null,
            ];
        }

        usort($items, fn($a, $b) => strtotime($b['date']) - strtotime($a['date']));

        return [
            'items' => $items,
            'source' => $sourceName,
        ];
    }

    /**
     * Resolve a SharePoint site URL to a Graph API siteId.
     * Cached permanently (siteId never changes).
     */
    private function resolveSharePointSiteId(string $siteUrl, string $token): string {
        $cacheKey = 'sp_site_' . md5($siteUrl);

        if ($this->cache !== null) {
            $cached = $this->cache->get($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        // SSRF protection: validate admin-configured site URL
        $this->validateUrl($siteUrl);

        $parsed = parse_url($siteUrl);
        $hostname = $parsed['host'] ?? '';
        $path = ltrim($parsed['path'] ?? '', '/');

        if (empty($hostname)) {
            throw new \RuntimeException('Invalid SharePoint site URL');
        }

        // Build Graph API URL: /sites/{hostname}:/{path} or /sites/{hostname} for root
        $graphUrl = 'https://graph.microsoft.com/v1.0/sites/' . $hostname;
        if (!empty($path)) {
            $graphUrl .= ':/' . $path;
        }

        $client = $this->httpClient->newClient();
        $response = $client->get($graphUrl, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
        ]);

        $data = json_decode($response->getBody(), true);
        $siteId = $data['id'] ?? '';

        if (empty($siteId)) {
            throw new \RuntimeException('Failed to resolve SharePoint site ID');
        }

        // Cache permanently (siteId never changes)
        if ($this->cache !== null) {
            $this->cache->set($cacheKey, $siteId, 0);
        }

        return $siteId;
    }

    /**
     * Get available lists and document libraries for a SharePoint site.
     *
     * @return array{libraries: array, lists: array}
     */
    public function getSharePointLists(string $connectionId): array {
        $connection = $this->getConnection($connectionId);
        if ($connection === null || ($connection['type'] ?? '') !== 'sharepoint') {
            throw new \RuntimeException('SharePoint connection not found');
        }

        $siteUrl = $connection['siteUrl'] ?? '';
        if (empty($siteUrl)) {
            throw new \RuntimeException('SharePoint site URL not configured');
        }

        $resolved = $this->tokens()->resolveToken($connectionId, null);
        if ($resolved === null) {
            throw new \RuntimeException('No SharePoint token available');
        }

        $siteId = $this->resolveSharePointSiteId($siteUrl, $resolved['token']);

        $client = $this->httpClient->newClient();
        $response = $client->get('https://graph.microsoft.com/v1.0/sites/' . $siteId . '/lists', [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => [
                'Authorization' => 'Bearer ' . $resolved['token'],
                'Accept' => 'application/json',
            ],
        ]);

        $data = json_decode($response->getBody(), true);
        $libraries = [];
        $lists = [];

        foreach ($data['value'] ?? [] as $list) {
            if ($list['list']['hidden'] ?? false) {
                continue;
            }

            $entry = [
                'id' => $list['id'] ?? '',
                'name' => $list['displayName'] ?? '',
                'template' => $list['list']['template'] ?? '',
            ];

            if (($list['list']['template'] ?? '') === 'documentLibrary') {
                $libraries[] = $entry;
            } else {
                $lists[] = $entry;
            }
        }

        return ['libraries' => $libraries, 'lists' => $lists];
    }

    /**
     * Fetch items from a custom REST API using admin-configured connection settings.
     */
    private function fetchGenericRestApi(array $config, ?string $userId = null): array {
        $connectionId = $config['connectionId'] ?? '';
        $connection = $this->getConnection($connectionId);
        if ($connection === null) {
            throw new \RuntimeException('REST API connection not found');
        }

        $baseUrl = rtrim($connection['baseUrl'], '/');
        $this->validateUrl($baseUrl);
        $endpoint = $connection['customEndpoint'] ?? '';
        $url = $baseUrl . '/' . ltrim($endpoint, '/');
        $isOpenProject = ($connection['type'] ?? '') === 'openproject';
        $isJira = ($connection['type'] ?? '') === 'jira';

        // Jira: apply content type and project filters via JQL
        if ($isJira) {
            $jqlParts = [];

            // Project filter from widget config
            $jiraProject = $config['jiraProject'] ?? '';
            if ($jiraProject !== '' && preg_match('/^[A-Z][A-Z0-9_]{1,20}$/', $jiraProject)) {
                $jqlParts[] = 'project=' . $jiraProject;
            }

            // Content type JQL filters
            if (!empty($config['contentType'])) {
                $jqlParts[] = match ($config['contentType']) {
                    'open' => 'status!=Done',
                    'bugs' => 'type=Bug',
                    'recent' => 'updated>=-7d',
                    'created-recent' => 'created>=-7d',
                    default => '',
                };
                $jqlParts = array_filter($jqlParts);
            }

            $isCloud = str_contains($baseUrl, '.atlassian.net');
            $jql = !empty($jqlParts)
                ? implode(' AND ', $jqlParts) . ' ORDER BY updated DESC'
                : 'updated>=-30d ORDER BY updated DESC';

            if ($isCloud) {
                $url = $baseUrl . '/rest/api/3/search/jql?jql=' . urlencode($jql) . '&maxResults=20&fields=summary,description,updated,assignee,key,issuetype';
            } else {
                $url = $baseUrl . '/rest/api/2/search?jql=' . urlencode($jql) . '&maxResults=20';
            }
        }

        // OpenProject content type filters
        if ($isOpenProject && !empty($config['contentType'])) {
            $filters = match ($config['contentType']) {
                'open' => '[{"status":{"operator":"o","values":[]}}]',
                'overdue' => '[{"dueDate":{"operator":"<t-","values":["0"]}},{"status":{"operator":"o","values":[]}}]',
                'milestones' => '[{"type":{"operator":"=","values":["2"]}}]',
                'recently-updated' => '[{"updatedAt":{"operator":">t-","values":["7"]}}]',
                default => null,
            };
            if ($filters !== null) {
                $separator = str_contains($url, '?') ? '&' : '?';
                $url .= $separator . 'filters=' . urlencode($filters);
            }
        }

        $this->validateUrl($url);

        $authMethod = $connection['authMethod'] ?? 'bearer';
        $headers = [
            'Accept' => 'application/json',
            'Accept-Language' => $this->acceptLanguage,
        ];

        // Build auth header
        if ($authMethod === 'bearer' || $authMethod === 'client_credentials') {
            $resolved = $this->tokens()->resolveToken($connectionId, $userId);
            if ($resolved !== null) {
                $headers['Authorization'] = 'Bearer ' . $resolved['token'];
            }
        } elseif ($authMethod === 'apikey') {
            $resolved = $this->tokens()->resolveToken($connectionId, $userId);
            $headerName = $connection['apiKeyHeader'] ?? 'X-API-Key';
            if ($resolved !== null && preg_match('/^[a-zA-Z0-9\-]+$/', $headerName)) {
                $headers[$headerName] = $resolved['token'];
            }
        } elseif ($authMethod === 'basic') {
            $resolved = $this->tokens()->resolveToken($connectionId, $userId);
            if ($resolved !== null) {
                $token = $resolved['token'];
                // Jira Cloud: prepend email to token for Basic auth (email:api-token)
                $jiraEmail = $connection['jiraEmail'] ?? '';
                if ($jiraEmail !== '' && !str_contains($token, ':')) {
                    $token = $jiraEmail . ':' . $token;
                }
                // If the token contains a colon, treat it as username:password and base64 encode it.
                // Otherwise assume it's already base64-encoded.
                if (str_contains($token, ':')) {
                    $token = base64_encode($token);
                }
                $headers['Authorization'] = 'Basic ' . $token;
            }
        }

        // Merge custom headers (admin-configured, e.g. OCS-APIRequest: true)
        foreach ($connection['customHeaders'] ?? [] as $header) {
            $key = $header['key'] ?? '';
            $value = $header['value'] ?? '';
            if ($key !== '' && !isset($headers[$key])) {
                $headers[$key] = $value;
            }
        }

        $client = $this->httpClient->newClient();
        $response = $client->get($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
        ]);
        $this->validateHttpResponse($response, $connection['name'] ?? 'REST API');

        $data = $this->safeJsonDecode($response);
        if (!is_array($data)) {
            return ['items' => [], 'source' => $connection['name'] ?? 'REST API'];
        }

        $mapping = $connection['responseMapping'] ?? [];
        $items = $this->mapJsonResponse($data, $mapping, $baseUrl, $connection['name'] ?? 'REST API');

        // Jira: convert issue keys to browse URLs. A composed URL is already a
        // whole link, and basename() on one would eat everything before the
        // last slash — so the rewrite only applies when the mapping named a field.
        if (($connection['type'] ?? '') === 'jira' && empty($mapping['urlTemplate'])) {
            foreach ($items as &$item) {
                if ($item['url'] && !str_contains($item['url'], '/browse/')) {
                    // URL is baseUrl/KEY from relative URL resolution, rewrite to baseUrl/browse/KEY
                    $key = basename($item['url']);
                    $item['url'] = $baseUrl . '/browse/' . $key;
                }
            }
            unset($item);
        }

        // OpenProject: convert API URLs to web URLs
        if ($isOpenProject) {
            foreach ($items as &$item) {
                if (preg_match('#/api/v3/work_packages/(\d+)#', $item['url'], $m)) {
                    $item['url'] = $baseUrl . '/work_packages/' . $m[1];
                }
            }
            unset($item);
        }

        usort($items, fn($a, $b) => strtotime($b['date']) - strtotime($a['date']));

        return [
            'items' => array_slice($items, 0, self::MAX_ITEMS),
            'source' => $connection['name'] ?? 'REST API',
        ];
    }

    /**
     * Get available Jira projects for a connection.
     */
    public function getJiraProjects(string $connectionId): array {
        $connection = $this->getConnection($connectionId);
        if ($connection === null) {
            return ['projects' => []];
        }

        $baseUrl = rtrim($connection['baseUrl'], '/');
        $this->validateUrl($baseUrl);
        $isCloud = str_contains($baseUrl, '.atlassian.net');
        $url = $baseUrl . ($isCloud ? '/rest/api/3/project' : '/rest/api/2/project');

        $headers = ['Accept' => 'application/json'];
        $authMethod = $connection['authMethod'] ?? 'bearer';

        $resolved = $this->tokens()->resolveToken($connectionId, null);
        if ($resolved === null) {
            return ['projects' => []];
        }
        $token = $resolved['token'];

        if ($authMethod === 'basic') {
            $jiraEmail = $connection['jiraEmail'] ?? '';
            if ($jiraEmail !== '' && !str_contains($token, ':')) {
                $token = $jiraEmail . ':' . $token;
            }
            if (str_contains($token, ':')) {
                $token = base64_encode($token);
            }
            $headers['Authorization'] = 'Basic ' . $token;
        } elseif ($authMethod === 'bearer') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        $client = $this->httpClient->newClient();
        $response = $client->get($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
        ]);

        $data = json_decode($response->getBody(), true);
        if (!is_array($data)) {
            return ['projects' => []];
        }

        $projects = [];
        foreach ($data as $project) {
            $projects[] = [
                'key' => $project['key'] ?? '',
                'name' => $project['name'] ?? '',
            ];
        }

        usort($projects, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        return ['projects' => $projects];
    }

    /**
     * Map a JSON API response to normalized feed items using a field mapping config.
     */
    private function mapJsonResponse(array $data, array $mapping, string $baseUrl, string $sourceName): array {
        // Extract items array from response using items path
        $itemsPath = $mapping['items'] ?? '';
        $rawItems = $itemsPath ? $this->responses->resolvePath($data, $itemsPath) : $data;

        if (!is_array($rawItems)) {
            return [];
        }

        // If the result is an associative array (single item), wrap it
        if (!empty($rawItems) && !array_is_list($rawItems)) {
            $rawItems = [$rawItems];
        }

        $items = [];
        foreach ($rawItems as $raw) {
            if (!is_array($raw)) {
                continue;
            }

            $title = $this->responses->resolvePath($raw, $mapping['title'] ?? 'title');
            if (empty($title)) {
                continue; // skip items without a title
            }

            $urlTemplate = $mapping['urlTemplate'] ?? '';
            $url = $urlTemplate !== ''
                ? $this->responses->expandUrlTemplate($urlTemplate, $raw)
                : ($this->responses->resolvePath($raw, $mapping['url'] ?? 'url') ?? '');
            // A URL field that maps to an id or an object is no link. Under
            // strict_types the check below would otherwise throw a TypeError,
            // which the feed's \Exception handling does not catch.
            if (!is_string($url)) {
                $url = '';
            }
            // Make relative URLs absolute
            if ($url && !str_starts_with($url, 'http')) {
                $url = $baseUrl . '/' . ltrim($url, '/');
            }

            $excerpt = $this->responses->resolvePath($raw, $mapping['excerpt'] ?? '') ?? '';
            // Handle Atlassian Document Format (ADF) objects (Jira Cloud v3)
            if (is_array($excerpt) && ($excerpt['type'] ?? '') === 'doc') {
                $excerpt = $this->extractAdfText($excerpt);
            }
            $date = $this->responses->resolvePath($raw, $mapping['date'] ?? '') ?? '';
            $image = $this->responses->resolvePath($raw, $mapping['image'] ?? '') ?? null;
            $author = $this->responses->resolvePath($raw, $mapping['author'] ?? '') ?? null;

            $items[] = [
                'id' => 'rest-' . md5($title . $url . $date),
                'title' => (string) $title,
                'url' => (string) $url,
                'excerpt' => $this->sanitizeExcerpt(is_string($excerpt) ? $excerpt : ''),
                'image' => $this->imageProxy->proxyImageUrl(is_string($image) ? $image : null),
                ...$this->dateFields((string) $date),
                'source' => $sourceName,
                'author' => is_string($author) ? $author : null,
            ];
        }

        return $items;
    }

    /**
     * Extract plain text from an Atlassian Document Format (ADF) object.
     */
    private function extractAdfText(array $doc): string {
        $text = '';
        foreach ($doc['content'] ?? [] as $block) {
            foreach ($block['content'] ?? [] as $inline) {
                if (($inline['type'] ?? '') === 'text') {
                    $text .= $inline['text'] ?? '';
                }
            }
            $text .= ' ';
        }
        return trim($text);
    }

    /**
     * The configured feed connections.
     *
     * @param bool $includeAdminFields whether to include the fields only an
     *        administrator may see. Off by default so a new caller cannot leak
     *        them by forgetting the argument (FEED-CRED).
     */
    public function getConnections(bool $includeAdminFields = false): array {
        $json = $this->config->getAppValue(Application::APP_ID, 'feed_connections', '[]');
        $connections = json_decode($json, true) ?: [];

        return array_map(function ($conn) use ($includeAdminFields) {
            $result = [
                'id' => $conn['id'] ?? '',
                'name' => $conn['name'] ?? '',
                'type' => $conn['type'] ?? '',
                'baseUrl' => $conn['baseUrl'] ?? '',
                'active' => $conn['active'] ?? true,
                'hasToken' => !empty($conn['token']),
                'authMode' => $conn['authMode'] ?? 'token',
                'oidcAutoConnect' => $conn['oidcAutoConnect'] ?? false,
                'siteUrl' => $conn['siteUrl'] ?? '',
                'hasClientCredentials' => !empty($conn['clientId']) && !empty($conn['clientSecret']),
            ];

            // Fields only the admin screen needs. Every logged-in user could read
            // this endpoint (@NoAdminRequired), so shipping them unconditionally
            // handed the OAuth client id, the tenant, the service-account address
            // and — through customHeaders below — whatever API key an admin had
            // typed into a header to everyone with an account.
            if ($includeAdminFields) {
                $result['tenantId'] = $conn['tenantId'] ?? '';
                $result['clientId'] = $conn['clientId'] ?? '';
                $result['jiraEmail'] = $conn['jiraEmail'] ?? '';
            }
            // Include REST API-specific fields for all non-LMS types
            if (!in_array($conn['type'] ?? '', ['moodle', 'canvas', 'brightspace'], true)) {
                $result['customEndpoint'] = $conn['customEndpoint'] ?? '';
                $result['authMethod'] = $conn['authMethod'] ?? 'bearer';
                $result['responseMapping'] = $conn['responseMapping'] ?? [];

                if ($includeAdminFields) {
                    $result['apiKeyHeader'] = $conn['apiKeyHeader'] ?? '';
                    // customHeaders routinely carries an API key as a header
                    // value; it is the single most sensitive field here.
                    $result['customHeaders'] = $conn['customHeaders'] ?? [];
                }
            }
            return $result;
        }, $connections);
    }

    /**
     * Save LMS connections (admin only).
     */
    public function saveConnections(array $connections): void {
        // Preserve existing encrypted tokens when token field is empty (masked)
        $existing = json_decode(
            $this->config->getAppValue(Application::APP_ID, 'feed_connections', '[]'),
            true
        ) ?: [];
        $existingById = [];
        foreach ($existing as $conn) {
            if (isset($conn['id'])) {
                $existingById[$conn['id']] = $conn;
            }
        }

        $toSave = [];
        foreach ($connections as $conn) {
            $id = !empty($conn['id']) ? $conn['id'] : bin2hex(random_bytes(8));
            $token = $conn['token'] ?? '';

            // If token is empty/masked, keep the existing encrypted token
            if (empty($token) && isset($existingById[$id]['token'])) {
                $encryptedToken = $existingById[$id]['token'];
            } elseif (!empty($token)) {
                $encryptedToken = $this->crypto->encrypt($token);
            } else {
                $encryptedToken = '';
            }

            // Handle clientSecret the same way as token
            $clientSecret = $conn['clientSecret'] ?? '';
            if (empty($clientSecret) && isset($existingById[$id]['clientSecret'])) {
                $encryptedClientSecret = $existingById[$id]['clientSecret'];
            } elseif (!empty($clientSecret)) {
                $encryptedClientSecret = $this->crypto->encrypt($clientSecret);
            } else {
                $encryptedClientSecret = '';
            }

            $entry = [
                'id' => $id,
                'name' => $conn['name'] ?? '',
                'type' => $conn['type'] ?? 'rss',
                'baseUrl' => $conn['baseUrl'] ?? '',
                'token' => $encryptedToken,
                'jiraEmail' => filter_var($conn['jiraEmail'] ?? '', FILTER_VALIDATE_EMAIL) ? $conn['jiraEmail'] : '',
                'active' => $conn['active'] ?? true,
                'authMode' => $conn['authMode'] ?? 'token',
                'clientId' => $conn['clientId'] ?? '',
                'clientSecret' => $encryptedClientSecret,
                'oidcAutoConnect' => $conn['oidcAutoConnect'] ?? false,
                'tenantId' => preg_match('/^[a-zA-Z0-9._-]{1,128}$/', $conn['tenantId'] ?? '') ? $conn['tenantId'] : '',
                'siteUrl' => filter_var($conn['siteUrl'] ?? '', FILTER_VALIDATE_URL) ? $conn['siteUrl'] : '',
            ];

            // REST API-specific fields for all non-LMS types
            if (!in_array($conn['type'] ?? '', ['moodle', 'canvas', 'brightspace'], true)) {
                $entry['customEndpoint'] = $conn['customEndpoint'] ?? '';
                $entry['authMethod'] = in_array($conn['authMethod'] ?? '', ['bearer', 'apikey', 'basic', 'none', 'client_credentials']) ? $conn['authMethod'] : 'bearer';
                $entry['apiKeyHeader'] = preg_match('/^[a-zA-Z0-9\-]{1,64}$/', $conn['apiKeyHeader'] ?? '') ? $conn['apiKeyHeader'] : '';
                $mapping = $conn['responseMapping'] ?? [];
                $entry['responseMapping'] = [
                    'items' => $this->sanitizeJsonPath($mapping['items'] ?? ''),
                    'title' => $this->sanitizeJsonPath($mapping['title'] ?? 'title'),
                    'url' => $this->sanitizeJsonPath($mapping['url'] ?? ''),
                    // Not a JSON path: it is a URL pattern with {path} slots, so
                    // it keeps the punctuation sanitizeJsonPath exists to strip.
                    'urlTemplate' => mb_substr(trim((string) ($mapping['urlTemplate'] ?? '')), 0, 512),
                    'excerpt' => $this->sanitizeJsonPath($mapping['excerpt'] ?? ''),
                    'date' => $this->sanitizeJsonPath($mapping['date'] ?? ''),
                    'image' => $this->sanitizeJsonPath($mapping['image'] ?? ''),
                    'author' => $this->sanitizeJsonPath($mapping['author'] ?? ''),
                ];

                // Custom request headers (sanitize keys and values)
                $customHeaders = [];
                foreach ($conn['customHeaders'] ?? [] as $header) {
                    $key = trim((string) ($header['key'] ?? ''));
                    $value = trim((string) ($header['value'] ?? ''));
                    if ($key !== '' && preg_match('/^[a-zA-Z0-9\-]{1,64}$/', $key)) {
                        $customHeaders[] = ['key' => $key, 'value' => mb_substr($value, 0, 256)];
                    }
                }
                $entry['customHeaders'] = array_slice($customHeaders, 0, 10);
            }

            // Invalidate cached client_credentials token when credentials change
            if ($this->cache !== null
                && ($entry['authMethod'] ?? '') === 'client_credentials'
                && !empty($clientSecret) // non-empty means admin entered new credentials
            ) {
                $this->cache->remove('cc_token_' . md5($id));
            }

            $toSave[] = $entry;
        }

        $this->config->setAppValue(Application::APP_ID, 'feed_connections', json_encode($toSave));
    }

    /**
     * Built lazily because it closes over getConnection(), which stays here:
     * the connection projection is pinned by FeedConnectionProjectionTest
     * against this file (FEED-CRED).
     */
    private function tokens(): FeedTokenResolver {
        return $this->tokenResolver ??= new FeedTokenResolver(
            $this->lmsTokenService,
            $this->lmsOAuthService,
            $this->crypto,
            $this->httpClient,
            $this->logger,
            fn (string $id): ?array => $this->getConnection($id),
            $this->cache,
            $this->oidcTokenBridge,
        );
    }

    /**
     * @deprecated Delegated to Feed\FeedImageProxy.
     *
     * Kept because Shared\FeedRequestTrait calls it on the service, from the
     * #[PublicPage] proxy endpoint.
     */
    public function verifyImageSignature(string $url, string $sig): bool {
        return $this->imageProxy->verifyImageSignature($url, $sig);
    }

    /**
     * Get a specific connection with decryptable token.
     */
    private function getConnection(string $connectionId, bool $includeInactive = false): ?array {
        if (empty($connectionId)) {
            return null;
        }

        $json = $this->config->getAppValue(Application::APP_ID, 'feed_connections', '[]');
        $connections = json_decode($json, true) ?: [];

        foreach ($connections as $conn) {
            if (($conn['id'] ?? '') === $connectionId) {
                if (!$includeInactive && !($conn['active'] ?? true)) {
                    return null;
                }
                return $conn;
            }
        }

        return null;
    }

    /**
     * Build Accept-Language header value from the user's Nextcloud language preference.
     */
    private function buildAcceptLanguage(?string $userId): string {
        if ($userId === null) {
            return 'en';
        }
        $lang = $this->config->getUserValue($userId, 'core', 'lang', 'en');
        $langCode = explode('_', $lang)[0];
        if ($langCode === 'en' || $langCode === '') {
            return 'en';
        }
        return $langCode . ',en;q=0.9';
    }

    /**
     * Validate that an HTTP response has a successful status code (2xx).
     */
    private function validateHttpResponse($response, string $context = ''): void {
        $this->responses->assertSuccessful($response, $context);
    }

    /**
     * Feeds accept http and https. Delegated to OutboundUrlValidator, which is
     * the hardened version of this check — ExternalIcsService carried a second,
     * weaker copy until they were consolidated.
     */
    private function validateUrl(string $url): void {
        $this->urlValidator->validate($url, OutboundUrlValidator::SCHEMES_HTTP);
    }



    /**
     * Fetch an external image for proxying.
     * Validates the URL (SSRF protection), enforces size limits, and checks content type.
     *
     * @return array{body: string, contentType: string}
     */
    private const ALLOWED_IMAGE_TYPES = [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp',
        'image/x-icon', 'image/avif', 'image/svg+xml',
    ];

    public function proxyImage(string $url, ?string $userId = null): array {
        $this->validateUrl($url);

        // Validate the URL the caller signed, then add credentials. Doing it in
        // this order means the token never appears in a URL the browser holds,
        // and never influences which host we are allowed to reach.
        $fetchUrl = $this->imageProxy->attachMoodleToken($url, $userId);

        $client = $this->httpClient->newClient();
        $response = $client->get($fetchUrl, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => [
                'Accept' => 'image/jpeg, image/png, image/gif, image/webp, image/avif, image/svg+xml, image/x-icon',
                'Accept-Language' => $this->acceptLanguage,
                'User-Agent' => 'IntraVox/1.0 (Nextcloud Feed Reader)',
            ],
        ]);
        $this->validateHttpResponse($response, 'Image proxy');

        // Parse MIME type (strip charset/boundary parameters)
        $contentType = trim(strtok($response->getHeader('Content-Type'), ';'));
        if (!in_array($contentType, self::ALLOWED_IMAGE_TYPES, true)) {
            throw new \RuntimeException('Unsupported image type');
        }

        $body = $response->getBody();
        if (strlen($body) > self::MAX_IMAGE_SIZE) {
            throw new \RuntimeException('Image exceeds maximum size');
        }

        // SVG requires sanitization to prevent XSS
        if ($contentType === 'image/svg+xml') {
            $body = $this->sanitizeSvgContent($body);
        }

        return [
            'body' => $body,
            'contentType' => $contentType,
        ];
    }


    /**
     * Sanitize SVG content to prevent XSS attacks. Fails closed.
     *
     * Delegated to MediaSanitizer, which is the same check plus the REL-1
     * lesson: it catches \Throwable, so a missing vendor/ (where `new
     * Sanitizer()` raises an \Error, not an \Exception) is a refused image
     * rather than a fatal. This copy caught only around the sanitizer call and
     * its pattern list had already drifted.
     *
     * Both throw a subclass of \Exception, which is what handleProxyImage()
     * catches, so a rejected SVG still becomes 502 Bad Gateway.
     */
    private function sanitizeSvgContent(string $content): string {
        return $this->mediaSanitizer->sanitizeSVG($content);
    }

    /**
     * Safely decode a JSON response body with size limit to prevent OOM.
     */
    private function safeJsonDecode($response): ?array {
        return $this->responses->decodeJson($response);
    }


    private function detectFileType(string $text): ?string {
        if (preg_match('/\.(\w{2,5})$/i', trim($text), $m)) {
            return strtolower($m[1]);
        }
        return null;
    }

    private function sanitizeExcerpt(string $html): string {
        return $this->responses->excerpt($html);
    }

    private function extractImageFromHtml(string $html): ?string {
        return $this->responses->firstImageIn($html);
    }

    /**
     * The item's date, plus whether the source gave a time of day.
     *
     * A widget can show the time as well as the date, and needs to know
     * which items have one: a date-only value is normalised to midnight UTC
     * and a missing one to "now", and neither is a clock time to print.
     *
     * @return array{date: string, dateHasTime: bool}
     */
    private function dateFields(string $dateString): array {
        return [
            'date' => $this->responses->normaliseDate($dateString),
            'dateHasTime' => $this->responses->dateHasTime($dateString),
        ];
    }

    /**
     * Sanitize a JSON dot-notation path to prevent injection.
     * Only allows alphanumeric characters, dots, and underscores.
     */
    private function sanitizeJsonPath(string $path): string {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        if (!preg_match('/^[a-zA-Z0-9_.]+$/', $path)) {
            return '';
        }
        return $path;
    }

    /**
     * Claim the right to refresh one stale entry, for one caller.
     *
     * Everyone else keeps the stale copy and returns straight away, so a
     * refresh never becomes a queue. The lock expires on its own, which means a
     * caller that dies mid-fetch only delays the next refresh by that window
     * rather than freezing the feed until someone clears a key by hand.
     *
     * Not atomic in the compare-and-set sense — ICache has no such primitive
     * across every backend. Two callers slipping through at the same instant
     * costs one extra HTTP request, which is the cheap side of this trade; the
     * expensive side would be a thousand of them.
     */
    private function tryAcquireRefreshLock(string $cacheKey): bool {
        if ($this->cache === null) {
            return true;
        }

        $key = 'refresh_' . $cacheKey;
        $bestaand = $this->cache->get($key);
        if ($bestaand !== null) {
            return false;
        }

        $mine = bin2hex(random_bytes(8));
        $this->cache->set($key, $mine, self::REFRESH_LOCK_TTL);

        // Read back: two callers can pass the check above in the same instant,
        // and only the one whose value survived may refresh. Same shape as the
        // singleflight lock above, for the same reason.
        $gewonnen = $this->cache->get($key);

        return $gewonnen === $mine;
    }

    /**
     * The share token belongs in the key because the cached body carries the
     * image URLs, and those are route-specific. See FeedResponseReader::cacheKey().
     * The saved connection belongs in it too, so a save reaches readers and Test connection now, not after CACHE_TTL.
     */
    private function buildCacheKey(string $sourceType, array $config, ?string $userId = null): string {
        $connection = $this->getConnection((string) ($config['connectionId'] ?? ''), true); // null for RSS
        return $this->responses->cacheKey($sourceType, $config + ($connection !== null ? ['connection' => md5((string) json_encode($connection))] : []), $userId, $this->imageProxy->getShareToken());
    }
}
