<?php declare(strict_types=1);

namespace Gtstudio\Ebizcharge\Service;

use Gtstudio\Ebizcharge\Api\Data\SubscriptionChargeInterface;
use Gtstudio\Ebizcharge\Api\Data\SubscriptionInterface;
use Gtstudio\Ebizcharge\Api\SubscriptionChargeEngineInterface;
use Gtstudio\Ebizcharge\Api\SubscriptionChargeRepositoryInterface;
use Gtstudio\Ebizcharge\Api\SubscriptionRepositoryInterface;
use Gtstudio\Ebizcharge\Api\SubscriptionScheduleInterface;
use Gtstudio\Ebizcharge\Gateway\Config\Config;
use Gtstudio\Ebizcharge\Gateway\Http\RenewalDeclinedException;
use Gtstudio\Ebizcharge\Logger\Logger;
use Gtstudio\Ebizcharge\Model\SubscriptionChargeFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;

class SubscriptionChargeEngine implements SubscriptionChargeEngineInterface
{
    public function __construct(
        private readonly SubscriptionChargeRepositoryInterface $chargeRepository,
        private readonly SubscriptionRepositoryInterface $subscriptionRepository,
        private readonly SubscriptionScheduleInterface $schedule,
        private readonly SyntheticOrderBuilder $orderBuilder,
        private readonly SubscriptionChargeFactory $chargeFactory,
        private readonly SubscriptionEmailNotifier $notifier,
        private readonly ResourceConnection $resource,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly ManagerInterface $events
    ) {
    }

    public function chargeOne(int $chargeId): bool
    {
        $connection = $this->resource->getConnection();

        try {
            $charge = $this->chargeRepository->getById($chargeId);
        } catch (NoSuchEntityException) {
            return false;
        }

        if ($charge->getStatus() !== SubscriptionChargeInterface::STATUS_PENDING) {
            return false;
        }

        $subscription = $this->subscriptionRepository->getById($charge->getSubscriptionId());
        if (!$this->config->isSubscriptionBillingEnabled($subscription->getStoreId())) {
            return false;
        }

        // Claim the attempt before sending a payment request.
        $connection->beginTransaction();
        try {
            $rowsAffected = $connection->update(
                $this->resource->getTableName('gtstudio_ebizcharge_subscription_charge'),
                [
                    SubscriptionChargeInterface::STATUS => SubscriptionChargeInterface::STATUS_IN_PROGRESS,
                    SubscriptionChargeInterface::ATTEMPTED_AT => gmdate('Y-m-d H:i:s'),
                ],
                [
                    'entity_id = ?' => $chargeId,
                    'status = ?' => SubscriptionChargeInterface::STATUS_PENDING,
                ]
            );
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->logger->error('subscription.charge.lock_failed', [
                'charge_id' => $chargeId,
                'reason' => $e::class,
            ]);
            return false;
        }

        if ($rowsAffected === 0) {
            // Another worker grabbed it
            return false;
        }

        $charge = $this->chargeRepository->getById($chargeId);
        $subscription = $this->subscriptionRepository->getById($charge->getSubscriptionId());
        if (!in_array($subscription->getStatus(), [
            SubscriptionInterface::STATUS_ACTIVE,
            SubscriptionInterface::STATUS_FAILING,
        ], true)) {
            $charge->setStatus(SubscriptionChargeInterface::STATUS_SKIPPED);
            $this->chargeRepository->save($charge);
            return false;
        }

        try {
            $orderId = $this->orderBuilder->placeOrder($subscription, $charge->getCorrelationId());
        } catch (RenewalDeclinedException) {
            $connection->beginTransaction();
            try {
                $this->onDecline($charge, $subscription);
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollBack();
                $this->markForReview($charge, $e);
                return false;
            }
            $this->notifyDecline($subscription, $charge);
            return false;
        } catch (\Throwable $e) {
            $this->markForReview($charge, $e);
            return false;
        }

        $connection->beginTransaction();
        try {
            $this->onSuccess($charge, $subscription, $orderId);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->markForReview($charge, $e);
            return false;
        }
        return true;
    }

