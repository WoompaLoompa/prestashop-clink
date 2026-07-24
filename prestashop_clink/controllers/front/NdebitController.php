<?php
/**
 * CLINK Ndebit Controller (AJAX)
 *
 * Handles saving ndebit strings and processing subscription renewals.
 *
 * @author      WoompaLoompa
 * @copyright   2026 WoompaLoompa
 * @license     AFL-3.0 (https://opensource.org/licenses/AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/../../classes/ClinkSubscription.php';
require_once dirname(__FILE__) . '/../../classes/PrestaShopCLINKHelper.php';

class Prestashop_ClinkNdebitModuleFrontController extends ModuleFrontController
{
    public function initContent()
    {
        header('Content-Type: application/json');

        $action = Tools::getValue('action_type', '');

        switch ($action) {
            case 'save':
                $this->saveNdebit();
                break;
            case 'list':
                $this->listSubscriptions();
                break;
            case 'cancel':
                $this->cancelSubscription();
                break;
            case 'process_renewal':
                $this->processRenewal();
                break;
            default:
                die(json_encode(['success' => false, 'error' => 'Invalid action']));
        }
    }

    /**
     * Save an ndebit string for a subscription.
     */
    private function saveNdebit()
    {
        $orderId = (int) Tools::getValue('order_id', 0);
        $ndebit = Tools::getValue('ndebit', '');

        if (!$orderId) {
            die(json_encode(['success' => false, 'error' => 'Invalid order']));
        }

        if (empty($ndebit) || strpos($ndebit, 'ndebit1') !== 0 || strlen($ndebit) < 50) {
            die(json_encode(['success' => false, 'error' => 'Invalid ndebit format']));
        }

        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            die(json_encode(['success' => false, 'error' => 'Order not found']));
        }

        // Get order details
        $customer = new Customer($order->id_customer);
        $cart = new Cart($order->id_cart);

        // Get the first product from the order (for subscription)
        $orderProducts = $order->getProducts();
        if (empty($orderProducts)) {
            die(json_encode(['success' => false, 'error' => 'No products in order']));
        }

        $product = $orderProducts[0];
        $productObj = new Product($product['product_id']);

        // Determine subscription interval
        $intervalType = 'month';
        $intervalCount = 1;

        if (Validate::isLoadedObject($productObj)) {
            // Check if product has recurring settings
            if (property_exists($productObj, 'recurring_frequency') && $productObj->recurring_frequency > 0) {
                $intervalCount = (int) $productObj->recurring_frequency;
            }
            if (property_exists($productObj, 'recurring_unit')) {
                $unitMap = ['day' => 'day', 'week' => 'week', 'month' => 'month', 'year' => 'year'];
                $intervalType = isset($unitMap[$productObj->recurring_unit]) ? $productObj->recurring_unit : 'month';
            }
        }

        // Calculate amounts
        $amountFiat = (float) $product['total_wt'];
        $currency = new Currency($order->id_currency);
        $amountSats = PrestaShopCLINKHelper::convertToSats($amountFiat, $currency->iso_code);

        // Create subscription
        $subscription = new ClinkSubscription();
        $subscription->id_order = $orderId;
        $subscription->id_customer = (int) $order->id_customer;
        $subscription->id_product = (int) $product['product_id'];
        $subscription->ndebit = $ndebit;
        $subscription->amount_sats = $amountSats;
        $subscription->amount_fiat = $amountFiat;
        $subscription->currency = $currency->iso_code;
        $subscription->interval_type = $intervalType;
        $subscription->interval_count = $intervalCount;
        $subscription->next_billing_date = $subscription->calculateNextBillingDate();
        $subscription->status = 1;
        $subscription->date_add = date('Y-m-d H:i:s');
        $subscription->date_upd = date('Y-m-d H:i:s');

        if ($subscription->add()) {
            // Add order note
            $history = new OrderHistory();
            $history->id_order = $orderId;
            $history->changeIdOrderState((int) Configuration::get('PS_OS_PAYMENT'), $orderId);
            $history->addWithemail(true);

            die(json_encode([
                'success' => true,
                'message' => 'Auto-renewal enabled',
                'subscription_id' => $subscription->id,
            ]));
        }

        die(json_encode(['success' => false, 'error' => 'Failed to save subscription']));
    }

    /**
     * List subscriptions for the current customer.
     */
    private function listSubscriptions()
    {
        if (!$this->context->customer->id) {
            die(json_encode(['success' => false, 'error' => 'Not logged in']));
        }

        $subscriptions = ClinkSubscription::getByCustomerId($this->context->customer->id);

        die(json_encode([
            'success' => true,
            'subscriptions' => $subscriptions,
        ]));
    }

    /**
     * Cancel a subscription.
     */
    private function cancelSubscription()
    {
        $subscriptionId = (int) Tools::getValue('subscription_id', 0);

        if (!$subscriptionId) {
            die(json_encode(['success' => false, 'error' => 'Invalid subscription']));
        }

        $subscription = new ClinkSubscription($subscriptionId);
        if (!Validate::isLoadedObject($subscription)) {
            die(json_encode(['success' => false, 'error' => 'Subscription not found']));
        }

        // Verify ownership
        if ($subscription->id_customer != $this->context->customer->id) {
            die(json_encode(['success' => false, 'error' => 'Access denied']));
        }

        $subscription->deactivate();

        die(json_encode([
            'success' => true,
            'message' => 'Subscription cancelled',
        ]));
    }

    /**
     * Process a subscription renewal via CLINK Debit.
     *
     * This is called by a cron job or manual trigger.
     * In production, you'd call this from a server-side cron
     * that processes due renewals.
     */
    private function processRenewal()
    {
        // Security: only allow from CLI or with a valid admin token
        if (!php_sapi_name() === 'cli' && !$this->context->employee) {
            die(json_encode(['success' => false, 'error' => 'Unauthorized']));
        }

        $subscriptionId = (int) Tools::getValue('subscription_id', 0);

        if ($subscriptionId) {
            // Process single subscription
            $subscription = new ClinkSubscription($subscriptionId);
            if (!Validate::isLoadedObject($subscription)) {
                die(json_encode(['success' => false, 'error' => 'Subscription not found']));
            }

            $result = $this->processSingleRenewal($subscription);
            die(json_encode($result));
        }

        // Process all due renewals
        $dueRenewals = ClinkSubscription::getDueRenewals();
        $results = [];

        foreach ($dueRenewals as $data) {
            $subscription = new ClinkSubscription($data['id_clink_subscription']);
            if (Validate::isLoadedObject($subscription)) {
                $results[] = $this->processSingleRenewal($subscription);
            }
        }

        die(json_encode([
            'success' => true,
            'processed' => count($results),
            'results' => $results,
        ]));
    }

    /**
     * Process a single renewal using CLINK Debit.
     *
     * @param ClinkSubscription $subscription
     * @return array
     */
    private function processSingleRenewal(ClinkSubscription $subscription)
    {
        // Create a new order for the renewal
        $cart = new Cart();
        $cart->id_customer = $subscription->id_customer;
        $cart->id_currency = Currency::getIdByIsoCode($subscription->currency);
        $cart->id_lang = $this->context->language->id;
        $cart->id_guest = $this->context->cookie->id_guest;
        $cart->secure_key = $this->context->cookie->secure_key;

        // Add the product to cart
        $cart->updateQty(1, $subscription->id_product);
        $cart->save();

        // Validate and create order
        $customer = new Customer($subscription->id_customer);
        $this->module->validateOrder(
            $cart->id,
            (int) Configuration::get('CLINK_OS_AWAITING'),
            $cart->getOrderTotal(true),
            $this->module->displayName . ' - Renewal',
            null,
            [],
            $cart->id_currency,
            false,
            $customer->secure_key
        );

        $orderId = (int) $this->module->currentOrder;

        if (!$orderId) {
            return [
                'subscription_id' => $subscription->id,
                'success' => false,
                'error' => 'Failed to create renewal order',
            ];
        }

        // Store ndebit on the new order for processing
        $order = new Order($orderId);
        $order->note = json_encode([
            'clink_ndebit' => $subscription->ndebit,
            'clink_amount_sats' => $subscription->amount_sats,
            'clink_renewal' => true,
            'clink_subscription_id' => $subscription->id,
        ]);
        $order->update();

        // Mark subscription as renewed
        $subscription->markRenewed();

        return [
            'subscription_id' => $subscription->id,
            'order_id' => $orderId,
            'success' => true,
            'next_billing_date' => $subscription->next_billing_date,
        ];
    }
}
