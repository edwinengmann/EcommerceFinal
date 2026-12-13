<?php

function password_validation_error($password)
{
    if (!is_string($password)) {
        return 'Enter a password.';
    }

    $passwordLength = strlen($password);
    if ($passwordLength < 8) {
        return 'Use at least 8 characters.';
    }
    if ($passwordLength > 64) {
        return 'Use no more than 64 characters.';
    }
    if (preg_match('/\s/', $password)) {
        return 'Spaces are not allowed in passwords.';
    }
    // Only English letters, numbers and standard keyboard symbols: no Chinese or
    // other scripts, emoji, accents or invisible characters.
    if (!preg_match('/\A[\x21-\x7E]+\z/', $password)) {
        return 'Use only English letters (A–Z, a–z), numbers and keyboard symbols such as ! @ # $ % & * ? -';
    }
    if (preg_match('/\A[0-9]+\z/', $password) || preg_match('/\A[A-Za-z]+\z/', $password)) {
        return 'Your password cannot contain only numbers or only letters.';
    }
    if (!preg_match('/[a-z]/', $password)) {
        return 'Add at least one lowercase letter.';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        return 'Add at least one uppercase letter.';
    }
    if (!preg_match('/[0-9]/', $password)) {
        return 'Add at least one number.';
    }
    if (!preg_match('/[!-\/:-@\[-`{-~]/', $password)) {
        return 'Add at least one special character, such as !, @, #, or $.';
    }

    return null;
}
