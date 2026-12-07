<?php declare(strict_types=1);

namespace Gtstudio\Ebizcharge\Test\Unit\Gateway\Request;

use Gtstudio\Ebizcharge\Gateway\Request\AchDataBuilder;
use Gtstudio\Ebizcharge\Service\SensitivePaymentData;
use Magento\Payment\Gateway\Data\PaymentDataObjectInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Api\Data\OrderPaymentInterface;
use PHPUnit\Framework\TestCase;

/**
 * Verifies that ACH submission:
 *   1. Routes account/routing/type into the CheckData SOAP block,
 *   2. Strips raw account + routing from the payment's additional_information,
 *   3. Persists only the masked last4 + masked routing.
 *
 * This is the PCI-equivalent boundary for ACH: full account/routing must never survive into
 * Magento persistence.
 */
class AchDataBuilderTest extends TestCase
{
    private AchDataBuilder $builder;
    private SensitivePaymentData $data;

    protected function setUp(): void
    {
        $this->data = new SensitivePaymentData();
        $this->builder = new AchDataBuilder($this->data);
    }

    public function testEmitsCheckDataAndScrubsRawValuesOffPayment(): void
    {
        $payment = $this->makePayment([
            'ach_account' => '12345678901',
            'ach_routing' => '021000322',
            'ach_type' => 'checking',
        ]);

        $payment->expects($this->exactly(2))->method('unsAdditionalInformation')->willReturnSelf();

        $additionalSet = [];
        $payment->method('setAdditionalInformation')->willReturnCallback(
            function (string $key, $value) use (&$additionalSet, $payment) {
                $additionalSet[$key] = $value;
                return $payment;
            }
        );

        $result = $this->builder->build(['payment' => $this->wrapPayment($payment)]);

        $this->assertArrayHasKey('tran', $result);
        $this->assertArrayHasKey('CheckData', $result['tran']);
        $this->assertSame('12345678901', $result['tran']['CheckData']['Account']);
        $this->assertSame('021000322', $result['tran']['CheckData']['Routing']);
        $this->assertSame('checking', $result['tran']['CheckData']['AccountType']);

        // Persistence: only masked values remain
        $this->assertSame('8901', $additionalSet['ach_last4'] ?? null);
        $this->assertSame('021000XXX', $additionalSet['ach_routing_masked'] ?? null);
    }

    public function testInvalidAccountTypeFallsBackToChecking(): void
    {
        $payment = $this->makePayment([
            'ach_account' => '999',
            'ach_routing' => '021000322',
            'ach_type' => 'mortgage',
        ]);
        $result = $this->builder->build(['payment' => $this->wrapPayment($payment)]);
        $this->assertSame('checking', $result['tran']['CheckData']['AccountType']);
    }

    public function testEmptyPaymentReturnsNoCheckData(): void
    {
        $payment = $this->makePayment([]);
        $result = $this->builder->build(['payment' => $this->wrapPayment($payment)]);
        $this->assertSame([], $result['tran'] ?? []);
    }

    public function testShortAccountStillMasksLast4(): void
    {
        $payment = $this->makePayment([
            'ach_account' => '42',
            'ach_routing' => '021000322',
            'ach_type' => 'savings',
        ]);
        $additionalSet = [];
        $payment->method('setAdditionalInformation')->willReturnCallback(
            function (string $key, $value) use (&$additionalSet, $payment) {
                $additionalSet[$key] = $value;
                return $payment;
            }
        );
        $this->builder->build(['payment' => $this->wrapPayment($payment)]);
        $this->assertSame('42', $additionalSet['ach_last4']);
    }

    private function makePayment(array $additionalInformation): OrderPaymentInterface
    {
        $this->data->storeBankData(
            5,
            (string) ($additionalInformation['ach_account'] ?? ''),
            (string) ($additionalInformation['ach_routing'] ?? '')
        );
        unset($additionalInformation['ach_account'], $additionalInformation['ach_routing']);
        $payment = $this->createMock(Payment::class);
        $order = $this->createMock(Order::class);
        $order->method('getQuoteId')->willReturn(5);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getAdditionalInformation')->willReturnCallback(
            fn ($key = null) => $key === null ? $additionalInformation : ($additionalInformation[$key] ?? null)
        );
        return $payment;
    }

    private function wrapPayment(OrderPaymentInterface $payment): PaymentDataObjectInterface
    {
        $do = $this->createMock(PaymentDataObjectInterface::class);
        $do->method('getPayment')->willReturn($payment);
        return $do;
    }
}
