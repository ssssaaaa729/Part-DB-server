<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Keeps Part::$stockRevision monotonic for every stock-relevant ORM mutation.
 *
 * Doctrine's #[ORM\Version] fields then also make the resulting Part update
 * participate in optimistic locking, so a concurrent unit or lot change cannot
 * be missed by an earlier request.
 */
#[AsDoctrineListener(event: Events::onFlush, connection: 'default')]
final class StockRevisionSubscriber implements EventSubscriber
{
    public function getSubscribedEvents(): array
    {
        return [Events::onFlush];
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        $deletedParts = [];
        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof Part) {
                $deletedParts[spl_object_id($entity)] = true;
            }
        }

        $insertedParts = [];
        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Part) {
                $insertedParts[spl_object_id($entity)] = true;
            }
        }

        $touchedParts = [];
        $touchedLots = [];
        $addPart = static function (?Part $part) use (&$touchedParts, $deletedParts, $insertedParts): void {
            if (!$part instanceof Part) {
                return;
            }
            $oid = spl_object_id($part);
            if (isset($deletedParts[$oid]) || isset($insertedParts[$oid])) {
                return;
            }
            $touchedParts[$oid] = $part;
        };

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Part) {
                if (array_key_exists('partUnit', $uow->getEntityChangeSet($entity))) {
                    $addPart($entity);
                }
                continue;
            }
            if ($entity instanceof PartLot) {
                $changeSet = $uow->getEntityChangeSet($entity);
                $stockFields = array_flip(['amount', 'instock_unknown', 'storage_location', 'part', 'owner']);
                if (array_intersect_key($changeSet, $stockFields) === []) {
                    continue;
                }
                $touchedLots[spl_object_id($entity)] = $entity;
                $addPart($entity->getPart());
                if (isset($changeSet['part']) && $changeSet['part'][0] instanceof Part) {
                    $addPart($changeSet['part'][0]);
                }
            }
        }

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof PartLot) {
                $addPart($entity->getPart());
            }
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof PartLot) {
                $addPart($entity->getPart());
            }
        }

        $lotMeta = $em->getClassMetadata(PartLot::class);
        foreach ($touchedLots as $lot) {
            $lot->bumpStockRevision();
            $uow->recomputeSingleEntityChangeSet($lotMeta, $lot);
        }

        $partMeta = $em->getClassMetadata(Part::class);
        foreach ($touchedParts as $part) {
            $part->bumpStockRevision();
            $uow->recomputeSingleEntityChangeSet($partMeta, $part);
        }
    }
}
