<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Controller;

use OCA\IntraVox\Controller\LicenseController;
use OCA\IntraVox\Service\LicenseService;
use OCA\IntraVox\Service\TelemetryService;
use OCA\IntraVox\Tests\Mocks\MockGroupManager;
use OCA\IntraVox\Tests\Mocks\MockUserSession;
use OCA\IntraVox\Tests\Unit\AuditLog\RecordsAuditEvents;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LicenseKeyAuditTest extends TestCase {
    use RecordsAuditEvents;

    private LicenseService $licenseService;

    private function controller(string $licenseKey): LicenseController {
        $request = $this->createMock(IRequest::class);
        $request->method('getParam')->with('licenseKey')->willReturn($licenseKey);
        $this->licenseService = $this->createMock(LicenseService::class);

        return new LicenseController(
            'intravox',
            $request,
            $this->licenseService,
            $this->createMock(TelemetryService::class),
            $this->createMock(IConfig::class),
            MockUserSession::loggedInAs('admin'),
            MockGroupManager::withAdmin('admin'),
            $this->createMock(LoggerInterface::class),
            $this->recordingAuditLogger(),
        );
    }

    public function testUpdatingTheKeyIsAuditedWithoutTheKey(): void {
        $response = $this->controller('SECRET-KEY')->saveSettings();

        $this->assertSame(Http::STATUS_OK, $response->getStatus());
        $event = $this->assertAudited('intravox.license_key.updated', ['cleared' => false]);
        $this->assertSame('License key was updated', $event->getLogMessage());
    }

    public function testClearingTheKeyIsAudited(): void {
        $this->controller('  ')->saveSettings();

        $event = $this->assertAudited('intravox.license_key.updated', ['cleared' => true]);
        $this->assertSame('License key was cleared', $event->getLogMessage());
    }

    public function testFailedSaveIsNotAudited(): void {
        $controller = $this->controller('SECRET-KEY');
        $this->licenseService->method('setLicenseKey')->willThrowException(new \RuntimeException('db down'));

        $controller->saveSettings();

        $this->assertNotAudited();
    }
}
