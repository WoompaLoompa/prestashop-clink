<?php
/**
 * CLINK Confirmation Controller (AJAX)
 *
 * Marks an order as paid after CLINK receipt confirmation.
 *
 * @author      WoompaLoompa
 * @copyright   2026 WoompaLoompa
 * @license     AFL-3.0 (https://opensource.org/licenses/AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class Prestashop_ClinkConfirmationModuleFrontController extends ModuleFrontController
{
    public function initContent()
    {
        header('Content-Type: application/json');

        $orderId = (int) Tools::getValue('order_id', 0);

        if (!$orderId) {
            die(json_encode(['success' => false, 'error' => 'Invalid order']));
        }

        $order = new Order($orderId);

        if (!Validate::isLoadedObject($order)) {
            die(json_encode(['success' => false, 'error' => 'Order not found']));
        }

        // Set order to payment received state
        $paymentState = (int) Configuration::get('PS_OS_PAYMENT');

        if ($paymentState) {
            $history = new OrderHistory();
            $history->id_order = $orderId;
            $history->changeIdOrderState($paymentState, $orderId);
            $history->addWithemail(true);
        }

        // Get order confirmation URL
        $customer = new Customer($order->id_customer);
        $confirmUrl = $this->context->link->getPageLink(
            'order-confirmation',
            true,
            null,
            [
                'id_order' => $orderId,
                'key' => $customer->secure_key,
            ]
        );

        die(json_encode([
            'success' => true,
            'redirect' => $confirmUrl,
        ]));
    }
}
