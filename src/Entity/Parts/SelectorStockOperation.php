<?php

declare(strict_types=1);

namespace App\Entity\Parts;

use App\Repository\Parts\SelectorStockOperationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: SelectorStockOperationRepository::class)]
#[ORM\Table(name: 'selector_stock_operations')]
#[ORM\UniqueConstraint(name: 'uniq_selector_stock_operation_key', columns: ['actor_namespace', 'operation_key'])]
#[ORM\Index(name: 'selector_stock_operation_target_idx', columns: ['part_id', 'record_id'])]
class SelectorStockOperation
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_REJECTED = 'rejected';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\Column(name: 'actor_namespace', type: Types::STRING, length: 32)]
    private string $namespace;

    #[ORM\Column(name: 'operation_id', type: Types::STRING, length: 80)]
    private string $operationId;

    #[ORM\Column(name: 'operation_key', type: Types::STRING, length: 80)]
    private string $operationKey;

    #[ORM\Column(name: 'request_hash', type: Types::STRING, length: 64)]
    private string $requestHash;

    #[ORM\Column(name: 'part_id', type: Types::BIGINT)]
    private int $partId;

    #[ORM\Column(name: 'record_id', type: Types::BIGINT)]
    private int $recordId;

    #[ORM\Column(type: Types::STRING, length: 8)]
    private string $direction;

    #[ORM\Column(type: Types::BIGINT)]
    private int $quantity;

    #[ORM\Column(name: 'actor_token_id', type: Types::INTEGER, nullable: true)]
    private ?int $actorTokenId;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $code = 'pending';

    #[ORM\Column(name: 'evidence_reference', type: Types::STRING, length: 100, nullable: true)]
    private ?string $evidenceReference = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $location = null;

    #[ORM\Column(name: 'before_amount', type: Types::BIGINT, nullable: true)]
    private ?int $beforeAmount = null;

    #[ORM\Column(name: 'after_amount', type: Types::BIGINT, nullable: true)]
    private ?int $afterAmount = null;

    #[ORM\Column(name: 'confirmed_amount', type: Types::BIGINT, nullable: true)]
    private ?int $confirmedAmount = null;

    #[ORM\Column(name: 'target_observed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $targetObservedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $namespace,
        string $operationId,
        string $requestHash,
        int $partId,
        int $recordId,
        string $direction,
        int $quantity,
        ?int $actorTokenId,
    ) {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->namespace = $namespace;
        $this->operationId = $operationId;
        $this->operationKey = strtolower($operationId);
        $this->requestHash = $requestHash;
        $this->partId = $partId;
        $this->recordId = $recordId;
        $this->direction = $direction;
        $this->quantity = $quantity;
        $this->actorTokenId = $actorTokenId;
        $this->createdAt = $now;
        $this->updatedAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getNamespace(): string
    {
        return $this->namespace;
    }

    public function getOperationId(): string
    {
        return $this->operationId;
    }

    public function getOperationKey(): string
    {
        return $this->operationKey;
    }

    public function getRequestHash(): string
    {
        return $this->requestHash;
    }

    public function getPartId(): int
    {
        return $this->partId;
    }

    public function getRecordId(): int
    {
        return $this->recordId;
    }

    public function getDirection(): string
    {
        return $this->direction;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function getActorTokenId(): ?int
    {
        return $this->actorTokenId;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getEvidenceReference(): ?string
    {
        return $this->evidenceReference;
    }

    public function getLocation(): ?string
    {
        return $this->location;
    }

    public function getBeforeAmount(): ?int
    {
        return $this->beforeAmount;
    }

    public function getAfterAmount(): ?int
    {
        return $this->afterAmount;
    }

    public function getConfirmedAmount(): ?int
    {
        return $this->confirmedAmount;
    }

    public function getTargetObservedAt(): ?\DateTimeImmutable
    {
        return $this->targetObservedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function settle(
        string $status,
        string $code,
        string $evidenceReference,
        ?string $location,
        ?int $beforeAmount,
        ?int $afterAmount,
        ?int $confirmedAmount = null,
        ?\DateTimeImmutable $targetObservedAt = null,
    ): void {
        $this->status = $status;
        $this->code = $code;
        $this->evidenceReference = $evidenceReference;
        $this->location = $location;
        $this->beforeAmount = $beforeAmount;
        $this->afterAmount = $afterAmount;
        $this->confirmedAmount = $confirmedAmount;
        $this->targetObservedAt = $targetObservedAt;
        $this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
