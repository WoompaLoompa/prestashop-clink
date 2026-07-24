<?php
/**
 * CLINK Payment Controller
 *
 * Handles order placement and redirects to confirmation page.
 *
 * @author      WoompaLoompa
 * @copyright   2026 WoompaLoompa
 * @license     AFL-3.0 (https://opensource.org/licenses/AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/../../classes/PrestaShopCLINKHelper.php';
require_once dirname(__FILE__) . '/../../classes/ClinkSubscription.php';

class Prestashop_ClinkPaymentModuleFrontController extends ModuleFrontController
{
    public function initContent()
    {
        parent::initContent();

        if (!$this->module->active) {
            Tools::redirect('index.php');
        }

        $cart = $this->context->cart;

        if (!Validate::isLoadedObject($cart)) {
            Tools::redirect('index.php');
        }

        $customer = new Customer($cart->id_customer);

        if (!Validate::isLoadedObject($customer)) {
            Tools::redirect('index.php');
        }

        $noffer = Configuration::get('CLINK_NOFFER');

        if (empty($noffer) || !PrestaShopCLINKHelper::validateNoffer($noffer)) {
            $this->errors[] = $this->module->l('Payment gateway not configured. Please contact the store owner.');
            Tools::redirect('index.php?controller=order&step=1');
        }

        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $currency = new Currency($cart->id_currency);
        $currencyCode = $currency->iso_code;
        $amountSats = PrestaShopCLINKHelper::convertToSats($total, $currencyCode);

        if ($amountSats <= 0) {
            $this->errors[] = $this->module->l('Could not calculate Lightning amount. Please try again.');
            Tools::redirect('index.php?controller=order&step=1');
        }

        // Validate stock
        if (!$this->module->checkQuantities($cart)) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        // Create order
        $this->module->validateOrder(
            (int) $cart->id,
            (int) Configuration::get('CLINK_OS_AWAITING'),
            $total,
            $this->module->displayName,
            null,
            [],
            (int) $currency->id,
            false,
            $customer->secure_key
        );

        $orderId = (int) $this->module->currentOrder;

        if (!$orderId) {
            $this->errors[] = $this->module->l('Could not create order. Please try again.');
            Tools::redirect('index.php?controller=order&step=1');
        }

        // Store CLINK data on order
        $order = new Order($orderId);
        if (Validate::isLoadedObject($order)) {
            $order->note = json_encode([
                'clink_noffer' => $noffer,
                'clink_amount_sats' => $amountSats,
                'clink_amount_fiat' => $total,
                'clink_currency' => $currencyCode,
                'clink_created' => time(),
            ]);
            $order->update();
        }

        // Check if order has subscription products
        $hasSubscription = ClinkSubscription::orderHasSubscriptions($orderId);

        $this->context->smarty->assign([
            'clink_order_id' => $orderId,
            'clink_order_reference' => $order->reference,
            'clink_amount_sats' => $amountSats,
            'clink_noffer' => $noffer,
            'clink_description' => sprintf(
                'Order %s - %s',
                $order->reference,
                Configuration::get('PS_SHOP_NAME')
            ),
            'clink_timeout' => (int) Configuration::get('CLINK_INVOICE_TIMEOUT'),
            'clink_poll_interval' => (int) Configuration::get('CLINK_POLL_INTERVAL'),
            'clink_currency_display' => Configuration::get('CLINK_CURRENCY_DISPLAY'),
            'clink_has_subscription' => $hasSubscription ? '1' : '0',
            'clink_ajax_url' => $this->context->link->getModuleLink(
                $this->module->name,
                'confirmation',
                [],
                true
            ),
            'clink_validation_url' => $this->context->link->getModuleLink(
                $this->module->name,
                'validation',
                [],
                true
            ),
            'clink_ndebit_url' => $this->context->link->getModuleLink(
                $this->module->name,
                'nde-bit',
                [],
                true
            ),
            'clink_success_url' => $this->context->link->getPageLink(
                'order-confirmation',
                true,
                null,
                ['id_order' => $orderId, 'key' => $customer->secure_key]
            ),
        ]);

        $this->setTemplate('module:prestashop_clink/views/templates/front/confirmation.tpl');
    }
}
