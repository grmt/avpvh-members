--TEST--
includes/class-address-cleanup.php stops when loaded outside WordPress
--FILE--
<?php
require __DIR__ . '/../../includes/class-address-cleanup.php';
echo 'still running';
--EXPECT--
