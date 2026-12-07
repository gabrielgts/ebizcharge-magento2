<?php declare(strict_types=1);

namespace Gtstudio\Ebizcharge\Service\Migration;

use Gtstudio\Ebizcharge\Api\Data\SubscriptionInterface;
use Gtstudio\Ebizcharge\Api\SubscriptionRepositoryInterface;
use Gtstudio\Ebizcharge\Gateway\Config\Config;
use Gtstudio\Ebizcharge\Model\ResourceModel\SubscriptionItem as SubscriptionItemResource;
use Gtstudio\Ebizcharge\Model\SubscriptionFactory;
use Gtstudio\Ebizcharge\Model\SubscriptionItemFactory;
use Gtstudio\Ebizcharge\Service\RecurringVaultTokenValidator;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Vault\Api\PaymentTokenManagementInterface;

class LegacySubscriptionMigrator
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly SubscriptionFactory $subscriptionFactory,
        private readonly SubscriptionRepositoryInterface $subscriptionRepository,
        private readonly SubscriptionItemFactory $itemFactory,
        private readonly SubscriptionItemResource $itemResource,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $criteria,
        private readonly PaymentTokenManagementInterface $tokens,
        private readonly RecurringVaultTokenValidator $tokenValidator,
        private readonly TimezoneInterface $timezone,
        private readonly Config $config
    ) {
    }

    public function migrate(bool $dryRun = true): array
    {
        $stats = ['processed' => 0, 'migrated' => 0, 'skipped' => ['duplicate' => 0], 'failed' => 0, 'errors' => []];
        $connection = $this->resource->getConnection();
        $legacyTable = $this->resource->getTableName('ebizcharge_recurring');
        if (!$connection->isTableExists($legacyTable)) {
            throw new LocalizedException(__('The legacy subscription table is missing.'));
        }

        $rows = $connection->fetchAll($connection->select()->from($legacyTable)->where('rec_status = ?', 0));
        foreach ($rows as $row) {
            $stats['processed']++;
            try {
                if ($this->migrateAgreement($row, $dryRun)) {
                    $stats['migrated']++;
                } else {
                    $stats['skipped']['duplicate']++;
                }
            } catch (LocalizedException $e) {
                $stats['failed']++;
                $stats['errors'][] = sprintf('Legacy agreement %d: %s', (int) $row['rec_id'], $e->getMessage());
            } catch (\Throwable $e) {
                $stats['failed']++;
                $stats['errors'][] = sprintf('Legacy agreement %d: %s', (int) $row['rec_id'], $e::class);
            }
        }

        return $stats;
    }

    private function migrateAgreement(array $row, bool $dryRun): bool
    {
        $connection = $this->resource->getConnection();
        $originKey = 'legacy:' . (int) $row['rec_id'];
        $targetTable = $this->resource->getTableName('gtstudio_ebizcharge_subscription');
        $existing = $connection->fetchOne($connection->select()->from($targetTable, ['entity_id'])
            ->where('origin_key = ?', $originKey)->limit(1));
        if ($existing !== false) {
            return false;
        }

        $customerId = (int) $row['mage_cust_id'];
        $frequency = $this->normalizeFrequency((string) $row['eb_rec_frequency']);
        $nextBillDate = substr((string) $row['eb_rec_next'], 0, 10);
        $startDate = substr((string) $row['eb_rec_start_date'], 0, 10);
        if ($customerId <= 0 || $frequency === null || !$this->isCalendarDate($startDate)
            || !$this->isCalendarDate($nextBillDate) || $nextBillDate <= $startDate
        ) {
            throw new LocalizedException(__('The agreement has missing customer or billing data.'));
        }

        $search = $this->criteria->addFilter('increment_id', (string) $row['mage_order_id'])
            ->addFilter('customer_id', $customerId)->setPageSize(2)->create();
        $orders = array_values($this->orderRepository->getList($search)->getItems());
        if (count($orders) !== 1) {
            throw new LocalizedException(__('The original Magento order could not be identified.'));
        }
        $order = $orders[0];
        $storeId = (int) $order->getStoreId();
        if ($storeId <= 0 || $nextBillDate <= $this->timezone->scopeDate($storeId)->format('Y-m-d')) {
            throw new LocalizedException(__('The agreement needs a store and a reconciled next billing date.'));
        }
        if (!$dryRun && $this->config->isSubscriptionBillingEnabled($storeId)) {
            throw new LocalizedException(__('Disable replacement billing before importing legacy agreements.'));
        }

        $items = array_values(array_filter(
            $order->getItems() ?? [],
            static fn ($item): bool => !$item->getParentItemId()
                && (int) $item->getProductId() === (int) $row['mage_item_id']
        ));
        $quantity = (float) $row['qty_ordered'];
        if (count($items) !== 1 || $quantity <= 0 || !is_numeric($row['amount'] ?? null)
            || (float) $row['amount'] <= 0
        ) {
            throw new LocalizedException(__('The legacy renewal item or agreed subtotal could not be mapped.'));
        }

        $subscription = $this->subscriptionFactory->create();
        $subscription->setData('origin_key', $originKey);
        $subscription->setCustomerId($customerId);
        $subscription->setStatus(SubscriptionInterface::STATUS_ACTIVE);
        $subscription->setFrequency($frequency);
        $subscription->setAmount((float) $row['amount']);
        $subscription->setCurrencyCode((string) $order->getOrderCurrencyCode());
        $subscription->setStoreId($storeId);
        $subscription->setNextBillDate($nextBillDate);
        $subscription->setStartDate($startDate);
        $subscription->setCompletedCycles((int) $row['eb_rec_processed'] + 1);
        $subscription->setSourceOrderId((int) $order->getEntityId());
        $subscription->setLabel((string) $items[0]->getName());
        $subscription->setEbizchargeRecurringId((string) $row['eb_rec_scheduled_payment_internal_id']);
        if ((int) $row['rec_indefinitely'] !== 1) {
            $endDate = substr((string) $row['eb_rec_end_date'], 0, 10);
            if (!$this->isCalendarDate($endDate) || $endDate < $nextBillDate) {
                throw new LocalizedException(__('The finite agreement has an invalid end date.'));
            }
            $subscription->setEndDate($endDate);
        }

        $legacyNumber = trim((string) $order->getPayment()?->getData('ebzc_cust_id'));
        if ($legacyNumber === '' || $legacyNumber === '0') {
            $tokenTable = $this->resource->getTableName('ebizcharge_token');
            $numbers = $connection->fetchCol($connection->select()->distinct()
                ->from($tokenTable, ['ebzc_cust_id'])->where('mage_cust_id = ?', $customerId));
            if (count($numbers) === 1) {
                $legacyNumber = trim((string) $numbers[0]);
            }
        }

        $legacyMethod = trim((string) $row['eb_rec_method_id']);
        if ($legacyNumber === '' || $legacyNumber === '0' || $legacyMethod === '') {
            throw new LocalizedException(__('The authorized legacy payment profile could not be identified.'));
        }
        $gatewayToken = $legacyNumber . ':' . $legacyMethod;
        $matching = [];
        foreach ($this->tokens->getVisibleAvailableTokens($customerId) as $token) {
            if ($token->getPaymentMethodCode() === Config::METHOD_CODE && $token->getGatewayToken() === $gatewayToken) {
                $matching[] = (int) $token->getEntityId();
            }
        }
        if (count($matching) !== 1) {
            throw new LocalizedException(__('The exact legacy card is missing from Magento Vault or is ambiguous.'));
        }
        $this->tokenValidator->validate($subscription, $matching[0]);
        $subscription->setVaultPaymentTokenId($matching[0]);
        if ($dryRun) {
            return true;
        }

        $connection->beginTransaction();
        try {
            $this->subscriptionRepository->save($subscription);
            $item = $this->itemFactory->create();
            $item->setSubscriptionId((int) $subscription->getEntityId());
            $item->setProductId((int) $items[0]->getProductId());
            $item->setSku((string) $items[0]->getSku());
            $item->setQty($quantity);
            $item->setPrice((float) $row['amount'] / $quantity);
            $this->itemResource->save($item);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        return true;
    }

    private function isCalendarDate(string $date): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    }

    private function normalizeFrequency(string $raw): ?string
    {
        return match (strtolower(trim($raw))) {
            'daily' => SubscriptionInterface::FREQUENCY_DAILY,
            'weekly' => SubscriptionInterface::FREQUENCY_WEEKLY,
            'bi-weekly' => SubscriptionInterface::FREQUENCY_BIWEEKLY,
            'monthly' => SubscriptionInterface::FREQUENCY_MONTHLY,
            'two-month' => SubscriptionInterface::FREQUENCY_BIMONTHLY,
            'three-month' => SubscriptionInterface::FREQUENCY_QUARTERLY,
            'six-month' => SubscriptionInterface::FREQUENCY_BIANNUALLY,
            'annually' => SubscriptionInterface::FREQUENCY_ANNUALLY,
            default => null,
        };
    }
}
