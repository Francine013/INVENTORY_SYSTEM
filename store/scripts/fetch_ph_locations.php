<?php
// Usage (CLI): php fetch_ph_locations.php [url]
// Usage (web): /store/scripts/fetch_ph_locations.php?url=...
// Default: you must provide a valid URL that returns JSON structured similarly to the sample.

$defaultUrl = '';
if (php_sapi_name() === 'cli') {
    $url = $argv[1] ?? $defaultUrl;
} else {
    $url = $_GET['url'] ?? $defaultUrl;
}

if (empty($url)) {
    echo "No URL provided. Usage: php fetch_ph_locations.php [url]\n";
    echo "Example: php fetch_ph_locations.php https://example.com/full_ph_locations.json\n";
    exit(1);
}

$dest = __DIR__ . '/../data/ph_locations.json';

// try cURL first
if (function_exists('curl_version')) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    $data = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($code >= 200 && $code < 300 && $data !== false) {
        file_put_contents($dest, $data);
        echo "Downloaded to: $dest\n";
        exit(0);
    }
    echo "Failed to download (HTTP $code) - $err\n";
} elseif (ini_get('allow_url_fopen')) {
    $data = @file_get_contents($url);
    if ($data !== false) {
        file_put_contents($dest, $data);
        echo "Downloaded to: $dest\n";
        exit(0);
    }
    echo "Failed to download via file_get_contents()\n";
} else {
    echo "No available HTTP client (cURL disabled and allow_url_fopen off).\n";
}

exit(1);
