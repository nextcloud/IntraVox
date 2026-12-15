<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Controller;

use OCA\IntraVox\Controller\SettingsApiController;
use OCA\IntraVox\Service\EngagementSettingsService;
use OCA\IntraVox\Service\PublicationSettingsService;
use OCA\IntraVox\Service\TelemetryService;
use OCA\IntraVox\Service\VideoDomainPolicy;
use OCA\IntraVox\Tests\Mocks\MockGroupManager;
use OCA\IntraVox\Tests\Mocks\MockUserSession;
use OCA\IntraVox\Tests\Unit\AuditLog\RecordsAuditEvents;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PublicSharePeopleAuditTest extends TestCase {
    use RecordsAuditEvents;

    private function controller(string $uid): SettingsApiController {
        return new SettingsApiController(
            'intravox',
            $this->createMock(IRequest::class),
            $this->createMock(EngagementSettingsService::class),
            $this->createMock(PublicationSettingsService::class),
            $this->createMock(TelemetryService::class),
            new VideoDomainPolicy(),
            $this->createMock(IConfig::class),
            MockGroupManager::withAdmin('admin'),
            MockUserSession::loggedInAs($uid),
            $this->createMock(LoggerInterface::class),
            $this->createMock(IL10N::class),
            $this->recordingAuditLogger(),
        );
    }

    public function testChangingTheSettingIsAudited(): void {
        $response = $this->controller('admin')->setPublicSharePeopleSetting();

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $event = $this->assertAudited('intravox.public_share_people.updated', ['allowed' => false]);
        $this->assertSame('People widgets on public shares were forbidden', $event->getLogMessage());
    }

    public function testRefusedChangeIsNotAudited(): void {
        $response = $this->controller('user')->setPublicSharePeopleSetting();

        $this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
        $this->assertNotAudited();
    }
}
