<?php

function product_is_on_sale($regularPrice, $salePrice)
{
    if (!is_numeric($regularPrice) || $salePrice === null || !is_numeric($salePrice)) {
        return false;
    }

    $regularPrice = (float) $regularPrice;
    $salePrice = (float) $salePrice;

    return $salePrice > 0 && $salePrice < $regularPrice;
}

function product_effective_price($regularPrice, $salePrice)
{
    return product_is_on_sale($regularPrice, $salePrice)
        ? (float) $salePrice
        : (float) $regularPrice;
}

function product_size_guide_rows()
{
    return [
        ['XS', 57, 49, 51],
        ['S', 62, 54, 52],
        ['M', 67, 59, 53],
        ['L', 72, 64, 55],
        ['XL', 77, 69, 57],
        ['XXL', 82, 74, 59],
    ];
}

/* ---------- Sizes and colour options ---------- */

function product_size_list($storedSizes)
{
    return array_values(array_intersect(
        ['S', 'M', 'L', 'XL', 'XXL', 'XXXL'],
        array_map('trim', explode(',', (string) $storedSizes))
    ));
}

/**
 * Colours are stored comma-separated, e.g. "Black, Off White, Olive #556B2F".
 * Returns a list of ['name' => 'Olive', 'hex' => '#556B2F' or null].
 */
function product_color_options($storedColors)
{
    $options = [];
    foreach (explode(',', (string) $storedColors) as $entry) {
        $entry = trim(preg_replace('/\s+/u', ' ', $entry));
        if ($entry === '') {
            continue;
        }
        $hex = null;
        if (preg_match('/\s*(#[0-9a-fA-F]{6}|#[0-9a-fA-F]{3})\z/', $entry, $match)) {
            $hex = strtoupper($match[1]);
            $entry = trim(substr($entry, 0, -strlen($match[0])));
        }
        if ($entry === '') {
            continue;
        }
        $key = strtolower($entry);
        if (isset($options[$key])) {
            continue;
        }
        $options[$key] = [
            'name' => $entry,
            'hex' => $hex ?? product_color_swatch($entry),
        ];
    }
    return array_values($options);
}

function product_color_names($storedColors)
{
    return array_map(static function ($option) {
        return $option['name'];
    }, product_color_options($storedColors));
}

/** Best-guess swatch for common colour names; null shows a text-only chip. */
function product_color_swatch($name)
{
    $palette = [
        'black' => '#111111', 'jet black' => '#0A0A0A', 'white' => '#FFFFFF', 'off white' => '#F4F1EA',
        'off-white' => '#F4F1EA', 'ivory' => '#FFFFF0', 'cream' => '#F3EAD3', 'beige' => '#E3D5B8',
        'sand' => '#D8C3A0', 'stone' => '#B9B0A2', 'khaki' => '#B7A57A', 'tan' => '#C8A27A',
        'brown' => '#6B4430', 'chocolate' => '#4B2E22', 'mocha' => '#7A5A48', 'camel' => '#C19A6B',
        'grey' => '#8C8C8C', 'gray' => '#8C8C8C', 'light grey' => '#C9C9C9', 'light gray' => '#C9C9C9',
        'heather grey' => '#B5B5B5', 'charcoal' => '#36454F', 'dark grey' => '#4A4A4A', 'dark gray' => '#4A4A4A',
        'navy' => '#1F2A44', 'navy blue' => '#1F2A44', 'blue' => '#2F5DA8', 'royal blue' => '#2A52BE',
        'sky blue' => '#87CEEB', 'baby blue' => '#A7C7E7', 'light blue' => '#ADD8E6', 'denim' => '#4F6D8F',
        'teal' => '#1F7A7A', 'turquoise' => '#40E0D0', 'green' => '#2E7D32', 'olive' => '#556B2F',
        'sage' => '#9CAF88', 'mint' => '#B5E3C6', 'forest green' => '#228B22', 'army green' => '#4B5320',
        'red' => '#C62828', 'burgundy' => '#800020', 'maroon' => '#800000', 'wine' => '#722F37',
        'pink' => '#F4A7B9', 'baby pink' => '#F4C2C2', 'hot pink' => '#FF69B4', 'purple' => '#6A1B9A',
        'lilac' => '#C8A2C8', 'lavender' => '#B57EDC', 'yellow' => '#F2C94C', 'mustard' => '#D4A017',
        'orange' => '#EF7D22', 'rust' => '#B7410E', 'gold' => '#C9A227', 'silver' => '#C0C0C0',
    ];
    $key = strtolower(trim($name));
    return $palette[$key] ?? null;
}

/**
 * Makes sure inri_products.color can hold a list of colours (it started as VARCHAR(60)).
 * Returns the column's usable length.
 */
function product_color_column_length($connection)
{
    static $length = null;
    if ($length !== null) {
        return $length;
    }
    $length = 60;
    try {
        $result = $connection->query(
            "SELECT CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inri_products' AND COLUMN_NAME = 'color'"
        );
        $row = $result ? $result->fetch_row() : null;
        if ($result) {
            $result->free();
        }
        $length = $row ? (int) $row[0] : 60;
        if ($length < 255) {
            $connection->query('ALTER TABLE inri_products MODIFY color VARCHAR(255) DEFAULT NULL');
            $length = 255;
        }
    } catch (mysqli_sql_exception $exception) {
        error_log('INRI could not widen the product colour column: ' . $exception->getMessage());
    }
    return $length;
}
