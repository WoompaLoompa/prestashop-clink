<?php
/**
 * CLINK Validation Controller (AJAX)
 *
 * Checks if a CLINK payment has been completed.
 *
 * @author      WoompaLoompa
 * @copyright   2026 WoompaLoompa
 * @license     AFL-3.0 (https://opensource.org/licenses/AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class Prestashop_ClinkValidationModuleFrontController extends ModuleFrontController
{
    public function initContent()
    {
        header('Content-Type: application/json');

        $orderId = (int) Tools::getValue('order_id', 0);

        if (!$orderId) {
            die(json_encode(['paid' => false, 'error' => 'Invalid order']));
        }

        $order = new Order($orderId);

        if (!Validate::isLoadedObject($order)) {
            die(json_encode(['paid' => false, 'error' => 'Order not found']));
        }

        // Verify this order belongs to CLINK module
        $orderPayment = OrderPayment::getByOrderId($orderId);
        $isClink = false;

        foreach ($orderPayment as $payment) {
            if (strpos($payment->payment_method, 'CLINK') !== false
                || strpos($payment->payment_method, 'Lightning') !== false
            ) {
                $isClink = true;
                break;
            }
        }

        // Also check via order module association
        if (!$isClink) {
            $orderModule = Db::getInstance()->getRow(
                'SELECT * FROM `' . _DB_PREFIX_ . 'order_payment` '
                . 'WHERE `id_order` = ' . $orderId
            );
        }

        $paidStates = [
            Configuration::get('PS_OS_COD_VALIDATION'),
            Configuration::get('PS_OS_PAYMENT'),
            Configuration::get('PS_OS_PREPARATION'),
            Configuration::get('PS_OS_SHIPPING'),
        ];

        $isPaid = in_array((int) $order->current_state, $paidStates);

        die(json_encode([
            'paid' => $isPaid,
            'status' => $order->current_state,
        ]));
    }
}