    public function reconcileApprovedOrder(int $chargeId, int $orderId, bool $apply): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('gtstudio_ebizcharge_subscription_charge');
        $connection->beginTransaction();
        try {
            $query = $connection->select()->from($table, ['entity_id'])
                ->where('entity_id = ?', $chargeId)->forUpdate();
            if ($connection->fetchOne($query) === false) {
                throw new LocalizedException(__('The renewal attempt does not exist.'));
            }
            $charge = $this->chargeRepository->getById($chargeId);
            $attemptedAt = $charge->getAttemptedAt();
            $stale = $charge->getStatus() === SubscriptionChargeInterface::STATUS_IN_PROGRESS
                && $attemptedAt !== null
                && $attemptedAt < gmdate('Y-m-d H:i:s', time() - 900);
            if ($charge->getStatus() !== SubscriptionChargeInterface::STATUS_REVIEW && !$stale) {
                throw new LocalizedException(__('The renewal attempt is already resolved or still in progress.'));
            }

            $subscription = $this->subscriptionRepository->getById($charge->getSubscriptionId());
            $order = $this->orderRepository->get($orderId);
            $payment = $order->getPayment();
            if ($payment === null
                || $payment->getMethod() !== Config::METHOD_CODE_VAULT
                || $order->getState() === 'canceled'
                || (int) $order->getCustomerId() !== $subscription->getCustomerId()
                || (int) $order->getStoreId() !== $subscription->getStoreId()
                || (int) $payment->getAdditionalInformation('gtstudio_subscription_id') !== $charge->getSubscriptionId()
                || (string) $payment->getAdditionalInformation('gtstudio_correlation_id') !== $charge->getCorrelationId()
                || $charge->getCorrelationId() === ''
                || $payment->getAdditionalInformation('gtstudio_result_code') !== 'A'
                || trim((string) $payment->getLastTransId()) === ''
                || substr($charge->getScheduledFor(), 0, 10) !== $subscription->getNextBillDate()
            ) {
                throw new LocalizedException(__('The order does not match this approved renewal attempt.'));
            }

            if ($apply) {
                $this->onSuccess($charge, $subscription, $orderId);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    private function onSuccess(SubscriptionChargeInterface $charge, SubscriptionInterface $subscription, int $orderId): void
    {
        $charge->setStatus(SubscriptionChargeInterface::STATUS_SUCCEEDED);
        $charge->setErrorMessage(null);
        $charge->setMagentoOrderId($orderId);
        $order = $this->orderRepository->get($orderId);
        $refNum = trim((string) ($order->getPayment()?->getLastTransId() ?? ''));
        if ($refNum === '') {
            throw new \RuntimeException('The renewal order has no payment reference.');
        }
        $charge->setGatewayRefNum($refNum);
        $this->chargeRepository->save($charge);

        $this->schedule->advanceSubscription($subscription);

        $this->logger->info('subscription.charge.succeeded', [
            'charge_id' => $charge->getEntityId(),
            'subscription_id' => $subscription->getEntityId(),
            'order_id' => $orderId,
            'next_bill_date' => $subscription->getNextBillDate(),
        ]);
    }

    private function markForReview(SubscriptionChargeInterface $charge, \Throwable $exception): void
    {
        $charge->setStatus(SubscriptionChargeInterface::STATUS_REVIEW);
        $charge->setErrorMessage((string) __('Check the payment outcome before retrying.'));
        $this->chargeRepository->save($charge);
        $this->logger->error('subscription.charge.needs_review', [
            'charge_id' => $charge->getEntityId(),
            'correlation_id' => $charge->getCorrelationId(),
            'reason' => $exception::class,
        ]);
    }

    private function onDecline(SubscriptionChargeInterface $charge, SubscriptionInterface $subscription): void
    {
        $charge->setStatus(SubscriptionChargeInterface::STATUS_FAILED);
        $charge->setErrorMessage((string) __('Card declined.'));
        $this->chargeRepository->save($charge);

        $subscription->setFailureCount($subscription->getFailureCount() + 1);
        $failureThresholdFailing = $this->config->getSubscriptionFailureThresholdFailing(
            $subscription->getStoreId()
        );
        $failureThresholdCancel = $this->config->getSubscriptionFailureThresholdCancel(
            $subscription->getStoreId()
        );

        if ($subscription->getFailureCount() >= $failureThresholdCancel) {
            $subscription->setStatus(SubscriptionInterface::STATUS_CANCELLED);
        } elseif ($subscription->getFailureCount() >= $failureThresholdFailing) {
            $subscription->setStatus(SubscriptionInterface::STATUS_FAILING);
        }

        $this->subscriptionRepository->save($subscription);

        $this->logger->warning('subscription.charge.failed', [
            'charge_id' => $charge->getEntityId(),
            'subscription_id' => $subscription->getEntityId(),
            'failure_count' => $subscription->getFailureCount(),
            'subscription_status' => $subscription->getStatus(),
        ]);

        if ($subscription->getStatus() !== SubscriptionInterface::STATUS_CANCELLED) {
            $this->queueRetry($charge, $subscription);
        }
    }

    private function notifyDecline(SubscriptionInterface $subscription, SubscriptionChargeInterface $charge): void
    {
        try {
            if ($subscription->getStatus() === SubscriptionInterface::STATUS_CANCELLED) {
                $this->events->dispatch('gtstudio_ebizcharge_subscription_cancelled', [
                    'subscription' => $subscription,
                    'reason' => 'payment_declines',
                ]);
            } else {
                $this->notifier->notifyChargeFailed($subscription, $charge);
            }
        } catch (\Throwable $emailError) {
            $this->logger->warning('subscription.charge.failed.notification_send_error', [
                'charge_id' => $charge->getEntityId(),
                'reason' => $emailError::class,
            ]);
        }

    }

    private function queueRetry(
        SubscriptionChargeInterface $failedCharge,
        SubscriptionInterface $subscription
    ): void {
        $retry = $this->chargeFactory->create();
        $retry->setSubscriptionId((int) $subscription->getEntityId());
        $retry->setScheduledFor($failedCharge->getScheduledFor());
        $retry->setAvailableAt(gmdate('Y-m-d H:i:s', time() + 86400));
        $retry->setStatus(SubscriptionChargeInterface::STATUS_PENDING);
        $retry->setAttemptCount($failedCharge->getAttemptCount() + 1);
        $retry->setCorrelationId($failedCharge->getCorrelationId());
        $this->chargeRepository->save($retry);
        $this->logger->info('subscription.charge.retry_queued', [
            'subscription_id' => $subscription->getEntityId(),
            'failed_charge_id' => $failedCharge->getEntityId(),
            'retry_charge_id' => $retry->getEntityId(),
            'attempt_count' => $retry->getAttemptCount(),
        ]);
    }
}
