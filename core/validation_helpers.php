<?php
/*
 * Shared server-side checks for what people type in forms. The browser checks
 * the same things, but these run on the server, so they cannot be skipped.
 */

/** Names: letters (with accents), spaces, apostrophes, hyphens and dots. No digits or symbols. */
function inri_valid_person_name($name)
{
    return is_string($name)
        && strlen($name) <= 100
        && preg_match('/\A\p{L}[\p{L}\p{M} \'’.-]{0,99}\z/u', $name) === 1;
}

/** Phone numbers: digits with optional +, spaces, brackets and dashes. */
function inri_valid_phone($phone)
{
    return is_string($phone)
        && strlen($phone) <= 30
        && preg_match('/\A\+?[0-9(][0-9 ()-]{5,28}\z/', $phone) === 1;
}

/** Free text (addresses, notes): valid UTF-8 with no hidden control characters. */
function inri_clean_text($text, $allowNewLines = false)
{
    if (!is_string($text) || preg_match('//u', $text) !== 1) {
        return false;
    }
    $pattern = $allowNewLines ? '/[^\P{C}\n\r\t]/u' : '/\p{C}/u';
    return preg_match($pattern, $text) !== 1;
}
