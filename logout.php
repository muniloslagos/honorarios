<?php
declare(strict_types=1);

require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/claveunica.php';

if (isClaveUnicaSession(currentUser())) {
    logoutFromClaveUnica();
}
logoutUser();
redirectTo('index.php');
