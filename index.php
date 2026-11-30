<?php
// Serve the Citizen Public Portal (public.html) as the default landing page for /service1/ (or /LP-PAO_Smart_Data/)
// Admins & Executives can sign in via the "เข้าสู่ระบบ" button (./login.html) or ./index.html
require_once __DIR__ . '/php_server/config.php';
security_apply_http_headers(false);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
readfile(__DIR__ . '/public.html');
