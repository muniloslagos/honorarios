<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/claveunica.php';

$accessDenied = ($_COOKIE['cu_logout_notice'] ?? '') === 'access_denied';
setcookie('cu_logout_notice', '', claveUnicaLogoutNoticeOptions(time() - 3600));
logoutUser();
header('Cache-Control: no-store');
redirectTo($accessDenied ? 'index.php?notice=claveunica_denied' : 'index.php');
