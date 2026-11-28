<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

flash_set('warning', 'Registration Closed', 'Student accounts are created by the Registrar or CS Department. Please contact them to get your login credentials.');
header('Location: login.php');
exit;
?>