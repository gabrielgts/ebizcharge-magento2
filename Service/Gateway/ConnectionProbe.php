<?php declare(strict_types=1);

namespace Gtstudio\Ebizcharge\Service\Gateway;

use Gtstudio\Ebizcharge\Gateway\Config\Config;
use Gtstudio\Ebizcharge\Logger\Logger;
use Magento\Framework\Webapi\Soap\ClientFactory;

/**
 * Round-trips a single SOAP call (`GetMerchantIntegrationSettings`) and reports success + latency.
 *
 * Used by both the admin "Test Connection" button and the `gtstudio:ebizcharge:probe` CLI command.
 * Accepts overrides so the admin can test un-saved credentials before clicking Save.
 */
class ConnectionProbe
{
    public function __construct(
        private readonly Config $config,
        private readonly ClientFactory $clientFactory,
        private readonly Logger $logger
    ) {
    }

    /**
     * @return array{success:bool, latency_ms:int, message:string}
     */
    public function probe(
        ?string $userIdOverride = null,
        ?string $securityIdOverride = null,
        ?string $passwordOverride = null,
        ?string $endpointModeOverride = null,
        ?string $endpointUrlOverride = null,
        ?int $storeId = null
    ): array {
        $userId = $userIdOverride !== null && $userIdOverride !== '' ? $userIdOverride : $this->config->getUserId($storeId);
        $securityId = $securityIdOverride !== null && $securityIdOverride !== '' ? $securityIdOverride : $this->config->getSecurityId($storeId);
        $password = $passwordOverride !== null && $passwordOverride !== '' ? $passwordOverride : $this->config->getPassword($storeId);

        if ($userId === '' || $securityId === '' || $password === '') {
            return [
                'success' => false,
                'latency_ms' => 0,
                'message' => 'Credentials are empty.',
            ];
        }

        $start = microtime(true);

        try {
            $endpoint = $this->resolveEndpoint($endpointModeOverride, $endpointUrlOverride, $storeId);
            $location = Config::resolveServiceLocation($endpoint);
            $client = $this->clientFactory->create($endpoint, [
                'soap_version' => SOAP_1_1,
                'location' => $location,
                'exceptions' => true,
                'cache_wsdl' => WSDL_CACHE_BOTH,
                'connection_timeout' => $this->config->getSoapConnectTimeout($storeId),
                'stream_context' => stream_context_create([
                    'http' => ['follow_location' => 0, 'timeout' => $this->config->getSoapReadTimeout($storeId)],
                    'ssl' => [
                        'verify_peer' => true,
                        'verify_peer_name' => true,
                        'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                            | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
                    ],
                ]),
            ]);
            // ext-soap consumes __soapCall args positionally and ignores their keys, so the
            // parameter struct must be the first *element* of the args array, not the args array
            // itself. Passing it unwrapped serialises UserId/SecurityId/Password as children of
            // the operation element, where they are undeclared, and the token is silently dropped.
            $client->__soapCall('GetMerchantIntegrationSettings', [[
                'securityToken' => [
                    'SecurityId' => $securityId,
                    'UserId' => $userId,
                    'Password' => $password,
                ],
            ]]);
            $latency = (int) round((microtime(true) - $start) * 1000);
            return ['success' => true, 'latency_ms' => $latency, 'message' => 'Connected'];
        } catch (\Throwable $e) {
            $latency = (int) round((microtime(true) - $start) * 1000);
            $this->logger->info('probe.failed', [
                'reason' => $e::class,
                'latency_ms' => $latency,
            ]);
            return [
                'success' => false,
                'latency_ms' => $latency,
                'message' => 'Unable to verify EBizCharge connectivity.',
            ];
        }
    }

    private function resolveEndpoint(?string $modeOverride, ?string $urlOverride, ?int $storeId): string
    {
        if ($urlOverride !== null && trim($urlOverride) !== '') {
            return trim($urlOverride);
        }
        if ($modeOverride === Config::ENDPOINT_SANDBOX) {
            return Config::URL_SANDBOX;
        }
        if ($modeOverride === Config::ENDPOINT_PRODUCTION) {
            return Config::URL_PRODUCTION;
        }
        return $this->config->getEndpointUrl($storeId);
    }
}
