<?php declare(strict_types=1);

namespace Gtstudio\Ebizcharge\Service;

/** Holds sensitive payment data for one request. */
class SensitivePaymentData
{
    /** @var array<int,array{cc_number:string,cc_cid:string}> */
    private array $cardData = [];
    private array $bankData = [];

    public function storeCardData(int $quoteId, string $pan, string $cvv): void
    {
        if ($quoteId <= 0) {
            return;
        }

        $this->cardData[$quoteId] = [
            'cc_number' => $pan,
            'cc_cid' => $cvv,
        ];
    }

    public function storeBankData(int $quoteId, string $account, string $routing): void
    {
        if ($quoteId > 0) {
            $this->bankData[$quoteId] = [$account, $routing];
        }
    }

    /** @return array{string,string} */
    public function consumeBankData(int $quoteId): array
    {
        $data = $this->bankData[$quoteId] ?? ['', ''];
        unset($this->bankData[$quoteId]);
        return $data;
    }

    /** @return array{cc_number:string,cc_cid:string} */
    public function consumeCardData(int $quoteId): array
    {
        $data = $this->cardData[$quoteId] ?? ['cc_number' => '', 'cc_cid' => ''];
        unset($this->cardData[$quoteId]);

        return $data;
    }
}
