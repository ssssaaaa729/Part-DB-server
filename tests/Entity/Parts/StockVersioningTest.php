<?php

declare(strict_types=1);

namespace App\Tests\Entity\Parts;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\MeasurementUnit;
use App\Entity\Parts\PartLot;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class StockVersioningTest extends WebTestCase
{
    public function testStockRelevantMutationsAdvanceOptimisticVersions(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $category = $em->getRepository(Category::class)->findOneBy(['name' => 'Node 1']);
        self::assertNotNull($category);

        $part = new Part();
        $part->setName('Stock version test');
        $part->setCategory($category);
        $lot = new PartLot();
        $lot->setAmount(10.0);
        $part->addPartLot($lot);
        $em->persist($part);
        $em->flush();

        self::assertSame(1, $part->getStockRevision());
        self::assertSame(1, $part->getStockVersion());
        self::assertSame(1, $lot->getStockVersion());

        $lot->setAmount(9.0);
        $em->flush();

        self::assertSame(2, $part->getStockRevision());
        self::assertSame(2, $part->getStockVersion());
        self::assertSame(2, $lot->getStockVersion());
        self::assertSame(2, $lot->getStockRevision());
        self::assertSame('v1-2-2', $lot->getStockVersionToken());

        $lot->setDescription('metadata-only change');
        $em->flush();
        self::assertSame(2, $lot->getStockRevision());
        self::assertSame('v1-2-2', $lot->getStockVersionToken());

        $part->setName('Renamed stock test');
        $em->flush();

        // Metadata-only edits must not invalidate in-flight stock commands.
        self::assertSame(2, $part->getStockRevision());
        self::assertSame('v1-2', $part->getStockVersionToken());
        self::assertSame(3, $part->getStockVersion());

        $unit = $em->getRepository(MeasurementUnit::class)->findOneBy(['name' => 'Node 1']);
        self::assertNotNull($unit);
        $part->setPartUnit($unit);
        $em->flush();

        self::assertSame(3, $part->getStockRevision());
        self::assertSame('v1-3', $part->getStockVersionToken());
        self::assertSame('v1-3-2', $lot->getStockVersionToken());
    }
}
