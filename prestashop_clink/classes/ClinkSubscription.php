<?php
/**
 * CLINK Subscription Model
 *
 * Manages subscription data for CLINK Debit auto-renewal.
 *
 * @author      WoompaLoompa
 * @copyright   2026 WoompaLoompa
 * @license     AFL-3.0 (https://opensource.org/licenses/AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class ClinkSubscription extends ObjectModel
{
    /** @var int */
    public $id_clink_subscription;

    /** @var int */
    public $id_order;

    /** @var int */
    public $id_customer;

    /** @var int */
    public $id_product;

    /** @var string CLINK ndebit string */
    public $ndebit;

    /** @var int Amount in satoshis */
    public $amount_sats;

    /** @var float Amount in fiat currency */
    public $amount_fiat;

    /** @var string Currency code */
    public $currency;

    /** @var string Interval type: day, week, month, year */
    public $interval_type = 'month';

    /** @var int Interval count (e.g., every 2 months = type: month, count: 2) */
    public $interval_count = 1;

    /** @var string Next billing date */
    public $next_billing_date;

    /** @var string Last billing date */
    public $last_billing_date;

    /** @var int Status: 1 = active, 0 = inactive */
    public $status = 1;

    /** @var string Creation date */
    public $date_add;

    /** @var string Update date */
    public $date_upd;

    /**
     * @var array ObjectModel definition
     */
    public static $definition = [
        'table' => 'clink_subscription',
        'primary' => 'id_clink_subscription',
        'fields' => [
            'id_order' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true],
            'id_customer' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true],
            'id_product' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true],
            'ndebit' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 512],
            'amount_sats' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedInt', 'required' => true],
            'amount_fiat' => ['type' => self::TYPE_FLOAT, 'validate' => 'isPrice', 'required' => true],
            'currency' => ['type' => self::TYPE_STRING, 'validate' => 'isLanguageIsoCode', 'required' => true, 'size' => 3],
            'interval_type' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 20],
            'interval_count' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedInt', 'required' => true],
            'next_billing_date' => ['type' => self::TYPE_DATE, 'validate' => 'isDate', 'required' => true],
            'last_billing_date' => ['type' => self::TYPE_DATE, 'validate' => 'isDate'],
            'status' => ['type' => self::TYPE_BOOL, 'validate' => 'isBool'],
            'date_add' => ['type' => self::TYPE_DATE, 'validate' => 'isDate'],
            'date_upd' => ['type' => self::TYPE_DATE, 'validate' => 'isDate'],
        ],
    ];

    /**
     * Get active subscriptions due for renewal.
     *
     * @return array|int|null
     */
    public static function getDueRenewals()
    {
        return Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'clink_subscription`
            WHERE `status` = 1
            AND `next_billing_date` <= \'' . date('Y-m-d H:i:s') . '\'
            ORDER BY `next_billing_date` ASC'
        );
    }

    /**
     * Get subscription by order ID.
     *
     * @param int $orderId
     * @return array|false
     */
    public static function getByOrderId($orderId)
    {
        return Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'clink_subscription`
            WHERE `id_order` = ' . (int) $orderId
        );
    }

    /**
     * Get all subscriptions for a customer.
     *
     * @param int $customerId
     * @return array
     */
    public static function getByCustomerId($customerId)
    {
        return Db::getInstance()->executeS(
            'SELECT cs.*, p.name AS product_name
            FROM `' . _DB_PREFIX_ . 'clink_subscription` cs
            LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` p
                ON (cs.id_product = p.id_product AND p.id_lang = ' . (int) Context::getContext()->language->id . ')
            WHERE cs.id_customer = ' . (int) $customerId . '
            ORDER BY cs.date_add DESC'
        );
    }

    /**
     * Check if an order contains subscription products.
     *
     * @param int $orderId
     * @return bool
     */
    public static function orderHasSubscriptions($orderId)
    {
        $result = Db::getInstance()->getRow(
            'SELECT COUNT(*) AS total
            FROM `' . _DB_PREFIX_ . 'order_detail` od
            INNER JOIN `' . _DB_PREFIX_ . 'product` p ON (od.product_id = p.id_product)
            WHERE od.id_order = ' . (int) $orderId . '
            AND p.is_recurring = 1'
        );

        return isset($result['total']) && (int) $result['total'] > 0;
    }

    /**
     * Calculate the next billing date based on interval.
     *
     * @return string Date string
     */
    public function calculateNextBillingDate()
    {
        $now = new DateTime();
        $interval = null;

        switch ($this->interval_type) {
            case 'day':
                $interval = new DateInterval('P' . $this->interval_count . 'D');
                break;
            case 'week':
                $interval = new DateInterval('P' . $this->interval_count * 7 . 'D');
                break;
            case 'month':
                $interval = new DateInterval('P' . $this->interval_count . 'M');
                break;
            case 'year':
                $interval = new DateInterval('P' . $this->interval_count . 'Y');
                break;
            default:
                $interval = new DateInterval('P1M');
                break;
        }

        $now->add($interval);

        return $now->format('Y-m-d H:i:s');
    }

    /**
     * Update subscription after successful renewal.
     */
    public function markRenewed()
    {
        $this->last_billing_date = date('Y-m-d H:i:s');
        $this->next_billing_date = $this->calculateNextBillingDate();
        $this->update();
    }

    /**
     * Deactivate the subscription.
     */
    public function deactivate()
    {
        $this->status = 0;
        $this->update();
    }
}
