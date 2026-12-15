<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Language;

use OCA\IntraVox\Service\LanguageHomepageService;
use OCA\IntraVox\Service\SetupService;
use OCA\IntraVox\Tests\Unit\AuditLog\RecordsAuditEvents;
use OCP\Files\Folder;
use OCP\Files\Node;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LanguageRemovalAuditTest extends TestCase {
    use RecordsAuditEvents;

    private function service(bool $folderExists, ?Node $node = null): LanguageHomepageService {
        $root = $this->createMock(Folder::class);
        $root->method('nodeExists')->with('de')->willReturn($folderExists);
        $root->method('get')->with('de')->willReturn($node);
        $setup = $this->createMock(SetupService::class);
        $setup->method('getSharedFolder')->willReturn($root);

        return new LanguageHomepageService($setup, $this->createMock(LoggerInterface::class), $this->recordingAuditLogger());
    }

    public function testRemovingALanguageAuditsIt(): void {
        $node = $this->createMock(Node::class);
        $node->expects($this->once())->method('delete');

        $result = $this->service(true, $node)->removeLanguage('de');

        $this->assertTrue($result['removed']);
        $this->assertAudited('intravox.language_content.deleted', ['language' => 'de']);
    }

    public function testNothingToRemoveIsNotAudited(): void {
        $result = $this->service(false)->removeLanguage('de');

        $this->assertFalse($result['removed']);
        $this->assertNotAudited();
    }

    public function testFailedDeleteIsNotAudited(): void {
        $node = $this->createMock(Node::class);
        $node->method('delete')->willThrowException(new \RuntimeException('locked'));

        $result = $this->service(true, $node)->removeLanguage('de');

        $this->assertFalse($result['success']);
        $this->assertNotAudited();
    }
}
