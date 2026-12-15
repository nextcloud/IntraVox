<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\AuditLog;

use OCA\IntraVox\AuditLog\AuditLogger;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Builds a real AuditLogger on a recording event dispatcher and asserts on the
 * audit events it dispatched.
 */
trait RecordsAuditEvents {
    /** @var list<CriticalActionPerformedEvent> */
    private array $auditEvents = [];

    private function recordingAuditLogger(): AuditLogger {
        $this->auditEvents = [];
        $dispatcher = $this->createMock(IEventDispatcher::class);
        $dispatcher->method('dispatchTyped')->willReturnCallback(function ($event): void {
            $this->auditEvents[] = $event;
        });
        return new AuditLogger($dispatcher);
    }

    /**
     * Asserts that exactly one audit event was dispatched, with the given operation and parameters.
     *
     * @param array<string, string|int|bool> $parameters
     */
    private function assertAudited(string $operation, array $parameters): CriticalActionPerformedEvent {
        $this->assertCount(1, $this->auditEvents);
        $event = $this->auditEvents[0];
        $this->assertSame($operation, $event->getOperation());
        $this->assertSame($parameters, $event->getParameters());
        $this->assertSame(
            count(array_filter($parameters, fn ($value): bool => !is_bool($value))),
            substr_count($event->getLogMessage(), '%s'),
        );
        return $event;
    }

    private function assertNotAudited(): void {
        $this->assertSame([], $this->auditEvents);
    }
}
