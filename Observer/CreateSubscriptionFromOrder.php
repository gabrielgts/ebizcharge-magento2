<?php declare(strict_types=1);

namespace Gtstudio\Ebizcharge\Observer;

use Gtstudio\Ebizcharge\Api\Data\SubscriptionInterface;
use Gtstudio\Ebizcharge\Api\SubscriptionRepositoryInterface;
use Gtstudio\Ebizcharge\Api\SubscriptionScheduleInterface;
use Gtstudio\Ebizcharge\Logger\Logger;
use Gtstudio\Ebizcharge\Model\SubscriptionFactory;
use Gtstudio\Ebizcharge\Model\SubscriptionItemFactory;
use Gtstudio\Ebizcharge\Model\ResourceModel\SubscriptionItem as SubscriptionItemResource;
use Gtstudio\Ebizcharge\Setup\Patch\Data\AddSubscriptionAttributesPatch;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\OrderPaymentRepositoryInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

/**
 * On `checkout_submit_all_after`, after Magento has persisted the native Vault token, scan the
 * order for items whose product has gtstudio_subscribable=1 and create one subscription per
 * frequency.
 *
 * Requirements:
 *  - The order's payment must have created a vault token (extension attribute) — without it, we
 *    have nothing to bill on the next cycle. If missing, log and skip; the first charge already
 *    happened (via the order itself), so the customer isn't charged twice.
 *  - The customer must be logged in (guests can't subscribe).
 */
class CreateSubscriptionFromOrder implements ObserverInterface
{
    public function __construct(
        private readonly SubscriptionFactory $subscriptionFactory,
        private readonly SubscriptionItemFactory $subscriptionItemFactory,
        private readonly SubscriptionItemResource $itemResource,
        private readonly SubscriptionRepositoryInterface $subscriptionRepository,
        private readonly SubscriptionScheduleInterface $schedule,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly Logger $logger,
        private readonly ResourceConnection $resource,
        private readonly TimezoneInterface $timezone,
        private readonly ManagerInterface $events,
        private readonly OrderPaymentRepositoryInterface $paymentRepository
    ) {
    }

    public function execute(Observer $observer): void
    {
        /** @var OrderInterface|null $order */
        $order = $observer->getEvent()->getData('order');
        if ($order === null || !($order instanceof OrderInterface)) {
            return;
        }

        $payment = $order->getPayment();
        if ($payment === null || !$payment->getAdditionalInformation('gtstudio_subscription_checkout')) {
            return;
        }

        $customerId = (int) ($order->getCustomerId() ?? 0);
        if ($customerId === 0) {
            return;
        }

        $itemsByFrequency = $this->groupItemsByFrequency($order);
        if ($itemsByFrequency === []) {
            $this->markForReview($order, 'missing_items');
            return;
        }

        $tokenId = $this->extractVaultTokenId($order);
        if ($tokenId === null) {
            $this->markForReview($order, 'missing_vault_token');
            return;
        }

        $connection = $this->resource->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($itemsByFrequency as $frequency => $items) {
                $this->createSubscription($order, $customerId, $tokenId, (string) $frequency, $items);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->markForReview($order, $e::class);
            return;
        }

        try {
            $this->events->dispatch('gtstudio_ebizcharge_subscription_created', ['order' => $order]);
        } catch (\Throwable $e) {
            $this->markForReview($order, $e::class);
        }
    }

    private function markForReview(OrderInterface $order, string $reason): void
    {
        $this->logger->error('subscription.creation.needs_review', [
            'order_id' => $order->getEntityId(),
            'reason' => $reason,
        ]);
        try {
            $payment = $order->getPayment();
            if ($payment !== null) {
                $payment->setAdditionalInformation('subscription_creation_status', 'needs_review');
                $this->paymentRepository->save($payment);
            }
        } catch (\Throwable $e) {
            $this->logger->error('subscription.creation.review_marker_failed', [
                'order_id' => $order->getEntityId(),
                'reason' => $e::class,
            ]);
        }
    }

    /**
     * Pull the vault token id from the order's payment extension attributes.
     */
    private function extractVaultTokenId(OrderInterface $order): ?int
    {
        $payment = $order->getPayment();
        if ($payment === null) {
            return null;
        }
        $extension = $payment->getExtensionAttributes();
        if ($extension === null) {
            return null;
        }
        $token = $extension->getVaultPaymentToken();
        if ($token === null || !$token->getEntityId()) {
            return null;
        }
        return (int) $token->getEntityId();
    }

