<?php

declare(strict_types=1);

namespace App\ApiPlatform;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\Parts\PartLot;
use App\Services\Parts\StockVersion;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\PreconditionFailedHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class PartLotPatchProcessor implements ProcessorInterface
{
    private const STOCK_FIELDS = ['amount', 'instock_unknown', 'instockUnknown', 'storage_location', 'storageLocation', 'part'];

    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private RequestStack $requestStack,
        private TranslatorInterface $translator,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data instanceof PartLot) {
            return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        }

        $request = $this->requestStack->getCurrentRequest();
        $previous = $context['previous_data'] ?? null;
        if ($request !== null && StockPatchInspector::containsAny($request, self::STOCK_FIELDS)) {
            $expected = StockVersion::normalizeHeaderToken($request->headers->get('If-Match'));
            if ($expected === null) {
                throw new HttpException(428, $this->translator->trans('stock.if_match_required'));
            }

            if ($previous instanceof PartLot
                && $previous->getPart()?->getID() !== $data->getPart()?->getID()) {
                throw new ConflictHttpException($this->translator->trans('stock.ownership_change_denied'));
            }

            $versionSource = $previous instanceof PartLot ? $previous : $data;
            if (!hash_equals(StockVersion::forLot($versionSource), $expected)) {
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
