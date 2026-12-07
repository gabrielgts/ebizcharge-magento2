<?php declare(strict_types=1);

namespace Gtstudio\Ebizcharge\Controller\Adminhtml\Subscription;

class MassChargeNow extends AbstractMassAction
{
    public const ADMIN_RESOURCE = 'Gtstudio_Ebizcharge::subscription_charge';

    protected function actOn(int $subscriptionId): void
    {
        $this->lifecycle->chargeNow($subscriptionId);
    }

    protected function successLabel(): string
    {
        return (string) __('Charge queued');
    }
}
