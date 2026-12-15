<?php
declare(strict_types=1);

namespace OCA\IntraVox\Controller;

use OCA\IntraVox\AuditLog\AuditLogger;
use OCA\IntraVox\Service\BulkOperationService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * API Controller for bulk operations on IntraVox pages
 *
 * Provides endpoints for:
 * - Bulk delete
 * - Bulk move
 * - Bulk update
 * - Operation validation (dry-run)
 *
 * All bulk operations require admin privileges for security.
 */
class BulkController extends Controller {
    use ChecksAdminAccess;
    use ApiErrorTrait;

    public function __construct(
        string $appName,
        IRequest $request,
        private BulkOperationService $bulkService,
        private IUserSession $userSession,
        private IGroupManager $groupManager,
        private LoggerInterface $logger,
        private AuditLogger $auditLogger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Get the logger instance for ApiErrorTrait.
     */
    protected function getLogger(): LoggerInterface {
        return $this->logger;
    }


    /**
     * Validate a bulk operation without executing it
     *
     * Returns which pages can be operated on and which will fail.
     * Admin only.
     *
     * @param array $pageIds Array of page unique IDs
     * @param string $operation Operation type: 'delete', 'move', 'update'
     * @return DataResponse
     */
    // The dry run: same 100-page resolution as the real thing, so it deserves a
    // limit too. Looser than the mutating pair, because a migration checks before
    // it acts and that is behaviour worth keeping cheap.
    #[UserRateLimit(limit: 20, period: 60)]
    public function validateOperation(array $pageIds, string $operation): DataResponse {
        if (!$this->isAdmin()) {
            return $this->forbiddenResponse('Admin access required for bulk operations');
        }

        try {
            if (empty($pageIds)) {
                return $this->clientErrorResponse('No page IDs provided');
            }

            if (!in_array($operation, ['delete', 'move', 'update'])) {
                return $this->clientErrorResponse('Invalid operation. Must be: delete, move, or update');
            }

            $validation = $this->bulkService->validateBatchPermissions($pageIds, $operation);

            return new DataResponse([
                'success' => true,
                'operation' => $operation,
                'total' => count($pageIds),
                'canProceed' => count($validation['valid']),
                'willFail' => count($validation['invalid']),
                'valid' => $validation['valid'],
                'invalid' => $validation['invalid']
            ]);
        } catch (\InvalidArgumentException $e) {
            return $this->clientErrorResponse($e->getMessage());
        } catch (\Exception $e) {
            return $this->safeErrorResponse(
                $e,
                'Bulk validation failed. Please try again.',
                Http::STATUS_INTERNAL_SERVER_ERROR,
                ['operation' => $operation]
            );
        }
    }

    /**
     * Bulk delete pages
     * Admin only.
     *
     * Request body:
     * {
     *   "pageIds": ["page-xxx", "page-yyy"],
     *   "deleteChildren": true,
     *   "dryRun": false
     * }
     *
     * @return DataResponse
     */
    #[UserRateLimit(limit: 5, period: 60)]
    public function deletePages(): DataResponse {
        if (!$this->isAdmin()) {
            return $this->forbiddenResponse('Admin access required for bulk operations');
        }

        try {
            $pageIds = $this->request->getParam('pageIds', []);
            $deleteChildren = $this->request->getParam('deleteChildren', true);
            $dryRun = $this->request->getParam('dryRun', false);

            if (empty($pageIds) || !is_array($pageIds)) {
                return $this->clientErrorResponse('pageIds must be a non-empty array');
            }

            // Dry run just validates
            if ($dryRun) {
                return $this->validateOperation($pageIds, 'delete');
            }

            $result = $this->bulkService->bulkDelete($pageIds, $deleteChildren);

            $this->auditLogger->log(
                'intravox.pages.deleted',
                'Bulk delete of pages %s: %s deleted, %s failed',
                [
                    'pageIds' => implode(',', $pageIds),
                    'deleted' => $result->successCount,
                    'failed' => $result->failCount,
                ],
            );

            return new DataResponse(
                $result->toArray(),
                $result->isSuccess() ? Http::STATUS_OK : Http::STATUS_MULTI_STATUS
            );
        } catch (\InvalidArgumentException $e) {
            return $this->clientErrorResponse($e->getMessage());
        } catch (\Exception $e) {
            return $this->safeErrorResponse(
                $e,
                'Bulk delete operation failed. Please try again.',
                Http::STATUS_INTERNAL_SERVER_ERROR,
                ['operation' => 'delete']
            );
        }
    }

    /**
     * Bulk move pages to a new parent
     * Admin only.
     *
     * Request body:
     * {
     *   "pageIds": ["page-xxx", "page-yyy"],
     *   "targetParentId": "page-zzz",
     *   "dryRun": false
     * }
     *
     * @return DataResponse
     */
    #[UserRateLimit(limit: 5, period: 60)]
    public function movePages(): DataResponse {
        if (!$this->isAdmin()) {
            return $this->forbiddenResponse('Admin access required for bulk operations');
        }

        try {
            $pageIds = $this->request->getParam('pageIds', []);
            $targetParentId = $this->request->getParam('targetParentId');
            $dryRun = $this->request->getParam('dryRun', false);

            if (empty($pageIds) || !is_array($pageIds)) {
                return $this->clientErrorResponse('pageIds must be a non-empty array');
            }

            if (empty($targetParentId)) {
                return $this->clientErrorResponse('targetParentId is required');
            }

            // Dry run just validates
            if ($dryRun) {
                return $this->validateOperation($pageIds, 'move');
            }

            $result = $this->bulkService->bulkMove($pageIds, $targetParentId);

            $user = $this->userSession->getUser();
            $this->logger->info('IntraVox Audit: Bulk move by ' . ($user ? $user->getUID() : 'unknown'), [
                'pageIds' => $pageIds,
                'targetParentId' => $targetParentId,
                'total' => $result->successCount + $result->failCount,
                'moved' => $result->successCount,
                'failed' => $result->failCount,
                'targetParentId' => $targetParentId
            ]);

            return new DataResponse(
                $result->toArray(),
                $result->isSuccess() ? Http::STATUS_OK : Http::STATUS_MULTI_STATUS
            );
        } catch (\InvalidArgumentException $e) {
            return $this->clientErrorResponse($e->getMessage());
        } catch (\Exception $e) {
            return $this->safeErrorResponse(
                $e,
                'Bulk move operation failed. Please try again.',
                Http::STATUS_INTERNAL_SERVER_ERROR,
                ['operation' => 'move']
            );
        }
    }

    /**
     * Bulk update page properties
     * Admin only.
     *
     * Request body:
     * {
     *   "pageIds": ["page-xxx", "page-yyy"],
     *   "updates": {
     *     "metadata": { "category": "news" }
     *   },
     *   "dryRun": false
     * }
     *
     * @return DataResponse
     */
    // Was the only mutating bulk endpoint without a limit, next to delete and
    // move which both carry 5/60. Nothing about update makes it cheaper.
    #[UserRateLimit(limit: 5, period: 60)]
    public function updatePages(): DataResponse {
        if (!$this->isAdmin()) {
            return $this->forbiddenResponse('Admin access required for bulk operations');
        }

        try {
            $pageIds = $this->request->getParam('pageIds', []);
            $updates = $this->request->getParam('updates', []);
            $dryRun = $this->request->getParam('dryRun', false);

            if (empty($pageIds) || !is_array($pageIds)) {
                return $this->clientErrorResponse('pageIds must be a non-empty array');
            }

            if (empty($updates) || !is_array($updates)) {
                return $this->clientErrorResponse('updates must be a non-empty object');
            }

            // Dry run just validates
            if ($dryRun) {
                return $this->validateOperation($pageIds, 'update');
            }

            $result = $this->bulkService->bulkUpdate($pageIds, $updates);

            $user = $this->userSession->getUser();
            $this->logger->info('IntraVox Audit: Bulk update by ' . ($user ? $user->getUID() : 'unknown'), [
                'pageIds' => $pageIds,
                'total' => $result->successCount + $result->failCount,
                'updated' => $result->successCount,
                'failed' => $result->failCount,
                'updateFields' => array_keys($updates)
            ]);

            return new DataResponse(
                $result->toArray(),
                $result->isSuccess() ? Http::STATUS_OK : Http::STATUS_MULTI_STATUS
            );
        } catch (\InvalidArgumentException $e) {
            return $this->clientErrorResponse($e->getMessage());
        } catch (\Exception $e) {
            return $this->safeErrorResponse(
                $e,
                'Bulk update operation failed. Please try again.',
                Http::STATUS_INTERNAL_SERVER_ERROR,
                ['operation' => 'update']
            );
        }
    }
}
