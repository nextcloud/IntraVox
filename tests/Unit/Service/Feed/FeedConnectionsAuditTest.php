<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Feed;

use OCA\IntraVox\Service\FeedReaderService;
use OCA\IntraVox\Tests\Unit\AuditLog\RecordsAuditEvents;
use OCP\IConfig;
use OCP\Security\ICrypto;
use PHPUnit\Framework\TestCase;

class FeedConnectionsAuditTest extends TestCase {
    use RecordsAuditEvents;

    public function testSavingConnectionsAuditsOnlyTheirIds(): void {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturn('[]');
        $config->expects($this->once())->method('setAppValue');
        $crypto = $this->createMock(ICrypto::class);
        $crypto->method('encrypt')->willReturn('encrypted');

        $service = (new \ReflectionClass(FeedReaderService::class))->newInstanceWithoutConstructor();
        foreach (['config' => $config, 'crypto' => $crypto, 'auditLogger' => $this->recordingAuditLogger()] as $name => $value) {
            (new \ReflectionProperty(FeedReaderService::class, $name))->setValue($service, $value);
        }

        $service->saveConnections([
            ['id' => 'conn-1', 'type' => 'moodle', 'baseUrl' => 'https://lms.example.com/?key=x', 'token' => 'secret-token'],
            ['id' => 'conn-2', 'type' => 'jira', 'clientId' => 'client', 'clientSecret' => 'secret'],
        ]);

        $this->assertAudited('intravox.feed_connections.updated', ['connectionIds' => 'conn-1,conn-2']);
    }
}
