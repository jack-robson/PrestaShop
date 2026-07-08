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
final class EmailIdentityRequestClassifier
{
    public const MODERN_EMAIL_ONLY = 'identity.classifier.modern_email_only';
    public const LEGACY_MODE = 'identity.classifier.legacy_mode';
    public const LEGACY_NOT_IDENTITY_POST = 'identity.classifier.legacy_not_identity_post';
    public const LEGACY_AUTH_REQUIRED = 'identity.classifier.legacy_auth_required';
    public const LEGACY_MISSING_SUBMIT = 'identity.classifier.legacy_missing_submit';
    public const LEGACY_MALFORMED_PAYLOAD = 'identity.classifier.legacy_malformed_payload';
    public const LEGACY_NOT_COMPARABLE = 'identity.classifier.legacy_not_comparable';
    public const LEGACY_EMAIL_UNCHANGED = 'identity.classifier.legacy_email_unchanged';
    public const LEGACY_PASSWORD_MISSING = 'identity.classifier.legacy_password_missing';
    public const LEGACY_NEW_PASSWORD_PRESENT = 'identity.classifier.legacy_new_password_present';
    public const LEGACY_PROFILE_FIELD_CHANGED = 'identity.classifier.legacy_profile_field_changed';
    public const LEGACY_CONSENT_FIELD_CHANGED = 'identity.classifier.legacy_consent_field_changed';
    public const LEGACY_MODULE_FIELD_CHANGED = 'identity.classifier.legacy_module_field_changed';
    public const LEGACY_UNKNOWN_FIELD = 'identity.classifier.legacy_unknown_field';

    private const OWNERSHIP_FIELDS = ['submitCreate', 'email', 'password', 'new_password'];

    private const DEFAULT_FIELD_KINDS = [
        'firstname' => 'profile',
        'lastname' => 'profile',
        'birthday' => 'profile',
        'id_gender' => 'profile',
        'company' => 'profile',
        'siret' => 'profile',
        'optin' => 'consent',
        'newsletter' => 'consent',
    ];

    public function classify(array $request): array
    {
        $mode = $request['mode'] ?? 'legacy';
        if ($mode !== 'modern') {
            return $this->legacy(self::LEGACY_MODE, 'L1');
        }

        if (($request['method'] ?? null) !== 'POST' || ($request['path'] ?? null) !== '/identity') {
            return $this->legacy(self::LEGACY_NOT_IDENTITY_POST, 'F6');
        }

        $payload = $request['payload'] ?? null;
        if (!$this->isKeyValueArray($payload)) {
            return $this->legacy(self::LEGACY_MALFORMED_PAYLOAD, 'F6');
        }

        $customer = $request['customer'] ?? null;
        if (!$this->isKeyValueArray($customer) || !$this->hasText($customer['email'] ?? null)) {
            return $this->legacy(self::LEGACY_AUTH_REQUIRED, 'F7');
        }

        if ((string) ($payload['submitCreate'] ?? '') !== '1') {
            return $this->legacy(self::LEGACY_MISSING_SUBMIT, 'F6');
        }

        $currentFields = $request['currentFields'] ?? null;
        if (!$this->isKeyValueArray($currentFields)) {
            return $this->legacy(self::LEGACY_NOT_COMPARABLE, 'F7');
        }

        $submittedEmail = $this->normalizeEmail($payload['email'] ?? null);
        if ($submittedEmail === '') {
            return $this->legacy(self::LEGACY_MALFORMED_PAYLOAD, 'F6');
        }

        if (!$this->hasText($payload['password'] ?? null)) {
            return $this->legacy(self::LEGACY_PASSWORD_MISSING, 'F1');
        }

        if ($this->hasText($payload['new_password'] ?? null)) {
            return $this->legacy(self::LEGACY_NEW_PASSWORD_PRESENT, 'F2');
        }

        $acknowledgementFields = $this->stringList($request['acknowledgementFields'] ?? []);
        foreach ($acknowledgementFields as $field) {
            if (!$this->isChecked($payload[$field] ?? null)) {
                return $this->legacy(self::LEGACY_MALFORMED_PAYLOAD, 'F6', ['field' => $field]);
            }
        }

        $ignoredFields = array_flip(array_merge(self::OWNERSHIP_FIELDS, $acknowledgementFields));
        foreach (array_keys($payload) as $field) {
            if (isset($ignoredFields[$field])) {
                continue;
            }

            if (!array_key_exists($field, $currentFields)) {
                return $this->legacy(self::LEGACY_UNKNOWN_FIELD, 'F6', ['field' => $field]);
            }
        }

        $fieldKinds = array_merge(self::DEFAULT_FIELD_KINDS, $this->keyValueStringMap($request['fieldKinds'] ?? []));
        foreach ($currentFields as $field => $currentValue) {
            if (isset($ignoredFields[$field])) {
                continue;
            }

            $submittedValue = array_key_exists($field, $payload) ? $payload[$field] : '';
            if ($this->normalizeFieldValue($submittedValue) !== $this->normalizeFieldValue($currentValue)) {
                return $this->changedFieldOutcome($field, $fieldKinds[$field] ?? 'profile');
            }
        }

        if ($submittedEmail === $this->normalizeEmail($customer['email'] ?? null)) {
            return $this->legacy(self::LEGACY_EMAIL_UNCHANGED, 'F5');
        }

        return [
            'route' => 'modern',
            'rule' => 'M1-M3',
            'logName' => self::MODERN_EMAIL_ONLY,
        ];
    }

    private function changedFieldOutcome(string $field, string $kind): array
    {
        if ($kind === 'module') {
            return $this->legacy(self::LEGACY_MODULE_FIELD_CHANGED, 'F4', ['field' => $field]);
        }

        if ($kind === 'consent') {
            return $this->legacy(self::LEGACY_CONSENT_FIELD_CHANGED, 'F4', ['field' => $field]);
        }

        return $this->legacy(self::LEGACY_PROFILE_FIELD_CHANGED, 'F3', ['field' => $field]);
    }

    private function legacy(string $logName, string $rule, array $details = []): array
    {
        return array_merge([
            'route' => 'legacy',
            'rule' => $rule,
            'logName' => $logName,
        ], $details);
    }

    private function isKeyValueArray($value): bool
    {
        if (!is_array($value)) {
            return false;
        }

        if ($value === []) {
            return true;
        }

        return array_keys($value) !== range(0, count($value) - 1);
    }

    private function hasText($value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private function normalizeEmail($value): string
    {
        return is_string($value) ? strtolower(trim($value)) : '';
    }

    private function normalizeFieldValue($value): string
    {
        if ($value === null || $value === false) {
            return '';
        }

        if ($value === true) {
            return '1';
        }

        if (is_array($value)) {
            return json_encode($value) ?: '';
        }

        return trim((string) $value);
    }

    private function isChecked($value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'on';
    }

    private function stringList($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_string'));
    }

    private function keyValueStringMap($value): array
    {
        if (!$this->isKeyValueArray($value)) {
            return [];
        }

        return array_filter($value, 'is_string');
    }
}
