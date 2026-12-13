<?php
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/delivery_helpers.php';
require_once __DIR__ . '/validation_helpers.php';

function delivery_country_options()
{
    return [
        'Australia' => 'Australia',
        'Canada' => 'Canada',
        'France' => 'France',
        'Germany' => 'Germany',
        'Ghana' => 'Ghana',
        'Ireland' => 'Ireland',
        'Nigeria' => 'Nigeria',
        'Netherlands' => 'Netherlands',
        'United Kingdom' => 'United Kingdom',
        'United States' => 'United States',
    ];
}

function delivery_phone_prefix_options()
{
    return [
        '+233' => 'Ghana (+233)',
        '+234' => 'Nigeria (+234)',
        '+1' => 'United States / Canada (+1)',
        '+44' => 'United Kingdom (+44)',
        '+61' => 'Australia (+61)',
        '+33' => 'France (+33)',
        '+49' => 'Germany (+49)',
        '+31' => 'Netherlands (+31)',
        '+353' => 'Ireland (+353)',
    ];
}

function address_read_input(array $source)
{
    $read = static function ($key) use ($source) {
        return isset($source[$key]) && is_string($source[$key])
            ? trim($source[$key])
            : '';
    };

    $firstName = $read('first_name');
    $lastName = $read('last_name');
    $country = $read('country');
    $region = $read('region');
    $address = $read('address');
    $apartment = $read('apartment');
    $label = $read('address_label');
    $phonePrefix = $read('phone_country_code');
    $phoneInput = $read('phone_number');
    $phoneDigits = preg_replace('/\D+/', '', $phoneInput);

    if (!array_key_exists($country, delivery_country_options())) {
        throw new InvalidArgumentException('Choose a valid delivery country.');
    }
    if ($country !== 'Ghana' && $region === '') {
        throw new InvalidArgumentException('Enter the state, province, or region for your delivery address.');
    }
    if ($country === 'Ghana' && $region !== '' && !array_key_exists($region, delivery_ghana_regions())) {
        throw new InvalidArgumentException('Choose a valid Ghana region.');
    }
    if (
        $firstName === ''
        || strlen($firstName) > 100
        || $lastName === ''
        || strlen($lastName) > 100
        || strlen($region) > 100
        || $address === ''
        || strlen($address) > 4000
        || strlen($apartment) > 200
        || !array_key_exists($phonePrefix, delivery_phone_prefix_options())
        || strlen($phoneDigits) < 5
        || strlen($phoneDigits) > 20
        || strlen($label) > 80
    ) {
        throw new InvalidArgumentException('Check the name, country, address, and phone number, then try again.');
    }
    if (!inri_valid_person_name($firstName) || !inri_valid_person_name($lastName)) {
        throw new InvalidArgumentException('Use only letters in the first and last name (spaces, hyphens and apostrophes are fine).');
    }
    if (!preg_match('/\A[0-9 ()+.-]*\z/', $phoneInput)) {
        throw new InvalidArgumentException('Enter the phone number using digits only, e.g. 24 123 4567.');
    }
    if (!inri_clean_text($address, true) || !inri_clean_text($apartment) || !inri_clean_text($region) || !inri_clean_text($label)) {
        throw new InvalidArgumentException('The address contains characters that are not allowed. Please retype it.');
    }

    return [
        'address_label' => $label !== '' ? $label : 'Saved address',
        'first_name' => $firstName,
        'last_name' => $lastName,
        'country' => $country,
        'region' => $region === '' ? null : $region,
        'address' => $address,
        'apartment' => $apartment === '' ? null : $apartment,
        'phone' => $phonePrefix . ' ' . $phoneDigits,
    ];
}

function address_save($connection, $customerId, array $address)
{
    $apartment = $address['apartment'] ?? '';
    $region = $address['region'] ?? '';
    $findStatement = $connection->prepare(
        "SELECT address_id FROM inri_customer_addresses
        WHERE customer_id = ? AND first_name = ? AND last_name = ? AND country = ?
            AND COALESCE(region, '') = ? AND address = ? AND COALESCE(apartment, '') = ? AND phone = ?
        LIMIT 1"
    );
    $findStatement->bind_param(
        'isssssss',
        $customerId,
        $address['first_name'],
        $address['last_name'],
        $address['country'],
        $region,
        $address['address'],
        $apartment,
        $address['phone']
    );
    $findStatement->execute();
    $findStatement->bind_result($existingAddressId);
    $alreadySaved = $findStatement->fetch();
    $findStatement->close();

    if ($alreadySaved) {
        return (int) $existingAddressId;
    }

    $insertStatement = $connection->prepare(
        'INSERT INTO inri_customer_addresses (
            customer_id, address_label, first_name, last_name, country, region, address, apartment, phone
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insertStatement->bind_param(
        'issssssss',
        $customerId,
        $address['address_label'],
        $address['first_name'],
        $address['last_name'],
        $address['country'],
        $address['region'],
        $address['address'],
        $address['apartment'],
        $address['phone']
    );
    $insertStatement->execute();
    $addressId = (int) $connection->insert_id;
    $insertStatement->close();

    return $addressId;
}

function address_phone_parts($phone)
{
    foreach (array_keys(delivery_phone_prefix_options()) as $prefix) {
        if (strpos((string) $phone, $prefix . ' ') === 0 || strpos((string) $phone, $prefix) === 0) {
            return [
                'prefix' => $prefix,
                'number' => trim(substr((string) $phone, strlen($prefix))),
            ];
        }
    }

    return [
        'prefix' => '+233',
        'number' => (string) $phone,
    ];
}
