<?php declare(strict_types=1);

namespace Gtstudio\Ebizcharge\Service;

use Gtstudio\Ebizcharge\Gateway\Config\Config;
use Gtstudio\Ebizcharge\Logger\Logger;
use Gtstudio\Ebizcharge\Model\DebugTraceFactory;
use Gtstudio\Ebizcharge\Model\ResourceModel\DebugTrace as DebugTraceResource;

class DebugTraceRecorder
{
    public function __construct(
        private readonly Config $config,
        private readonly DebugTraceFactory $traceFactory,
        private readonly DebugTraceResource $resource,
        private readonly Logger $logger
    ) {
    }

    public function isEnabled(?int $storeId = null): bool
    {
        return $this->config->isDebugEnabled($storeId);
    }

    /**
     * @param array<string,mixed> $response
     */
    public function record(
        string $correlationId,
        string $soapMethod,
        string $endpoint,
        ?string $command,
        array $response,
        int $latencyMs,
        ?string $errorMessage = null
    ): void {
        try {
            $trace = $this->traceFactory->create();
            $trace->setData([
                'correlation_id' => $correlationId,
                'soap_method' => $soapMethod,
                'command' => $command,
                'endpoint' => $endpoint,
                'result_code' => self::resultCode($response),
                'ref_num' => self::referenceNumber($response),
                'latency_ms' => $latencyMs,
                'error_message' => $errorMessage !== null ? substr($errorMessage, 0, 512) : null,
            ]);
            $this->resource->save($trace);
        } catch (\Throwable $e) {
            $this->logger->warning('debug_trace.record_failed', [
                'correlation_id' => $correlationId,
                'reason' => $e::class,
            ]);
        }
    }

    public static function resultCode(array $response): ?string
    {
        $code = $response['ResultCode'] ?? null;
        return in_array($code, ['A', 'D', 'E'], true) ? $code : null;
    }

    public static function referenceNumber(array $response): ?string
    {
        $reference = $response['RefNum'] ?? null;
        if (!is_string($reference) && !is_int($reference)) {
            return null;
        }
        $reference = (string) $reference;
        return ctype_digit($reference) && strlen($reference) <= 20 ? $reference : null;
    }
}
