<?php
require_once __DIR__ . '/core.php';

function currency_options()
{
    return [
        'GHS' => [
            'country' => 'GHANA (GH)',
            'name' => 'Ghana Cedi',
            'symbol' => '₵',
            'prefix' => '₵ ',
            'suffix' => '',
        ],
        'AUD' => [
            'country' => 'AUSTRALIA (AU)',
            'name' => 'Australian Dollar',
            'symbol' => 'A$',
            'prefix' => 'A$ ',
            'suffix' => '',
        ],
        'CAD' => [
            'country' => 'CANADA (CA)',
            'name' => 'Canadian Dollar',
            'symbol' => 'C$',
            'prefix' => 'C$ ',
            'suffix' => '',
        ],
        'EUR' => [
            'country' => 'EUROZONE (EU)',
            'name' => 'Euro',
            'symbol' => '€',
            'prefix' => '€ ',
            'suffix' => '',
        ],
        'GBP' => [
            'country' => 'UNITED KINGDOM (GB)',
            'name' => 'British Pound',
            'symbol' => '£',
            'prefix' => '£ ',
            'suffix' => '',
        ],
        'NGN' => [
            'country' => 'NIGERIA (NG)',
            'name' => 'Nigerian Naira',
            'symbol' => '₦',
            'prefix' => '₦ ',
            'suffix' => '',
        ],
        'USD' => [
            'country' => 'UNITED STATES (US)',
            'name' => 'US Dollar',
            'symbol' => '$',
            'prefix' => 'US$ ',
            'suffix' => '',
        ],
    ];
}

function currency_cached_rates()
{
    static $loaded = false;
    static $ratesData = null;
    if ($loaded) {
        return $ratesData;
    }
    $loaded = true;

    $cachePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'inri_currency_rates.json';
    $cachedData = null;
    if (is_file($cachePath)) {
        $cachedJson = file_get_contents($cachePath);
        if ($cachedJson === false) {
            error_log('INRI currency cache could not be read.');
        } else {
            $decodedCache = json_decode($cachedJson, true);
            if (
                is_array($decodedCache)
                && isset($decodedCache['rates'], $decodedCache['cached_at'], $decodedCache['source_updated_at'])
                && is_array($decodedCache['rates'])
                && is_numeric($decodedCache['cached_at'])
                && is_numeric($decodedCache['source_updated_at'])
            ) {
                $cacheIsValid = true;
                foreach (array_keys(currency_options()) as $currencyCode) {
                    $rate = $decodedCache['rates'][$currencyCode] ?? null;
                    if (!is_numeric($rate) || !is_finite((float) $rate) || (float) $rate <= 0) {
                        $cacheIsValid = false;
                        break;
                    }
                }
                if ($cacheIsValid) {
                    $cachedData = $decodedCache;
                } else {
                    error_log('INRI currency cache contained invalid rates.');
                }
            } else {
                error_log('INRI currency cache could not be decoded.');
            }
        }
    }

    $now = time();
    if ($cachedData !== null && (int) $cachedData['cached_at'] >= $now - 86400) {
        $cachedData['stale'] = false;
        $ratesData = $cachedData;
        return $ratesData;
    }

    $url = 'https://open.er-api.com/v6/latest/GHS';
    $responseBody = false;
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'INRI Storefront Currency Rates',
        ]);
        $responseBody = curl_exec($curl);
        $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($responseBody === false || $httpStatus < 200 || $httpStatus >= 300) {
            error_log('INRI currency rate request failed with HTTP status ' . $httpStatus . '.');
            $responseBody = false;
        }
        curl_close($curl);
    } else {
        $context = stream_context_create([
            'http' => [
                'timeout' => 5,
                'ignore_errors' => true,
            ],
        ]);
        $responseBody = file_get_contents($url, false, $context);
        if ($responseBody === false) {
            error_log('INRI currency rate request failed.');
        }
    }

    if ($responseBody !== false) {
        $rateResponse = json_decode($responseBody, true);
        if (
            is_array($rateResponse)
            && ($rateResponse['result'] ?? '') === 'success'
            && ($rateResponse['base_code'] ?? '') === 'GHS'
            && isset($rateResponse['rates'])
            && is_array($rateResponse['rates'])
        ) {
            $rates = [];
            foreach (array_keys(currency_options()) as $currencyCode) {
                $rate = $rateResponse['rates'][$currencyCode] ?? null;
                if (is_numeric($rate) && (float) $rate > 0) {
                    $rates[$currencyCode] = (float) $rate;
                }
            }

            if (count($rates) === count(currency_options())) {
                $freshData = [
                    'rates' => $rates,
                    'cached_at' => $now,
                    'source_updated_at' => isset($rateResponse['time_last_update_unix'])
                        ? (int) $rateResponse['time_last_update_unix']
                        : $now,
                    'stale' => false,
                ];
                $cacheJson = json_encode($freshData);
                if ($cacheJson === false || file_put_contents($cachePath, $cacheJson, LOCK_EX) === false) {
                    error_log('INRI currency rates could not be written to the local cache.');
                }
                $ratesData = $freshData;
                return $ratesData;
            }
            error_log('INRI currency rate response did not include every supported currency.');
        } else {
            error_log('INRI currency rate response was invalid.');
        }
    }

    if ($cachedData !== null) {
        $cachedData['stale'] = true;
        $ratesData = $cachedData;
        return $ratesData;
    }

    return null;
}

