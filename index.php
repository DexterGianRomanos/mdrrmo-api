<?php

declare(strict_types=1);

header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=UTF-8');

echo json_encode([
    'success' => true,
    'message' => 'MDRRMO API is running.',
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
