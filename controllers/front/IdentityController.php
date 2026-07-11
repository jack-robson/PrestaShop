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
require_once dirname(__DIR__, 2) . '/classes/EmailIdentityRequestClassifier.php';
require_once dirname(__DIR__, 2) . '/classes/ModernIdentityEmailBridge.php';

class IdentityControllerCore extends FrontController
{
    /** @var bool */
    public $auth = true;
    /** @var string */
    public $php_self = 'identity';
    /** @var string */
    public $authRedirection = 'identity';
    /** @var bool */
    public $ssl = true;

    public $passwordRequired = true;

    public function setMedia()
    {
        parent::setMedia();

        if (!$this->isModernEmailUpdateMode()) {
            return;
        }

        $this->registerStylesheet('modern-email-update-island', '/modern/assets/modern-email-update.css', [
            'media' => 'all',
            'priority' => 200,
            'server' => 'remote',
            'needRtl' => false,
        ]);
        $this->registerJavascript('modern-email-update-island', '/modern/assets/modern-email-update.js', [
            'position' => 'bottom',
            'priority' => 200,
            'server' => 'remote',
            'attributes' => 'type="module"',
        ]);
    }

    /**
     * Assign template vars related to page content.
     *
     * @see FrontController::initContent()
     */
    public function initContent(): void
    {
        $should_redirect = false;

        $customer_form = $this->makeCustomerForm()->setPasswordRequired($this->passwordRequired);
        $customer = new Customer();

        $customer_form->getFormatter()
            ->setAskForNewPassword(true)
            ->setAskForPassword($this->passwordRequired)
            ->setPasswordRequired($this->passwordRequired)
            ->setPartnerOptinRequired($customer->isFieldRequired('optin'));

        if (Tools::isSubmit('submitCreate')) {
            $submittedValues = Tools::getAllValues();
            $submittedPayload = $_POST;
            $customer_form->fillWith($submittedValues);

            $correlationId = $this->generateCorrelationId();
            $identityRoute = $this->classifyEmailIdentitySubmit($submittedPayload);
            $this->logIdentityOutcome($identityRoute['logName'], $correlationId, [
                'route' => $identityRoute['route'],
            ]);
            $handledByModern = false;
            if ($identityRoute['route'] === 'modern') {
                $handledByModern = $this->handleModernIdentitySubmit(
                    $submittedPayload,
                    $correlationId,
                    $customer_form,
                    $should_redirect
                );
            }

            if (!$handledByModern) {
                if ($customer_form->submit()) {
                    $this->success[] = $this->trans('Information successfully updated.', [], 'Shop.Notifications.Success');
                    $should_redirect = true;
                } else {
                    $this->errors[] = $this->trans('Could not update your information, please check your data.', [], 'Shop.Notifications.Error');
                }
            }
        } else {
            $customer_form->fillFromCustomer(
                $this->context->customer
            );
        }

        $this->context->smarty->assign([
            'customer_form' => $customer_form->getProxy(),
            'modern_email_update_mode' => $this->isModernEmailUpdateMode(),
        ]);

        if ($should_redirect) {
            $this->redirectWithNotifications($this->getCurrentURL());
        }

        parent::initContent();
        $this->setTemplate('customer/identity');
    }

    public function getBreadcrumbLinks(): array
    {
        $breadcrumb = parent::getBreadcrumbLinks();

        $breadcrumb['links'][] = $this->addMyAccountToBreadcrumb();

        $breadcrumb['links'][] = [
            'title' => $this->trans('Your personal information', [], 'Shop.Theme.Customeraccount'),
            'url' => $this->context->link->getPageLink('identity'),
        ];

        return $breadcrumb;
    }

    private function isModernEmailUpdateMode(): bool
    {
        return getenv('CUSTOMER_EMAIL_UPDATE_MODE') === 'modern';
    }