function currency_current()
{
    $options = currency_options();
    if (isset($_GET['currency']) && is_string($_GET['currency'])) {
        $requestedCurrency = strtoupper(trim($_GET['currency']));
        if (isset($options[$requestedCurrency])) {
            $_SESSION['inri_currency'] = $requestedCurrency;
        }
    }

    $currency = $_SESSION['inri_currency'] ?? 'GHS';
    if (!is_string($currency) || !isset($options[$currency])) {
        $currency = 'GHS';
        $_SESSION['inri_currency'] = $currency;
    }

    if ($currency !== 'GHS' && currency_exchange_rate($currency) === null) {
        return 'GHS';
    }

    return $currency;
}

function currency_exchange_rate($currencyCode)
{
    if ($currencyCode === 'GHS') {
        return 1.0;
    }

    $rateData = currency_cached_rates();
    if ($rateData === null || !isset($rateData['rates'][$currencyCode])) {
        return null;
    }

    return (float) $rateData['rates'][$currencyCode];
}

function currency_format($amountInGhs, $currencyCode = null)
{
    $currencyCode = $currencyCode ?? currency_current();
    $options = currency_options();
    if (!isset($options[$currencyCode])) {
        $currencyCode = 'GHS';
    }

    $rate = currency_exchange_rate($currencyCode);
    if ($rate === null) {
        $currencyCode = 'GHS';
        $rate = 1.0;
    }

    $currency = $options[$currencyCode];
    return $currency['prefix']
        . number_format((float) $amountInGhs * $rate, 2)
        . $currency['suffix'];
}

function currency_rate_status($currencyCode)
{
    $preferredCurrency = $_SESSION['inri_currency'] ?? 'GHS';
    if ($currencyCode === 'GHS' && $preferredCurrency !== 'GHS' && currency_exchange_rate($preferredCurrency) === null) {
        return 'Exchange rates are unavailable; prices are shown in Ghana Cedi.';
    }

    if ($currencyCode === 'GHS') {
        return '';
    }

    $rateData = currency_cached_rates();
    if ($rateData === null) {
        return 'Exchange rates are unavailable; prices are shown in Ghana Cedi.';
    }

    if (!empty($rateData['stale'])) {
        return 'Using the last available ExchangeRate-API rate, updated '
            . date('M j, Y', (int) $rateData['source_updated_at'])
            . '.';
    }

    return 'Daily mid-market rate from ExchangeRate-API. Your payment provider may use a different rate.';
}

function currency_display_config($currencyCode)
{
    $options = currency_options();
    if (!isset($options[$currencyCode])) {
        $currencyCode = 'GHS';
    }
    $currency = $options[$currencyCode];
    return [
        'rate' => currency_exchange_rate($currencyCode) ?? 1.0,
        'prefix' => $currency['prefix'],
        'suffix' => $currency['suffix'],
    ];
}
