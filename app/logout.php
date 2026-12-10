<?php
session_start();
require_once 'includes/config.php';
require_once 'includes/helpers.php';
impersonationEnd('logout', false);
session_destroy();
header('Location: login.php');
exit;
?>
