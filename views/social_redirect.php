<?php
require_once __DIR__ . '/../core/core.php';

$socialProfiles = [
    'instagram' => 'https://www.instagram.com/_1nriworldwide?evlk=MmJ1aTN1YmxoanR6',
    'tiktok' => 'https://www.tiktok.com/@1nriworldwide?_r=1&_t=ZS-9C7JiekKBsK',
];
$network = isset($_GET['network']) && is_string($_GET['network']) ? $_GET['network'] : '';
if (!isset($socialProfiles[$network])) {
    http_response_code(404);
    redirect(app_url('index.php'));
}

require_login(auth_current_request_url());
redirect($socialProfiles[$network]);
