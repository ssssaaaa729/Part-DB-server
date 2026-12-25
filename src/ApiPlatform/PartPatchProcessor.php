<?php

declare(strict_types=1);

namespace App\ApiPlatform;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Parts\Part;
use App\Services\Parts\StockVersion;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class PartPatchProcessor implements ProcessorInterface
{
    private const STOCK_FIELDS = ['partLots', 'part_lots', 'partUnit', 'part_unit'];

    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private readonly RequestStack $requestStack,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data instanceof Part) {
            return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        }

        $request = $this->requestStack->getCurrentRequest();
        if ($request instanceof Request && StockPatchInspector::containsAny($request, self::STOCK_FIELDS)) {
            $expected = StockVersion::normalizeHeaderToken($request->headers->get('If-Match'));
            if ($expected === null) {
                throw new HttpException(428, $this->translator->trans('stock.if_match_required'));
            }
            if (!hash_equals(StockVersion::forPart($data), $expected)) {
                throw new PreconditionFailedHttpException($this->translator->trans('stock.version_conflict'));
            }
        }

        try {
            return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        } catch (OptimisticLockException) {
            throw new PreconditionFailedHttpException($this->translator->trans('stock.version_conflict'));
        }
    }
}
