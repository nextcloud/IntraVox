<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service;

use OCA\IntraVox\Service\PageLockService;
use OCA\IntraVox\Tests\Unit\AuditLog\RecordsAuditEvents;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PageLockForceReleaseAuditTest extends TestCase {
    use RecordsAuditEvents;

    /**
     * @param list<int> $statementResults rows affected by each executeStatement() call, in order
     * @param array<string, string>|false $lockRow row returned by the lock lookup
     */
    private function service(array $statementResults, array|false $lockRow): PageLockService {
        $qb = new class($statementResults, $lockRow) {
            public function __construct(private array $statementResults, private array|false $row) {
            }
            public function __call(string $name, array $arguments): self {
                return $this;
            }
            public function executeStatement(): int {
                return array_shift($this->statementResults);
            }
            public function executeQuery(): object {
                return new class($this->row) {
                    public function __construct(private array|false $row) {
                    }
                    public function fetch(): array|false {
                        return $this->row;
                    }
                    public function closeCursor(): void {
                    }
                };
            }
        };
        $db = $this->createMock(IDBConnection::class);
        $db->method('getQueryBuilder')->willReturn($qb);

        return new PageLockService($db, $this->createMock(LoggerInterface::class), $this->recordingAuditLogger());
    }

    public function testForceReleaseAuditsPageAndLockOwner(): void {
        $lockRow = ['user_id' => 'alice', 'display_name' => 'Alice', 'created_at' => '', 'updated_at' => ''];

        $this->assertTrue($this->service([0, 1], $lockRow)->forceReleaseLock('page-1', 'admin'));

        $this->assertAudited('intravox.page_lock.force_released', ['pageId' => 'page-1', 'lockOwner' => 'alice']);
    }

    public function testForceReleaseWithoutLockIsNotAudited(): void {
        $this->assertFalse($this->service([0, 0], false)->forceReleaseLock('page-1', 'admin'));

        $this->assertNotAudited();
    }
}
