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
            $identityRoute = $this->classifyEmailIdentitySubmit($submittedValues);
            if ($identityRoute['route'] === 'modern') {
                // Step 12.8 wires the bridge. Until then, keep the legacy handler as the execution path.
            }

            $customer_form->fillWith($submittedValues);
            if ($customer_form->submit()) {
                $this->success[] = $this->trans('Information successfully updated.', [], 'Shop.Notifications.Success');
                $should_redirect = true;
            } else {
                $this->errors[] = $this->trans('Could not update your information, please check your data.', [], 'Shop.Notifications.Error');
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
            'currentFields' => $this->getCurrentIdentityComparableFields(),
            'acknowledgementFields' => ['psgdpr', 'customer_privacy'],
        ]);
    }

    private function getCurrentIdentityComparableFields(): array
    {
        $customer = $this->context->customer;

        return [
            'firstname' => $customer->firstname,
            'lastname' => $customer->lastname,
            'birthday' => $this->getCurrentBirthdayFormValue(),
            'id_gender' => (int) $customer->id_gender > 0 ? (string) (int) $customer->id_gender : '',
            'company' => $customer->company,
            'siret' => $customer->siret,
            'optin' => $this->getCheckboxFormValue($customer->optin),
            'newsletter' => $this->getCheckboxFormValue($customer->newsletter),
        ];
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
}
