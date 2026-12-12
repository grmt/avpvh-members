--TEST--
includes/class-login-aliases.php stops when loaded outside WordPress
--FILE--
<?php
require __DIR__ . '/../../includes/class-login-aliases.php';
echo 'still running';
--EXPECT--
