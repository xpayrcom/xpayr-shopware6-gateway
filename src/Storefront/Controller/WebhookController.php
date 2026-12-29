<?php

declare(strict_types=1);

namespace XPayrPlugin\Storefront\Controller;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Psr\Log\LoggerInterface;
use XPayrPlugin\Service\XpayrWebhookGuard;

/**
 * Handles XPayr webhook callbacks and payment status notifications.
 *
 * Verifies the X-XPayr-Signature header, parses the event payload,
 * and transitions the order transaction to the appropriate state.
 */
#[Route(defaults: ['_routeScope' => ['storefront']])]
class WebhookController extends StorefrontController
{
    private OrderTransactionStateHandler $transactionStateHandler;
    private EntityRepository $orderTransactionRepository;
    private SystemConfigService $systemConfigService;
    private LoggerInterface $logger;

    public function __construct(
        OrderTransactionStateHandler $transactionStateHandler,
        EntityRepository $orderTransactionRepository,
        SystemConfigService $systemConfigService,
        LoggerInterface $logger
    ) {
        $this->transactionStateHandler = $transactionStateHandler;
        $this->orderTransactionRepository = $orderTransactionRepository;
        $this->systemConfigService = $systemConfigService;
        $this->logger = $logger;
    }

    /**
     * Receive webhook events from XPayr.
     *
     * Endpoint: POST /xpayr/webhook
     *
     * Verifies signature, extracts payment status and transaction ID,
     * and updates the Shopware order transaction state accordingly.
     */
    #[Route(
        path: '/xpayr/webhook',
        name: 'frontend.xpayr.webhook',
        defaults: ['auth_required' => false, 'csrf_protected' => false],
        options: ['seo' => 'false'],
        methods: ['POST']
    )]
    public function webhook(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $rawBody = $request->getContent();

        $this->log('Webhook received', ['body_length' => strlen($rawBody)]);

        $webhookSecret = trim((string) $this->systemConfigService->get('XPayrPlugin.config.webhookSecret'));

        if ($webhookSecret === '') {
            // Fail closed: never accept an unsigned webhook.
            $this->log('Webhook rejected: no webhook secret configured', [], true);
            return new JsonResponse(['error' => 'Webhook secret not configured'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
        if (!XpayrWebhookGuard::verifySignature($rawBody, (string) $request->headers->get('X-XPayr-Signature', ''), $webhookSecret)) {
            $this->log('Webhook signature mismatch', [], true);

            return new JsonResponse(['error' => 'Invalid signature'], Response::HTTP_UNAUTHORIZED);
        }

        $eventData = XpayrWebhookGuard::parseEvent($rawBody);
        if ($eventData === null) {
            $this->log('Webhook: invalid JSON body', [], true);

            return new JsonResponse(['error' => 'Invalid payload'], Response::HTTP_BAD_REQUEST);
        }

        $event = $eventData['type'];
        $sessionId = $eventData['session_id'];
        $transactionId = strtolower((string) ($eventData['metadata']['transaction_id'] ?? ''));

        $this->log('Webhook event', [
            'event' => $event,
            'session_id' => $sessionId,
            'transaction_id' => $transactionId,
        ]);

        if ($sessionId === '' || !preg_match('/^[0-9a-f]{32}$/', $transactionId)) {
            $this->log('Webhook: missing transaction_id or session_id', [], true);

            return new JsonResponse(['error' => 'Missing transaction_id'], Response::HTTP_BAD_REQUEST);
        }

        if (!in_array($event, ['payment.completed', 'payment.confirmed', 'payment.failed', 'payment.expired'], true)) {
            return new JsonResponse(['status' => 'ignored']);
        }
        $isPaidEvent = in_array($event, ['payment.completed', 'payment.confirmed'], true);

        $context = $salesChannelContext->getContext();

        try {
            $criteria = new Criteria([$transactionId]);
            $criteria->addAssociation('order');
            $criteria->addAssociation('stateMachineState');
            $transaction = $this->orderTransactionRepository->search($criteria, $context)->first();

            if (!$transaction || !$transaction->getOrder()) {
                $this->log('Webhook: transaction not found', ['id' => $transactionId], true);

                return new JsonResponse(['error' => 'Transaction not found'], Response::HTTP_NOT_FOUND);
            }

            // A valid signature is not enough: ask the XPayr API about this session and make sure
            // it belongs to this transaction, is live, and covers the order total.
            $secretKey = (string) $this->systemConfigService->get('XPayrPlugin.config.secretKey');
            $currency = (string) $this->systemConfigService->get('XPayrPlugin.config.currency');
            $api = XpayrWebhookGuard::fetchSession(
                (string) $this->systemConfigService->get('XPayrPlugin.config.apiBaseUrl'),
                $secretKey,
                $sessionId
            );
            if (empty($api['ok'])) {
                $this->log('Webhook not applied: XPayr API could not confirm the session', ['session_id' => $sessionId], true);

                return new JsonResponse(['error' => 'XPayr API unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
            }

            $customFields = $transaction->getCustomFields() ?? [];
            $verdict = XpayrWebhookGuard::evaluate($eventData, $api, [
                'order_ref' => $transactionId,
                'ref_keys' => ['transaction_id'],
                'order_total' => (float) $transaction->getOrder()->getAmountTotal(),
                'currency' => $currency !== '' ? $currency : 'USDC',
                'secret_key' => $secretKey,
                'stored_session' => (string) ($customFields['xpayr_session_id'] ?? ''),
                'require_paid' => $isPaidEvent,
            ]);
            if (empty($verdict['ok'])) {
                $this->log('Webhook rejected', ['id' => $transactionId, 'reason' => $verdict['reason']], true);

                return new JsonResponse(['error' => 'rejected', 'reason' => $verdict['reason']], Response::HTTP_CONFLICT);
            }

            $state = $transaction->getStateMachineState() ? (string) $transaction->getStateMachineState()->getTechnicalName() : '';
            if ($isPaidEvent && $state === 'paid') {
                return new JsonResponse(['status' => 'ok', 'already' => true]);
            }
            if (!in_array($state, ['open', 'in_progress', 'unconfirmed', 'reminded'], true)) {
                // Paid, cancelled or refunded transactions are never changed by a webhook.
                return new JsonResponse(['status' => 'ignored', 'reason' => 'transaction_not_awaiting_payment']);
            }

            if ($isPaidEvent) {
                $this->transactionStateHandler->paid($transactionId, $context);
                $this->log('Transaction marked as paid', ['id' => $transactionId, 'session_id' => $sessionId]);
            } else {
                $this->transactionStateHandler->fail($transactionId, $context);
                $this->log('Transaction marked as failed', ['id' => $transactionId]);
            }
        } catch (\Exception $e) {
            $this->log('Webhook processing error: ' . $e->getMessage(), [
                'transaction_id' => $transactionId,
            ], true);

            return new JsonResponse(
                ['error' => 'Processing error'],
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }

        return new JsonResponse(['status' => 'ok']);
    }

    /**
     * Custom lightweight return route to bypass Shopware's long JWT url constraints.
     * XPayr will redirect customer here, and we redirect internally to the shop templates.
     */
    #[Route(
        path: '/xpayr/return',
        name: 'frontend.xpayr.return',
        defaults: ['auth_required' => false, 'csrf_protected' => false],
        options: ['seo' => 'false'],
        methods: ['GET']
    )]
    public function returnAction(Request $request, SalesChannelContext $salesChannelContext): Response
    {
        $transactionId = (string) $request->query->get('tid');
        $status = (string) $request->query->get('status', 'cancelled');

        $context = $salesChannelContext->getContext();

        if (empty($transactionId)) {
            return $this->redirectToRoute('frontend.home.page');
        }

        try {
            $criteria = new Criteria([$transactionId]);
            $criteria->addAssociation('order');

            $result = $this->orderTransactionRepository->search($criteria, $context);

            if ($result->getTotal() === 0) {
                return $this->redirectToRoute('frontend.home.page');
            }

            $transaction = $result->first();
            $order = $transaction->getOrder();

            if (!$order) {
                return $this->redirectToRoute('frontend.home.page');
            }

            $orderId = $order->getId();

            if ($status === 'completed' || $status === 'confirmed') {
                return $this->redirectToRoute('frontend.checkout.finish.page', [
                    'orderId' => $orderId
                ]);
            }

            return $this->redirectToRoute('frontend.account.order.edit.page', [
                'orderId' => $orderId,
                'error-code' => 'XPAYR_PAYMENT_CANCELLED'
            ]);

        } catch (\Exception $e) {
            $this->log('XPayr return error: ' . $e->getMessage());
            return $this->redirectToRoute('frontend.home.page');
        }
    }

    /**
     * Log a message if debug mode is enabled.
     */
    private function log(string $message, array $context = [], bool $force = false): void
    {
        $debug = (bool) $this->systemConfigService->get('XPayrPlugin.config.debugEnabled');

        if ($force || $debug) {
            $this->logger->info('[XPayr Webhook] ' . $message, $context);
        }
    }
}