    /**
     * @return array<string, OrderItemInterface[]>
     */
    private function groupItemsByFrequency(OrderInterface $order): array
    {
        $grouped = [];
        foreach ($order->getItems() as $item) {
            if ($item->getParentItem() !== null) {
                continue;
            }
            try {
                $product = $this->productRepository->getById((int) $item->getProductId(), false, (int) $order->getStoreId());
            } catch (\Throwable) {
                continue;
            }
            if (!(bool) $product->getData(AddSubscriptionAttributesPatch::ATTR_SUBSCRIBABLE)) {
                continue;
            }
            $frequency = (string) $product->getData(AddSubscriptionAttributesPatch::ATTR_FREQUENCY);
            if ($frequency === '') {
                continue;
            }
            $grouped[$frequency][] = $item;
        }
        return $grouped;
    }

    /**
     * @param OrderItemInterface[] $items
     */
    private function createSubscription(
        OrderInterface $order,
        int $customerId,
        int $tokenId,
        string $frequency,
        array $items
    ): void {
        $totalAmount = 0.0;
        foreach ($items as $item) {
            $qty = (float) $item->getQtyOrdered();
            if ($qty <= 0) {
                continue;
            }
            $totalAmount += max(0.0, (float) $item->getRowTotal() - (float) $item->getDiscountAmount());
        }
        if ($totalAmount <= 0) {
            throw new \LogicException('The subscription has no paid items.');
        }

        $orderDate = new \DateTimeImmutable((string) $order->getCreatedAt(), new \DateTimeZone('UTC'));
        $startDate = $this->timezone->scopeDate((int) $order->getStoreId(), $orderDate);
        $nextBillDate = $this->schedule->computeNextBillDate($frequency, $startDate);
        $originKey = sprintf('order:%d:%s', $order->getEntityId(), $frequency);
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('gtstudio_ebizcharge_subscription');
        $existing = $connection->fetchOne($connection->select()->from($table, ['entity_id'])
            ->where('source_order_id = ?', $order->getEntityId())->where('frequency = ?', $frequency)->limit(1));
        if ($existing !== false) {
            return;
        }

        $subscription = $this->subscriptionFactory->create();
        $subscription->setData('origin_key', $originKey);
        $subscription->setCustomerId($customerId);
        $subscription->setVaultPaymentTokenId($tokenId);
        $subscription->setStatus(SubscriptionInterface::STATUS_ACTIVE);
        $subscription->setFrequency($frequency);
        $subscription->setAmount($totalAmount);
        $subscription->setCurrencyCode((string) $order->getOrderCurrencyCode());
        $subscription->setStoreId((int) $order->getStoreId());
        $subscription->setNextBillDate($nextBillDate->format('Y-m-d'));
        $subscription->setStartDate($startDate->format('Y-m-d'));
        $subscription->setCompletedCycles(1);
        $subscription->setFailureCount(0);
        $subscription->setSourceOrderId((int) $order->getEntityId());
        $subscription->setLastChargedAt($orderDate->format('Y-m-d H:i:s'));
        $subscription->setLabel($this->buildLabel($items, $frequency));

        $this->subscriptionRepository->save($subscription);

        foreach ($items as $orderItem) {
            $line = $this->subscriptionItemFactory->create();
            $line->setSubscriptionId((int) $subscription->getEntityId());
            $line->setProductId((int) $orderItem->getProductId());
            $line->setSku((string) $orderItem->getSku());
            $line->setQty((float) $orderItem->getQtyOrdered());
            $qty = (float) $orderItem->getQtyOrdered();
            if ($qty <= 0) {
                continue;
            }
            $lockedRowTotal = max(
                0.0,
                (float) $orderItem->getRowTotal() - (float) $orderItem->getDiscountAmount()
            );
            $line->setPrice($lockedRowTotal / $qty);
            $this->itemResource->save($line);
        }

        $this->logger->info('subscription.created_from_order', [
            'subscription_id' => $subscription->getEntityId(),
            'order_id' => $order->getEntityId(),
            'frequency' => $frequency,
            'amount' => $totalAmount,
            'next_bill_date' => $subscription->getNextBillDate(),
        ]);
    }

    /**
     * @param OrderItemInterface[] $items
     */
    private function buildLabel(array $items, string $frequency): string
    {
        $names = [];
        foreach ($items as $item) {
            $names[] = (string) $item->getName();
        }
        return sprintf('%s — %s', implode(', ', $names), ucfirst($frequency));
    }
}
