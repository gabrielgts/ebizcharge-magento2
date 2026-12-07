<?php declare(strict_types=1);

namespace Gtstudio\Ebizcharge\Plugin\Vault;

use Gtstudio\Ebizcharge\Api\Data\SubscriptionInterface;
use Gtstudio\Ebizcharge\Api\SubscriptionRepositoryInterface;
use Gtstudio\Ebizcharge\Gateway\Config\Config;
use Gtstudio\Ebizcharge\Logger\Logger;
use Gtstudio\Ebizcharge\Service\CardProfileDeleter;
use Gtstudio\Ebizcharge\Service\CorrelationIdProvider;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Vault\Api\Data\PaymentTokenInterface;
use Magento\Vault\Api\PaymentTokenRepositoryInterface;

/** Best-effort remote deletion before Magento removes its local Vault token. */
class DeleteStoredCardPlugin
{
    public function __construct(
        private readonly CardProfileDeleter $deleter,
        private readonly Logger $logger,
        private readonly CorrelationIdProvider $correlationId,
        private readonly SubscriptionRepositoryInterface $subscriptions,
        private readonly SearchCriteriaBuilder $criteria
    ) {
    }

    public function beforeDelete(
        PaymentTokenRepositoryInterface $subject,
        PaymentTokenInterface $paymentToken
    ): ?array {
        if ($paymentToken->getPaymentMethodCode() !== Config::METHOD_CODE) {
            return null;
        }

        $search = $this->criteria->addFilter(SubscriptionInterface::VAULT_PAYMENT_TOKEN_ID, (int) $paymentToken->getEntityId())
            ->addFilter(SubscriptionInterface::STATUS, [
                SubscriptionInterface::STATUS_ACTIVE,
                SubscriptionInterface::STATUS_FAILING,
                SubscriptionInterface::STATUS_PAUSED,
            ], 'in')
            ->setPageSize(1)
            ->create();
        if ($this->subscriptions->getList($search)->getTotalCount() > 0) {
            throw new LocalizedException(__('Select a different payment method for your subscription before removing this card.'));
        }

        try {
            $this->deleter->delete(
                (string) $paymentToken->getGatewayToken(),
                $paymentToken->getWebsiteId() === null ? null : (int) $paymentToken->getWebsiteId()
            );
        } catch (\Throwable $e) {
            // Local deletion must remain available even when EBizCharge is unavailable.
            $this->logger->warning('vault.remote_delete_failed', [
                'correlation_id' => $this->correlationId->get(),
                'reason' => $e::class,
            ]);
        }

        return null;
    }
}
