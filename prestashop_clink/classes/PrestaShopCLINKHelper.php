<?php
/**
 * PrestaShop CLINK Helper
 *
 * Utility class for BTC price conversion and CLINK protocol helpers.
 *
 * @author      WoompaLoompa
 * @copyright   2026 WoompaLoompa
 * @license     AFL-3.0 (https://opensource.org/licenses/AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class PrestaShopCLINKHelper
{
    const SATS_PER_BTC = 100000000;

    const COINGECKO_API = 'https://api.coingecko.com/api/v3/simple/price?ids=bitcoin&vs_currencies=';

    const CACHE_PREFIX = 'clink_btc_price_';

    const CACHE_DURATION = 300; // 5 minutes

    /**
     * Validate a CLINK offer string format.
     *
     * @param string $noffer The offer string to validate.
     * @return bool
     */
    public static function validateNoffer($noffer)
    {
        return is_string($noffer)
            && strpos($noffer, 'noffer1') === 0
            && strlen($noffer) > 60;
    }

    /**
     * Convert a fiat amount to satoshis.
     *
     * @param float  $amount   The fiat amount.
     * @param string $currency The currency code (e.g. USD, EUR).
     * @return int The amount in satoshis.
     */
    public static function convertToSats($amount, $currency)
    {
        $amount = (float) $amount;

        if ($amount <= 0) {
            return 0;
        }

        if (strtoupper($currency) === 'BTC') {
            return (int) round($amount * self::SATS_PER_BTC);
        }

        $btcPrice = self::getBtcPrice($currency);

        if (!$btcPrice || $btcPrice <= 0) {
            return 0;
        }

        $btcAmount = $amount / $btcPrice;

        return (int) round($btcAmount * self::SATS_PER_BTC);
    }

    /**
     * Get the BTC price in the given currency, with caching and optional fixed rate.
     *
     * @param string $currency The currency code.
     * @return float|null The BTC price, or null on failure.
     */
    public static function getBtcPrice($currency)
    {
        $fixedRate = Configuration::get('CLINK_FIXED_BTC_RATE');

        if (!empty($fixedRate) && is_numeric($fixedRate) && (float) $fixedRate > 0) {
            return (float) $fixedRate;
        }

        return self::fetchBtcPrice($currency);
    }

    /**
     * Fetch the current BTC price from CoinGecko.
     *
     * @param string $currency The currency code.
     * @return float|null
     */
    private static function fetchBtcPrice($currency)
    {
        $currency = strtolower($currency);
        $cacheKey = self::CACHE_PREFIX . $currency;

        $cached = Cache::retrieve($cacheKey);
        if ($cached !== false) {
            return (float) $cached;
        }

        $url = self::COINGECKO_API . urlencode($currency);

        $context = stream_context_create([
            'http' => [
                'timeout' => 10,
                'header' => "Accept: application/json\r\n",
            ],
        ]);

        $response = @file_get_contents($url, false, $context);

        if ($response === false) {
            return null;
        }

        $data = json_decode($response, true);

        if (!isset($data['bitcoin'][$currency])) {
            return null;
        }

        $price = (float) $data['bitcoin'][$currency];

        Cache::store($cacheKey, (string) $price, self::CACHE_DURATION);

        return $price;
    }

    /**
     * Format a satoshi amount for display.
     *
     * @param int    $amountSats The amount in satoshis.
     * @param string $format     The display format: 'sats', 'btc', or 'bip0177'.
     * @return string
     */
    public static function formatAmount($amountSats, $format = 'sats')
    {
        $amountSats = (int) $amountSats;

        switch ($format) {
            case 'btc':
                return sprintf('%.8f BTC', $amountSats / self::SATS_PER_BTC);
            case 'bip0177':
                return sprintf("\xE2\x82\xBF %.8f", $amountSats / self::SATS_PER_BTC);
            case 'sats':
            default:
                return number_format($amountSats) . ' sats';
        }
    }
}
