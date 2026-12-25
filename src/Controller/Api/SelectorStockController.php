<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Parts\PartLot;
use App\Security\ApiTokenAuthenticatedToken;
use App\Services\Parts\SelectorStockOperationRequest;
use App\Services\Parts\SelectorStockService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class SelectorStockController
{
    public function __construct(
        private SelectorStockService $stockService,
        private Security $security,
        private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/api/selector-stock-targets/{recordId}',
        name: 'api_selector_stock_target',
        requirements: ['recordId' => '\d+'],
        methods: ['GET'],
    )]
    public function target(int $recordId): JsonResponse
    {
        $this->requireApiToken();
        if ($recordId < 1 || $recordId > SelectorStockOperationRequest::MAX_SAFE_INTEGER) {
            return $this->error(422, 'invalid_record_id');
        }

        $lot = $this->stockService->getLot($recordId);
        if (!$lot instanceof PartLot) {
            return $this->error(404, 'target_not_found');
        }
        if (!$this->security->isGranted('read', $lot)) {
            return $this->error(403, 'access_denied');
        }

        $target = $this->stockService->getTarget($recordId);
        if ($target === null) {
            return $this->error(404, 'target_not_found');
        }

        return new JsonResponse($target, 200, ['Cache-Control' => 'no-store']);
    }

    #[Route(
        path: '/api/selector-stock-operations',
        name: 'api_selector_stock_operation_execute',
        methods: ['POST'],
    )]
    public function execute(Request $request): JsonResponse
    {
        $token = $this->requireApiToken();
        $content = $request->getContent();
        if (strlen($content) > 20000) {
            return $this->error(413, 'request_too_large');
        }

        try {
            $command = SelectorStockOperationRequest::fromJson($content);
        } catch (\InvalidArgumentException) {
            return $this->error(422, 'invalid_request');
        }

        $apiToken = $token->getApiToken();
        try {
            $receipt = $this->stockService->execute(
                'pat:'.$apiToken->getId(),
                $apiToken->getId(),
                $command,
            );
        } catch (ConflictHttpException) {
            return $this->error(409, 'operation_conflict');
        }

        return new JsonResponse($receipt, 200, ['Cache-Control' => 'no-store']);
    }

    #[Route(
        path: '/api/selector-stock-operations/{operationId}',
        name: 'api_selector_stock_operation_lookup',
        requirements: ['operationId' => '[A-Za-z0-9_-]{16,80}'],
        methods: ['GET'],
    )]
    public function lookup(string $operationId): JsonResponse
    {
        $token = $this->requireApiToken();
        $receipt = $this->stockService->lookup('pat:'.$token->getApiToken()->getId(), $operationId);
        if ($receipt === null) {
            return $this->error(404, 'operation_not_found');
        }

        return new JsonResponse($receipt, 200, ['Cache-Control' => 'no-store']);
    }

    private function requireApiToken(): ApiTokenAuthenticatedToken
    {
        $token = $this->security->getToken();
        if (!$token instanceof ApiTokenAuthenticatedToken) {
            throw new AccessDeniedHttpException($this->translator->trans('stock.access_denied'));
        }

        return $token;
    }

    private function error(int $status, string $code): JsonResponse
    {
        return new JsonResponse(['error' => ['code' => $code]], $status, ['Cache-Control' => 'no-store']);
    }
}
