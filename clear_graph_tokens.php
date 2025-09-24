<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['loggedin'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

unset($_SESSION['graph_access_token'], $_SESSION['graph_refresh_token'], $_SESSION['graph_token_expires']);

echo json_encode(['success' => true, 'message' => 'Disconnected from Microsoft Graph']);
