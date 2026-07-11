<?php
/**
 * Copyright since 2007 PrestaShop SA and Contributors
 * PrestaShop is an International Registered Trademark & Property of PrestaShop SA
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/OSL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade PrestaShop to newer
 * versions in the future. If you wish to customize PrestaShop for your
 * needs please refer to https://devdocs.prestashop.com/ for more information.
 *
 * @author    PrestaShop SA and Contributors <contact@prestashop.com>
 * @copyright Since 2007 PrestaShop SA and Contributors
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 */
final class ModernIdentityEmailBridge
{
    public const GENERIC_PAGE_ERROR = 'Could not update your information, please check your data.';
    public const SUCCESS_MESSAGE = 'Information successfully updated.';

    private const DEFAULT_BASE_URL = 'http://modern-identity:3001';

    /** @var string */
    private $baseUrl;

    public function __construct($baseUrl = null)
    {
        $configuredUrl = $baseUrl !== null ? $baseUrl : getenv('MODERN_IDENTITY_BASE_URL');
        $this->baseUrl = rtrim($configuredUrl ?: self::DEFAULT_BASE_URL, '/');
    }

    public function submit(array $payload, string $correlationId): array
    {
        if ($this->baseUrl === '') {
            return $this->mapFailure([
                'stage' => 'before_acceptance',
                'reason' => 'missing_config',
            ]);
        }

        if (!function_exists('curl_init')) {
            return $this->mapFailure([
                'stage' => 'before_acceptance',
                'reason' => 'missing_config',
            ]);
        }

        $requestBody = json_encode([
            'email' => (string) ($payload['email'] ?? ''),
            'currentPassword' => (string) ($payload['password'] ?? ''),
        ]);

        if ($requestBody === false) {
            return $this->controlledError('identity.bridge.unexpected_pre_acceptance_failure');
        }

        $curl = curl_init($this->baseUrl . '/v2/me/email');
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'PATCH');
        curl_setopt($curl, CURLOPT_POSTFIELDS, $requestBody);
        curl_setopt($curl, CURLOPT_HTTPHEADER, $this->buildHeaders($requestBody, $correlationId));
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_HEADER, false);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 2);
        curl_setopt($curl, CURLOPT_TIMEOUT, 5);

        $responseCorrelationId = null;
        curl_setopt($curl, CURLOPT_HEADERFUNCTION, function ($curlHandle, string $header) use (&$responseCorrelationId): int {
            $parts = explode(':', $header, 2);
            if (count($parts) === 2 && strtolower(trim($parts[0])) === 'x-correlation-id') {
                $responseCorrelationId = trim($parts[1]);
            }

            return strlen($header);
        });

        $responseBody = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_errno($curl);
        curl_close($curl);

        if ($responseBody === false || $status === 0 || $curlError !== 0) {
            return $this->mapFailure([
                'stage' => 'before_acceptance',
                'reason' => 'connection_refused',
            ]);
        }

        if (in_array($status, [502, 503, 504], true)) {
            return $this->mapFailure([
                'stage' => 'before_acceptance',
                'status' => $status,
            ]);
        }

        $body = json_decode((string) $responseBody, true);
        if (!is_array($body)) {
            $body = [];
        }

        return $this->mapCorrelatedResponse($status, $body, $correlationId, $responseCorrelationId);
    }

    public function mapCorrelatedResponse(
        int $status,
        array $body,
        string $expectedCorrelationId,
        ?string $responseCorrelationId
    ): array {
        if ($responseCorrelationId !== $expectedCorrelationId) {
            return $this->controlledError('identity.bridge.correlation_mismatch');
        }

        return $this->mapResponse($status, $body);
    }

    public function mapResponse(int $status, array $body = []): array
    {
        $errorCode = isset($body['error']['code']) ? $body['error']['code'] : null;

        if ($status === 200 && !empty($body['customer']['email'])) {
            return [
                'action' => 'prestashop-success',
                'replayLegacy' => false,
                'refreshCustomer' => true,
                'preserveSubmittedForm' => false,
                'pageErrors' => [],
                'fieldErrors' => [],
                'success' => self::SUCCESS_MESSAGE,
                'logName' => 'identity.bridge.modern_success',
            ];
        }

        if ($status === 400 && $errorCode === 'INVALID_CURRENT_PASSWORD') {
            $message = (string) $body['error']['message'];

            return $this->validationErrors(
                [
                    'email' => [$message],
                    'password' => [$message],
                ],
                'identity.bridge.invalid_current_password'
            );
        }

        if ($status === 409 && $errorCode === 'DUPLICATE_EMAIL') {
            return $this->validationError(
                'email',
                (string) $body['error']['message'],
                'identity.bridge.duplicate_email'
            );
        }

        if ($status === 422 && $errorCode === 'INVALID_EMAIL') {
            return $this->validationError(
                'email',
                'Invalid format.',
                'identity.bridge.invalid_email'
            );
        }

        if ($status === 401 && $errorCode === 'AUTH_REQUIRED') {
            return $this->legacyFallback('identity.bridge.auth_mismatch');
        }

        if ($status === 403 && $errorCode === 'GUEST_CUSTOMER_UNSUPPORTED') {
            return $this->legacyFallback('identity.bridge.guest_unsupported');
        }

        return $this->controlledError('identity.bridge.unexpected_modern_response');
    }

    public function mapFailure(array $failure = []): array
    {
        if (($failure['stage'] ?? null) !== 'before_acceptance') {
            return $this->controlledError('identity.bridge.unknown_after_acceptance');
        }

        if (
            in_array($failure['reason'] ?? null, ['connection_refused', 'missing_config'], true)
            || in_array($failure['status'] ?? null, [502, 503, 504], true)
        ) {
            return $this->legacyFallback('identity.bridge.pre_acceptance_failure');
        }

        return $this->controlledError('identity.bridge.unexpected_pre_acceptance_failure');
    }

    private function buildHeaders(string $requestBody, string $correlationId): array
    {
        $host = $this->getOriginalHost();

        return [
            'Content-Type: application/json',
            'Accept: application/json',
            'Content-Length: ' . strlen($requestBody),
            'Cookie: ' . ($_SERVER['HTTP_COOKIE'] ?? ''),
            'Host: ' . $host,
            'X-Forwarded-Host: ' . $host,
            'X-Forwarded-Proto: ' . $this->getOriginalScheme(),
            'X-Correlation-ID: ' . $correlationId,
        ];
    }

    private function getOriginalHost(): string
    {
        if (!empty($_SERVER['HTTP_X_FORWARDED_HOST'])) {
            return (string) $_SERVER['HTTP_X_FORWARDED_HOST'];
        }

        if (!empty($_SERVER['HTTP_HOST'])) {
            return (string) $_SERVER['HTTP_HOST'];
        }

        return (string) ($_SERVER['SERVER_NAME'] ?? 'localhost');
    }

    private function getOriginalScheme(): string
    {
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
            return (string) $_SERVER['HTTP_X_FORWARDED_PROTO'];
        }

        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return 'https';
        }

        return 'http';
    }

    private function validationError(string $field, string $message, string $logName): array
    {
        return $this->validationErrors(
            [
                $field => [$message],
            ],
            $logName
        );
    }

    private function validationErrors(array $fieldErrors, string $logName): array
    {
        return [
            'action' => 'prestashop-validation-error',
            'replayLegacy' => false,
            'refreshCustomer' => false,
            'preserveSubmittedForm' => true,
            'pageErrors' => [self::GENERIC_PAGE_ERROR],
            'fieldErrors' => $fieldErrors,
            'success' => null,
            'logName' => $logName,
        ];
    }

    private function legacyFallback(string $logName): array
    {
        return [
            'action' => 'legacy-fallback',
            'replayLegacy' => true,
            'refreshCustomer' => false,
            'preserveSubmittedForm' => false,
            'pageErrors' => [],
            'fieldErrors' => [],
            'success' => null,
            'logName' => $logName,
        ];
    }

    private function controlledError(string $logName): array
    {
        return [
            'action' => 'controlled-error',
            'replayLegacy' => false,
            'refreshCustomer' => false,
            'preserveSubmittedForm' => true,
            'pageErrors' => [self::GENERIC_PAGE_ERROR],
            'fieldErrors' => [],
            'success' => null,
            'logName' => $logName,
        ];
    }
}
