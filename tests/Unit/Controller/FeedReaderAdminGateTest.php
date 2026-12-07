<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Controller;

use OCA\IntraVox\Controller\FeedReaderController;
use OCA\IntraVox\Service\FeedReaderService;
use OCA\IntraVox\Service\PermissionService;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Characterizes the admin gate on FeedReaderController::setConnections() before
 * Phase 2 migrates it onto ChecksAdminAccess::isAdmin(). FeedReaderController is
 * the straggler that still calls groupManager->isAdmin($this->userId) directly;
 * the migration is only safe if the observable contract is unchanged, so this
 * pins it: null user -> 401, non-admin -> 403 'Admin access required',
 * admin -> delegates to the service.
 */
class FeedReaderAdminGateTest extends TestCase {

    private IGroupManager $groupManager;
    private IRequest $request;
    private IUserSession $userSession;
    private PermissionService $permissionService;

    /**
     * Build the controller. The IUserSession is passed so this test survives the
     * Phase-2 migration that adds it to the constructor; the current constructor
     * signature is matched via a variadic tail so both shapes work.
     */
    private function makeController(?string $userId, bool $isAdmin, ?FeedReaderService $service = null, bool $hasAccess = true): FeedReaderController {
        $service = $service ?? $this->createMock(FeedReaderService::class);
        $this->groupManager = $this->createMock(IGroupManager::class);
        $this->groupManager->method('isAdmin')->willReturn($isAdmin);
        $this->request = $this->createMock(IRequest::class);
        $this->request->method('getParam')->willReturn([]);
        $this->userSession = $this->createMock(IUserSession::class);
        $this->permissionService = $this->createMock(PermissionService::class);
        $this->permissionService->method('hasAccess')->willReturn($hasAccess);
        if ($userId !== null) {
            $user = $this->createMock(IUser::class);
            $user->method('getUID')->willReturn($userId);
            $this->userSession->method('getUser')->willReturn($user);
        } else {
            $this->userSession->method('getUser')->willReturn(null);
        }

        return $this->construct($service, $userId);
    }

    /**
     * Reflection-based constructor call that tolerates the IUserSession parameter
     * being present or absent, so the same test passes before AND after Phase 2.
     */
    private function construct(FeedReaderService $service, ?string $userId): FeedReaderController {
        $ref = new \ReflectionClass(FeedReaderController::class);
        $params = $ref->getConstructor()->getParameters();
        $args = [];
        foreach ($params as $p) {
            $type = $p->getType();
            $name = $type instanceof \ReflectionNamedType ? $type->getName() : '';
            $args[] = match (true) {
                $p->getName() === 'appName' => 'intravox',
                $name === IRequest::class => $this->request,
                $name === FeedReaderService::class => $service,
                $name === IGroupManager::class => $this->groupManager,
                $name === LoggerInterface::class => $this->createMock(LoggerInterface::class),
                $name === IUserSession::class => $this->userSession,
                $name === PermissionService::class => $this->permissionService,
                $p->getName() === 'userId' => $userId,
                default => $p->isOptional() ? $p->getDefaultValue() : null,
            };
        }
        return $ref->newInstanceArgs($args);
    }

    public function testAnonymousCallerGets401(): void {
        $res = $this->makeController(userId: null, isAdmin: false)->setConnections();

        $this->assertSame(Http::STATUS_UNAUTHORIZED, $res->getStatus());
        $this->assertSame(['error' => 'Authentication required'], $res->getData());
    }

    public function testNonAdminGets403AdminAccessRequired(): void {
        $res = $this->makeController(userId: 'bob', isAdmin: false)->setConnections();

        $this->assertSame(Http::STATUS_FORBIDDEN, $res->getStatus());
        $this->assertSame(['error' => 'Admin access required'], $res->getData());
    }

    public function testAdminReachesTheServiceAndGetsOk(): void {
        $service = $this->createMock(FeedReaderService::class);
        $service->expects($this->once())->method('saveConnections')->with([]);

        $res = $this->makeController(userId: 'admin', isAdmin: true, service: $service)->setConnections();

        $this->assertSame(Http::STATUS_OK, $res->getStatus());
        $this->assertSame(['status' => 'ok'], $res->getData());
    }

    // IV-14: the connector helpers use stored credentials, so they need an
    // IntraVox-access gate (not just authentication).

    public function testConnectorHelperAnonymousGets401(): void {
        $res = $this->makeController(userId: null, isAdmin: false)->getJiraProjects('conn');
        $this->assertSame(Http::STATUS_UNAUTHORIZED, $res->getStatus());
    }

    public function testConnectorHelperWithoutIntraVoxAccessGets403(): void {
        $service = $this->createMock(FeedReaderService::class);
        $service->expects($this->never())->method('getJiraProjects');

        $res = $this->makeController(userId: 'outsider', isAdmin: false, service: $service, hasAccess: false)
            ->getJiraProjects('conn');

        $this->assertSame(Http::STATUS_FORBIDDEN, $res->getStatus());
    }