    private function handleModernIdentitySubmit(
        array $payload,
        string $correlationId,
        CustomerForm $customer_form,
        bool &$should_redirect
    ): bool
    {
        $bridge = new ModernIdentityEmailBridge();
        $result = $bridge->submit($payload, $correlationId);
        $this->logIdentityOutcome($result['logName'], $correlationId, [
            'action' => $result['action'],
        ]);

        if (($result['action'] ?? null) === 'legacy-fallback') {
            return false;
        }

        if (($result['action'] ?? null) === 'prestashop-success') {
            if (!empty($result['refreshCustomer'])) {
                $this->refreshCustomerContext();
            }

            $this->success[] = $this->translateBridgeSuccess((string) $result['success']);
            $should_redirect = true;

            return true;
        }

        foreach (($result['pageErrors'] ?? []) as $message) {
            $this->errors[] = $this->translateBridgePageError((string) $message);
        }

        foreach (($result['fieldErrors'] ?? []) as $fieldName => $messages) {
            $field = $customer_form->getField($fieldName);
            foreach ($messages as $message) {
                if ($field) {
                    $field->addError((string) $message);
                } else {
                    $this->errors[] = (string) $message;
                }
            }
        }

        return true;
    }

    private function refreshCustomerContext(): void
    {
        $customer = new Customer((int) $this->context->customer->id);
        if (!Validate::isLoadedObject($customer)) {
            return;
        }

        $this->context->updateCustomer($customer);
        $this->context->cart->update();
    }

    private function translateBridgeSuccess(string $message): string
    {
        if ($message === ModernIdentityEmailBridge::SUCCESS_MESSAGE) {
            return $this->trans('Information successfully updated.', [], 'Shop.Notifications.Success');
        }

        return $message;
    }

    private function translateBridgePageError(string $message): string
    {
        if ($message === ModernIdentityEmailBridge::GENERIC_PAGE_ERROR) {
            return $this->trans('Could not update your information, please check your data.', [], 'Shop.Notifications.Error');
        }

        return $message;
    }

    private function classifyEmailIdentitySubmit(array $payload): array
    {
        $customer = $this->context->customer;
        $classifier = new EmailIdentityRequestClassifier();

        return $classifier->classify([
            'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
            'path' => '/identity',
            'mode' => $this->isModernEmailUpdateMode() ? 'modern' : 'legacy',
            'customer' => $customer && (int) $customer->id > 0 ? [
                'email' => $customer->email,
            ] : null,
            'payload' => $payload,
            'currentFields' => $this->getCurrentIdentityComparableFields($payload),
            'acknowledgementFields' => ['psgdpr', 'customer_privacy'],
        ]);
    }

    private function getCurrentIdentityComparableFields(array $payload): array
    {
        $customer = $this->context->customer;
        $availableFields = [
            'firstname' => $customer->firstname,
            'lastname' => $customer->lastname,
            'birthday' => $this->getCurrentBirthdayFormValue(),
            'id_gender' => (int) $customer->id_gender > 0 ? (string) (int) $customer->id_gender : '',
            'company' => $customer->company,
            'siret' => $customer->siret,
            'optin' => $this->getCheckboxFormValue($customer->optin),
        ];

        $currentFields = [];
        foreach ($availableFields as $field => $value) {
            if (array_key_exists($field, $payload) || $field === 'optin') {
                $currentFields[$field] = $value;
            }
        }

        return $currentFields;
    }

    private function getCurrentBirthdayFormValue(): string
    {
        $birthday = $this->context->customer->birthday;
        if (!$birthday || $birthday === '0000-00-00') {
            return '';
        }

        return Tools::displayDate($birthday);
    }

    private function getCheckboxFormValue($value): string
    {
        return $value ? '1' : '';
    }

    private function generateCorrelationId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20)
        );
    }

    private function logIdentityOutcome(string $event, string $correlationId, array $fields): void
    {
        $parts = [
            'event=' . $event,
            'correlation_id=' . $correlationId,
        ];

        foreach ($fields as $name => $value) {
            $parts[] = $name . '=' . $value;
        }

        PrestaShopLogger::addLog(implode(' ', $parts), 1, null, 'Customer', null, true);
    }
}
