<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\SelectorStockOperation;
use App\Entity\Parts\StorageLocation;
use App\Repository\Parts\SelectorStockOperationRepository;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Durable, atomic bridge contract for Selector stock movements.
 *
 * Stock mutation, operation identity and terminal result are committed in one
 * database transaction. The operation row is an audit/deduplication record,
 * not a second inventory balance.
 */
final class SelectorStockService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SelectorStockOperationRepository $operationRepository,
        private readonly PartLotWithdrawAddHelper $withdrawAddHelper,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array{part_id:int,record_id:int,location:string,unit:string,mode:string,amount:?int,version:string}|null
     */
    public function getTarget(int $recordId): ?array
    {
        $lot = $this->entityManager->find(PartLot::class, $recordId);
        if (!$lot instanceof PartLot) {
            return null;
        }

        $part = $lot->getPart();
        if (!$part instanceof Part) {
            return null;
        }

        return $this->buildTarget($lot, $part);
    }

    public function getLot(int $recordId): ?PartLot
    {
        $lot = $this->entityManager->find(PartLot::class, $recordId);

        return $lot instanceof PartLot ? $lot : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lookup(string $namespace, string $operationId): ?array
    {
        $operation = $this->operationRepository->findOneByOperationKey($namespace, $operationId);
        if (!$operation instanceof SelectorStockOperation) {
            return null;
        }

        $lot = $this->entityManager->find(PartLot::class, $operation->getRecordId());
        if ($lot instanceof PartLot && !$this->authorizationChecker->isGranted('read', $lot)) {
            return null;
        }

        return $this->receipt($operation);
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(
        string $namespace,
        ?int $actorTokenId,
        SelectorStockOperationRequest $request,
    ): array {
        $existing = $this->operationRepository->findOneByOperationKey($namespace, $request->operationId);
        if ($existing instanceof SelectorStockOperation) {
            return $this->reuseOperation($existing, $request);
        }

        for ($attempt = 0; $attempt < 3; ++$attempt) {
            try {
                return $this->entityManager->wrapInTransaction(
                    fn (): array => $this->executeInTransaction($namespace, $actorTokenId, $request)
                );
            } catch (UniqueConstraintViolationException) {
                $this->entityManager->clear();
                $existing = $this->operationRepository->findOneByOperationKey($namespace, $request->operationId);
                if ($existing instanceof SelectorStockOperation) {
                    return $this->reuseOperation($existing, $request);
                }
            } catch (RetryableException|OptimisticLockException) {
                $this->entityManager->clear();
            }
        }

        throw new \RuntimeException('Could not complete the stock operation safely.');
    }

    /**
     * @return array<string, mixed>
     */
    private function executeInTransaction(
        string $namespace,
        ?int $actorTokenId,
        SelectorStockOperationRequest $request,
    ): array {
        $existing = $this->operationRepository->findOneByOperationKey($namespace, $request->operationId);
        if ($existing instanceof SelectorStockOperation) {
            return $this->reuseOperation($existing, $request);
        }

        $operation = new SelectorStockOperation(
            $namespace,
            $request->operationId,
            $request->requestHash,
            $request->partId,
            $request->recordId,
            $request->direction,
            $request->quantity,
            $actorTokenId,
        );
        $this->entityManager->persist($operation);
        // Claiming the unique operation key first also obtains SQLite's write lock.
        $this->entityManager->flush();

        $connection = $this->entityManager->getConnection();
        $actualPartId = $connection->fetchOne(
            'SELECT id_part FROM part_lots WHERE id = ?',
            [$request->recordId]
        );
        if ($actualPartId === false) {
            return $this->reject($operation, 'target_changed');
        }

        $postgres = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        if ($postgres) {
            // Lock base rows in the existing order, then reload separately. Doctrine's eager
            // load of nullable associations must not be part of the PostgreSQL FOR UPDATE.
            $lockedPartId = $connection->fetchOne('SELECT id FROM parts WHERE id = ? FOR UPDATE', [$actualPartId]);
            if ($lockedPartId === false) {
                return $this->reject($operation, 'target_changed');
            }
            $lockedOwner = $connection->fetchOne('SELECT id_part FROM part_lots WHERE id = ? FOR UPDATE', [$request->recordId]);
            if ($lockedOwner === false || (int) $lockedOwner !== (int) $actualPartId) {
                return $this->reject($operation, 'target_changed');
            }
        }
        $lockMode = $postgres ? LockMode::NONE : LockMode::PESSIMISTIC_WRITE;
        $part = $this->entityManager->find(Part::class, (int) $actualPartId, $lockMode);
        $lot = $this->entityManager->find(PartLot::class, $request->recordId, $lockMode);
        if ($postgres && $part instanceof Part && $lot instanceof PartLot) {
            $this->entityManager->refresh($part);
            $this->entityManager->refresh($lot);
        }
        if (!$part instanceof Part || !$lot instanceof PartLot || $lot->getPart()?->getID() !== $part->getID()) {
            return $this->reject($operation, 'target_changed');
        }

        if (!$this->lockLocationChain($lot->getStorageLocation(), $postgres)) {
            return $this->reject($operation, 'target_changed');
        }

        if (!$this->authorizationChecker->isGranted('read', $lot)) {
            return $this->reject($operation, 'upstream_denied');
        }

        $authorizationAttribute = $request->direction === 'take' ? 'withdraw' : 'add';
        if (!$this->authorizationChecker->isGranted($authorizationAttribute, $lot)) {
            return $this->reject($operation, 'upstream_denied');
        }

        $current = $this->buildTarget($lot, $part);
        $observedAmount = $current['mode'] === 'counted' ? $current['amount'] : null;
        if ($current['unit'] !== 'piece') {
            return $this->reject($operation, 'unsupported_unit', $current['location']);
        }
        if ($current['mode'] === 'unknown') {
            return $this->reject($operation, 'unknown_stock', $current['location']);
        }
        if ($current['mode'] !== 'counted' || $current['amount'] === null) {
            return $this->reject($operation, 'target_changed', $current['location']);
        }

        $expectedMatches = $request->partId === $current['part_id']
            && $request->recordId === $current['record_id']
            && $request->expectedPartId === $current['part_id']
            && $request->expectedRecordId === $current['record_id']
            && $request->expectedLocation === $current['location']
            && $request->expectedUnit === $current['unit']
            && $request->expectedMode === $current['mode']
            && $request->expectedAmount === $current['amount']
            && hash_equals($request->expectedVersion, $current['version']);
        if (!$expectedMatches) {
            return $this->reject($operation, 'target_changed', $current['location'], $observedAmount);
        }

        $before = $current['amount'];
        if ($request->direction === 'take' && $before < $request->quantity) {
            return $this->reject($operation, 'insufficient_stock', $current['location'], $before);
        }
        if ($request->direction === 'return'
            && $before > SelectorStockOperationRequest::MAX_SAFE_INTEGER - $request->quantity) {
            return $this->reject($operation, 'quantity_overflow', $current['location'], $before);
        }

        if ($request->direction === 'return' && !$this->withdrawAddHelper->canAdd($lot)) {
            return $this->reject($operation, 'location_full', $current['location'], $before);
        }
        if ($request->direction === 'take' && !$this->withdrawAddHelper->canWithdraw($lot)) {
            return $this->reject($operation, 'target_changed', $current['location'], $before);
        }

        $after = $request->direction === 'take'
            ? $before - $request->quantity
            : $before + $request->quantity;
        $comment = $this->translator->trans('stock.operation_log_comment', [
            '%operation_id%' => $request->operationId,
        ]);
        if ($request->direction === 'take') {
            $this->withdrawAddHelper->withdraw($lot, (float) $request->quantity, $comment);
        } else {
            $this->withdrawAddHelper->add($lot, (float) $request->quantity, $comment);
        }

        $operation->settle(
            SelectorStockOperation::STATUS_SUCCEEDED,
            'ok',
            $this->evidenceReference($operation),
            $current['location'],
            $before,
            $after,
        );
        $this->entityManager->flush();

        return $this->receipt($operation);
    }

    private function lockLocationChain(?StorageLocation $location, bool $postgres): bool
    {
        if (!$location instanceof StorageLocation) {
            return true;
        }

        $byId = [];
        $cursor = $location;
        for ($i = 0; $cursor instanceof StorageLocation && $i < 100; ++$i) {
            $id = $cursor->getID();
            if ($id === null || isset($byId[$id])) {
                break;
            }
            $byId[$id] = $cursor;
            $parent = $cursor->getParent();
            $cursor = $parent instanceof StorageLocation ? $parent : null;
        }

        ksort($byId);
        $lockMode = $postgres ? LockMode::NONE : LockMode::PESSIMISTIC_WRITE;
        foreach ($byId as $id => $_location) {
            if ($postgres && $this->entityManager->getConnection()->fetchOne(
                'SELECT id FROM storelocations WHERE id = ? FOR UPDATE',
                [$id],
            ) === false) {
                return false;
            }
            $managed = $this->entityManager->find(StorageLocation::class, $id);
            if ($managed instanceof StorageLocation) {
                $this->entityManager->refresh($managed, $lockMode);
            } elseif ($postgres) {
                return false;
            }
        }
        if (!$postgres) {
            $this->entityManager->refresh($location, $lockMode);

            return true;
        }

        // A parent may have changed while waiting for its lock. Never use an unlocked path.
        $seen = [];
        for ($cursor = $location; $cursor instanceof StorageLocation; $cursor = $cursor->getParent()) {
            $id = $cursor->getID();
            if ($id === null || !isset($byId[$id]) || isset($seen[$id])) {
                return false;
            }
            $seen[$id] = true;
        }

        return true;
    }

    /**
     * @return array{part_id:int,record_id:int,location:string,unit:string,mode:string,amount:?int,version:string}
     */
    private function buildTarget(PartLot $lot, Part $part): array
    {
        $location = $lot->getStorageLocation();
        $locationPath = $location instanceof StorageLocation ? $location->getFullPath() : '';

        if ($part->getPartUnit() !== null) {
            $unit = 'unsupported';
        } elseif ($locationPath === '') {
            $unit = 'unverified';
        } else {
            $unit = 'piece';
        }

        $rawAmount = $lot->getStoredAmount();
        $validAmount = is_finite($rawAmount)
            && $rawAmount >= 0.0
            && $rawAmount <= (float) SelectorStockOperationRequest::MAX_SAFE_INTEGER
            && floor($rawAmount) === $rawAmount;

        if ($lot->isInstockUnknown()) {
            $mode = 'unknown';
            $amount = null;
        } elseif ($validAmount) {
            $mode = 'counted';
            $amount = (int) $rawAmount;
        } else {
            $mode = 'invalid';
            $amount = null;
        }

        return [
            'part_id' => (int) $part->getID(),
            'record_id' => (int) $lot->getID(),
            'location' => $locationPath,
            'unit' => $unit,
            'mode' => $mode,
            'amount' => $amount,
            'version' => StockVersion::forLot($lot),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reject(
        SelectorStockOperation $operation,
        string $code,
        ?string $location = null,
        ?int $confirmedAmount = null,
    ): array {
        $operation->settle(
            SelectorStockOperation::STATUS_REJECTED,
            $code,
            $this->evidenceReference($operation),
            $location,
            null,
            null,
            $confirmedAmount,
            $confirmedAmount !== null ? new \DateTimeImmutable('now', new \DateTimeZone('UTC')) : null,
        );
        $this->entityManager->flush();

        return $this->receipt($operation);
    }

    /**
     * @return array<string, mixed>
     */
    private function reuseOperation(SelectorStockOperation $existing, SelectorStockOperationRequest $request): array
    {
        if (!hash_equals($existing->getRequestHash(), $request->requestHash)) {
            throw new ConflictHttpException($this->translator->trans('stock.operation_conflict'));
        }

        $lot = $this->entityManager->find(PartLot::class, $existing->getRecordId());
        if ($lot instanceof PartLot && !$this->authorizationChecker->isGranted('read', $lot)) {
            throw new AccessDeniedHttpException($this->translator->trans('stock.access_denied'));
        }

        return $this->receipt($existing);
    }

    private function evidenceReference(SelectorStockOperation $operation): string
    {
        if ($operation->getId() === null) {
            throw new \LogicException('Stock operation must be persisted before creating its evidence reference.');
        }

        return sprintf('stock-operation:%d', $operation->getId());
    }

    /**
     * @return array<string, mixed>
     */
    private function receipt(SelectorStockOperation $operation): array
    {
        return [
            'operation_id' => $operation->getOperationId(),
            'part_id' => (int) $operation->getPartId(),
            'record_id' => (int) $operation->getRecordId(),
            'direction' => $operation->getDirection(),
            'quantity' => (int) $operation->getQuantity(),
            'status' => $operation->getStatus(),
            'code' => $operation->getCode(),
            'evidence_reference' => $operation->getEvidenceReference(),
            'location' => $operation->getLocation(),
            'before_amount' => $operation->getBeforeAmount(),
            'after_amount' => $operation->getAfterAmount(),
            'confirmed_amount' => $operation->getConfirmedAmount(),
            'target_observed_at' => $operation->getTargetObservedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }
}
