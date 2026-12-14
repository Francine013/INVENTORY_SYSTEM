<?php
$image = __DIR__ . '/../IMAGES/loginlogo.png';

if (file_exists($image)) {
    header('Content-Type: image/png');
    readfile($image);
    exit;
}

http_response_code(404);
echo 'Logo not found.';
?>