<?php

declare(strict_types=1);

namespace App\Repository\Parts;

use App\Entity\Parts\SelectorStockOperation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SelectorStockOperation>
 */
class SelectorStockOperationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SelectorStockOperation::class);
    }

    public function findOneByOperationKey(string $namespace, string $operationId): ?SelectorStockOperation
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT id FROM selector_stock_operations WHERE actor_namespace = ? AND operation_key = ?',
            [$namespace, strtolower($operationId)]
        );
        if ($row === false) {
            return null;
        }

        $operation = $this->find((int) $row['id']);

        return $operation instanceof SelectorStockOperation ? $operation : null;
    }

}
