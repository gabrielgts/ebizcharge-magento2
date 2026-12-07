<?php declare(strict_types=1);

namespace Gtstudio\Ebizcharge\Gateway\Http\Client;

use Gtstudio\Ebizcharge\Gateway\Config\Config;
use Gtstudio\Ebizcharge\Gateway\Http\RenewalDeclinedException;
use Gtstudio\Ebizcharge\Gateway\Http\ResponseNormalizer;
use Gtstudio\Ebizcharge\Gateway\Http\SoapFaultException;
use Gtstudio\Ebizcharge\Logger\Logger;
use Gtstudio\Ebizcharge\Service\CorrelationIdProvider;
use Gtstudio\Ebizcharge\Service\DebugTraceRecorder;
use Magento\Framework\Webapi\Soap\ClientFactory;
use Magento\Payment\Gateway\Http\ClientException;
use Magento\Payment\Gateway\Http\ClientInterface;
use Magento\Payment\Gateway\Http\TransferInterface;
use SoapFault;

/**
 * Outbound SOAP client for EBizCharge Connect.
 *
 * Hardens the legacy `new \Zend\Soap\Client(...)` instantiation:
 *  - injected ClientFactory (testable, DI-managed)
 *  - TLS 1.2 minimum, peer verification on, explicit CA bundle
 *  - configurable connect/read timeouts (admin config, not ini_set)
 *  - never logs PAN/CVV (RedactionFilter on the gtstudio_ebizcharge channel handles it)
 *  - when Debug Mode is on, also captures redacted request/response into the debug-trace table
 *    so admins can inspect failed transactions without enabling shell access
 */
class SoapClient implements ClientInterface
{
    public function __construct(
        private readonly ClientFactory $clientFactory,
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly CorrelationIdProvider $correlationId,
        private readonly DebugTraceRecorder $debugTraceRecorder,
        private readonly ResponseNormalizer $responseNormalizer
    ) {
    }

    public function placeRequest(TransferInterface $transfer): array
    {
        $body = $transfer->getBody();
        $method = (string) ($body['__method'] ?? 'runTransaction');
        unset($body['__method']);
        // Request-local orchestration metadata is consumed by VaultingClient. It is never part
        // of an EBizCharge SOAP contract and must not be serialized or persisted in debug traces.
        unset($body['__vault_profile']);

        $headers = $transfer->getHeaders();
        $storeId = isset($headers['store_id']) ? (int) $headers['store_id'] : null;

        $endpoint = $this->config->getEndpointUrl($storeId);
        $options = [
            'location' => Config::resolveServiceLocation($endpoint),
            'soap_version' => SOAP_1_1,
            'trace' => false,
            'exceptions' => true,
            'cache_wsdl' => WSDL_CACHE_BOTH,
            'connection_timeout' => $this->config->getSoapConnectTimeout($storeId),
            'stream_context' => stream_context_create([
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'allow_self_signed' => false,
                    'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                        | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
                ],
                'http' => [
                    'timeout' => $this->config->getSoapReadTimeout($storeId),
                    'follow_location' => 0,
                    'user_agent' => 'Gtstudio_Ebizcharge/1.0 Magento2',
                ],
            ]),
        ];

        $cid = $this->correlationId->get();
        $this->logger->info('soap.request', [
            'correlation_id' => $cid,
            'method' => $method,
            'endpoint' => $endpoint,
            'idempotency_key' => $headers['idempotency_key'] ?? null,
            'merchant_order_id' => $body['tran']['Details']['OrderID'] ?? null,
        ]);

        $command = isset($body['tran']['Command']) ? (string) $body['tran']['Command'] : null;
        $start = microtime(true);

        try {
            $client = $this->clientFactory->create($endpoint, $options);
            $response = $client->__soapCall($method, [$body]);
        } catch (SoapFault $e) {
            $latency = (int) round((microtime(true) - $start) * 1000);
            $this->logger->error('soap.fault', [
                'correlation_id' => $cid,
                'method' => $method,
                'reason' => $e::class,
                'latency_ms' => $latency,
            ]);
            $this->captureTrace($cid, $method, $endpoint, $command, [], $latency, 'SOAP fault', $storeId);
            throw new SoapFaultException(
                (string) ($e->faultcode ?? ''),
                $e->getMessage()
            );
        } catch (\Throwable $e) {
            $latency = (int) round((microtime(true) - $start) * 1000);
            $this->logger->error('soap.exception', [
                'correlation_id' => $cid,
                'method' => $method,
                'reason' => $e::class,
                'latency_ms' => $latency,
            ]);
            $this->captureTrace(
                $cid,
                $method,
                $endpoint,
                $command,
                [],
                $latency,
                'Gateway communication error',
                $storeId
            );
            throw new ClientException(__('Gateway communication error.'));
        }

        $latency = (int) round((microtime(true) - $start) * 1000);
        $decoded = $this->responseNormalizer->normalize($response, $method);

        $this->logger->info('soap.response', [
            'correlation_id' => $cid,
            'method' => $method,
            'result_code' => DebugTraceRecorder::resultCode($decoded),
            'ref_num' => DebugTraceRecorder::referenceNumber($decoded),
            'latency_ms' => $latency,
        ]);

        $this->captureTrace($cid, $method, $endpoint, $command, $decoded, $latency, null, $storeId);

        if ($method === 'runCustomerTransaction' && !empty($body['tran']['isRecurring'])) {
            if (DebugTraceRecorder::resultCode($decoded) === 'D') {
                throw new RenewalDeclinedException(__('Card declined.'));
            }
            if (DebugTraceRecorder::resultCode($decoded) === 'A'
                && (int) DebugTraceRecorder::referenceNumber($decoded) <= 0
            ) {
                throw new ClientException(__('The payment requires reconciliation.'));
            }
        }

        return $decoded;
    }

    private function captureTrace(
        string $cid,
        string $method,
        string $endpoint,
        ?string $command,
        array $response,
        int $latency,
        ?string $errorMessage,
        ?int $storeId
    ): void {
        if (!$this->debugTraceRecorder->isEnabled($storeId)) {
            return;
        }
        $this->debugTraceRecorder->record($cid, $method, $endpoint, $command, $response, $latency, $errorMessage);
    }
}