    public function testConnectorHelperWithIntraVoxAccessReachesTheService(): void {
        $service = $this->createMock(FeedReaderService::class);
        $service->expects($this->once())->method('getJiraProjects')->willReturn(['projects' => []]);

        $res = $this->makeController(userId: 'member', isAdmin: false, service: $service, hasAccess: true)
            ->getJiraProjects('conn');

        $this->assertSame(Http::STATUS_OK, $res->getStatus());
    }

    // The feed reads run with stored connection credentials (an app token, an
    // admin web-service token), so being logged in is not enough: the caller
    // needs IntraVox access. An administrator passes too, because the admin
    // settings call the preview and the connection list, and an administrator
    // need not be a member of the IntraVox team folder.

    /** @return array<string, array{0: string}> */
    public static function feedReads(): array {
        return [
            'getFeed' => ['getFeed'],
            'getPreview' => ['getPreview'],
            'getFeedBatch' => ['getFeedBatch'],
            'getArticle' => ['getArticle'],
            'getConnections' => ['getConnections'],
            'proxyImage' => ['proxyImage'],
        ];
    }

    /** A controller whose request answers $params, and every other parameter with its default. */
    private function makeFeedReadController(string $userId, bool $isAdmin, bool $hasAccess, FeedReaderService $service, array $params = []): FeedReaderController {
        $this->groupManager = $this->createMock(IGroupManager::class);
        $this->groupManager->method('isAdmin')->willReturn($isAdmin);
        $this->request = $this->createMock(IRequest::class);
        $this->request->method('getParam')->willReturnCallback(fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default);
        $this->userSession = $this->createMock(IUserSession::class);
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn($userId);
        $this->userSession->method('getUser')->willReturn($user);
        $this->permissionService = $this->createMock(PermissionService::class);
        $this->permissionService->method('hasAccess')->willReturn($hasAccess);

        return $this->construct($service, $userId);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('feedReads')]
    public function testAFeedReadWithoutIntraVoxAccessIsRefusedBeforeTheService(string $endpoint): void {
        $service = $this->createMock(FeedReaderService::class);
        $service->expects($this->never())->method($this->anything());

        $res = $this->makeFeedReadController('outsider', isAdmin: false, hasAccess: false, service: $service)->$endpoint();

        $this->assertSame(Http::STATUS_FORBIDDEN, $res->getStatus());
        $this->assertSame(['error' => 'Access denied'], $res->getData());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('feedReads')]
    public function testAFeedReadWithIntraVoxAccessPassesTheGate(string $endpoint): void {
        $res = $this->makeFeedReadController('member', isAdmin: false, hasAccess: true, service: $this->createMock(FeedReaderService::class))->$endpoint();

        $this->assertNotSame(['error' => 'Access denied'], $res instanceof \OCP\AppFramework\Http\DataResponse ? $res->getData() : null);
        $this->assertNotSame(Http::STATUS_UNAUTHORIZED, $res->getStatus());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('feedReads')]
    public function testAnAdministratorOutsideTheTeamFolderPassesTheGate(string $endpoint): void {
        $res = $this->makeFeedReadController('admin', isAdmin: true, hasAccess: false, service: $this->createMock(FeedReaderService::class))->$endpoint();

        $this->assertNotSame(['error' => 'Access denied'], $res instanceof \OCP\AppFramework\Http\DataResponse ? $res->getData() : null);
        $this->assertNotSame(Http::STATUS_UNAUTHORIZED, $res->getStatus());
    }

    // Test connection in the admin settings calls the preview with refresh=1.
    // A test the feed cache can answer tests nothing: after a mapping change it
    // showed the old result for up to CACHE_TTL ("Connection OK — 0 items" for a
    // mapping that was already right). The editor's preview sends no refresh and
    // keeps using the cache.

    /** @return array<string, array{0: array<string, string>, 1: bool}> */
    public static function previewRefresh(): array {
        return [
            'Test connection, refresh=1' => [['refresh' => '1'], true],
            'editor preview, no refresh' => [[], false],
            'anything but 1' => [['refresh' => 'true'], false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('previewRefresh')]
    public function testThePreviewSkipsTheFeedCacheOnlyWhenAskedTo(array $params, bool $force): void {
        $service = $this->createMock(FeedReaderService::class);
        $service->expects($this->once())->method('fetchFeed')
            ->with('custom', $this->anything(), 3, 'admin', $this->anything(), $this->anything(), $this->anything(), $force)
            ->willReturn(['items' => []]);

        $params += ['sourceType' => 'custom', 'connectionId' => 'c1'];
        $res = $this->makeFeedReadController('admin', isAdmin: true, hasAccess: false, service: $service, params: $params)->getPreview();

        $this->assertSame(Http::STATUS_OK, $res->getStatus());
    }
}
