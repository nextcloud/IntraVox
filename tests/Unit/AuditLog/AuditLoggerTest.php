<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\AuditLog;

use OCA\IntraVox\AuditLog\AuditLogger;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;

class AuditLoggerTest extends TestCase {
    public function testDispatchesCriticalActionEvent(): void {
        $dispatched = null;
        $dispatcher = $this->createMock(IEventDispatcher::class);
        $dispatcher->expects($this->once())
            ->method('dispatchTyped')
            ->willReturnCallback(function ($event) use (&$dispatched): void {
                $dispatched = $event;
            });

        (new AuditLogger($dispatcher))->log('intravox.page.deleted', 'Page %s was deleted', ['pageId' => 'page-1']);

        $this->assertInstanceOf(CriticalActionPerformedEvent::class, $dispatched);
        $this->assertSame('Page %s was deleted', $dispatched->getLogMessage());
        $this->assertSame(['pageId' => 'page-1'], $dispatched->getParameters());
        $this->assertFalse($dispatched->getObfuscateParameters());
        if (method_exists($dispatched, 'getOperation')) {
            $this->assertSame('intravox.page.deleted', $dispatched->getOperation());
        }
    }
}
