<?php
require_once __DIR__ . '/core.php';

function delivery_zone_options()
{
    return [
        'Zone A' => [
            'areas' => 'Accra Mall, Airport, American House, Bawaleshie, East Legon, Flowerpot, Shiashie, UPSA',
            'fee' => 45.00,
        ],
        'Zone B' => [
            'areas' => 'Adjiriganor, Atomic Junction, Legon',
            'fee' => 50.00,
        ],
        'Zone C1' => [
            'areas' => '37, Airport Hills, Avenor, Cantonments, Dzorwulu, East Airport, Kisseiman, Madina, Manet Junction, North Industrial Area',
            'fee' => 55.00,
        ],
        'Zone C2' => [
            'areas' => 'Ogbojo, Trassaco, West Legon',
            'fee' => 55.00,
        ],
        'Zone D1' => [
            'areas' => 'Abeka, Abelempke, Achimota, Adenta, Agbogba, Akweteyman, Alajo, Alhaji, Ashale Botwe, Borteyman, Burma Camp',
            'fee' => 60.00,
        ],
        'Zone D2' => [
            'areas' => 'Christian Village, Circle, Fadama, GIMPA, Haatso, Kanda, Kokomlemle, Kotobabi, Labadi, Labone, Lapaz, Mamobi, Mile 7',
            'fee' => 60.00,
        ],
        'Zone D3' => [
            'areas' => 'Nanakrom, Newtown, Nima, North Legon, North Ridge, Odorgorno, Omanjor, Osu, Pigfarm, Ridge, Roman Ridge, Sankara',
            'fee' => 60.00,
        ],
        'Zone G1' => [
            'areas' => 'Ablekuma, Abokobi, Agape, Amrahia, Ashaiman, Lebanon, Ayimensah, Danfa, Gbawe, Glefe, Mamprobi, Oyarifa',
            'fee' => 80.00,
        ],
        'Zone G2' => [
            'areas' => 'Pokuase, Santeo, SCC, Sowutuom, Tema Comm. 4-12, Tema Comm. 22 Annex, Tettegu, Weija',
            'fee' => 80.00,
        ],
        'Zone J' => [
            'areas' => '2 to 4 business days · Kumasi',
            'fee' => 80.00,
        ],
        'Zone H1' => [
            'areas' => 'Amanfrom, Ashiyie, Bortianor, Mayera, Medie, Michelle Camp, Oyibi, Tema Comm. 1-3, Tema Comm. 13-17, Tema Comm. 19-24',
            'fee' => 85.00,
        ],
        'Zone H2' => [
            'areas' => 'Tuba, Weija Broadcasting, West Hills',
            'fee' => 85.00,
        ],
        'Zone K' => [
            'areas' => '2 to 4 business days · Outside Greater Accra Region',
            'fee' => 85.00,
        ],
        'Zone I' => [
            'areas' => 'Afienya, Amansaman, Aplaku, Kasoa, Kasoa Old Market, Kotoku, Kpone, Tema Comm. 25',
            'fee' => 90.00,
        ],
        'Zone L1' => [
            'areas' => 'Aburi, Ashesi University, Central University, Dawhenya, Doboro, Dodowa, Kasoa Millennium City, Kokrobite, New Tema',
            'fee' => 100.00,
        ],
        'Zone L2' => [
            'areas' => 'Nsawam, Peduase, Prampram, Sapeiman',
            'fee' => 100.00,
        ],
    ];
}

function delivery_ghana_regions()
{
    return [
        'Ahafo' => 'Ahafo',
        'Ashanti' => 'Ashanti',
        'Bono' => 'Bono',
        'Bono East' => 'Bono East',
        'Central' => 'Central',
        'Eastern' => 'Eastern',
        'Greater Accra' => 'Greater Accra',
        'North East' => 'North East',
        'Northern' => 'Northern',
        'Oti' => 'Oti',
        'Savannah' => 'Savannah',
        'Upper East' => 'Upper East',
        'Upper West' => 'Upper West',
        'Volta' => 'Volta',
        'Western' => 'Western',
        'Western North' => 'Western North',
    ];
}

function delivery_zone_applies($country, $region)
{
    return $country === 'Ghana' && $region === 'Greater Accra';
}

function delivery_selection_from_input($country, $region, $zone)
{
    $zones = delivery_zone_options();
    $zone = trim((string) $zone);

    if (!delivery_zone_applies($country, $region)) {
        if ($zone !== '') {
            throw new InvalidArgumentException('Delivery zones are only available for Greater Accra.');
        }

        return [
            'zone' => null,
            'fee' => 0.00,
        ];
    }

    if ($zone === '' || !isset($zones[$zone])) {
        throw new InvalidArgumentException('Choose a delivery zone for Greater Accra.');
    }

    return [
        'zone' => $zone,
        'fee' => (float) $zones[$zone]['fee'],
    ];
}
