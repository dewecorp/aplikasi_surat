<?php
// Copy file to database_config.php on each environment.
// Set values through hosting environment variables.
$host = getenv('DB_HOST') ?: 'localhost';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') ?: '';
$db   = getenv('DB_NAME') ?: 'sims';

mysqli_report(MYSQLI_REPORT_OFF);
$conn = mysqli_connect($host, $user, $pass, $db);
if (!$conn) {
    die('Connection failed: ' . mysqli_connect_error());
}
@mysqli_set_charset($conn, 'utf8mb4');
@mysqli_query($conn, "SET time_zone = '+07:00'");
