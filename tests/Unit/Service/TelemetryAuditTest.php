<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service;

use OCA\IntraVox\Service\LicenseService;
use OCA\IntraVox\Service\TelemetryService;
use OCA\IntraVox\Service\UserCountService;
use OCA\IntraVox\Tests\Unit\AuditLog\RecordsAuditEvents;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TelemetryAuditTest extends TestCase {
    use RecordsAuditEvents;

    private function service(string $stored): TelemetryService {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturn($stored);

        return new TelemetryService(
            $this->createMock(IClientService::class),
            $config,
            $this->createMock(LoggerInterface::class),
            $this->createMock(LicenseService::class),
            $this->createMock(UserCountService::class),
            $this->recordingAuditLogger(),
        );
    }

    public function testTurningTelemetryOffIsAudited(): void {
        $this->service('true')->setEnabled(false);

        $event = $this->assertAudited('intravox.telemetry.updated', ['enabled' => false]);
        $this->assertSame('Telemetry was turned off', $event->getLogMessage());
    }

    public function testTurningTelemetryOnIsAudited(): void {
        $this->service('false')->setEnabled(true);

        $event = $this->assertAudited('intravox.telemetry.updated', ['enabled' => true]);
        $this->assertSame('Telemetry was turned on', $event->getLogMessage());
    }

    public function testUnchangedValueIsNotAudited(): void {
        $this->service('true')->setEnabled(true);

        $this->assertNotAudited();
    }
}
