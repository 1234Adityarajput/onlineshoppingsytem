<?php
require_once __DIR__ . '/d1_client.php';

$conn = d1_create_connection();
$GLOBALS['conn'] = $conn;
