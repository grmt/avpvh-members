--TEST--
admin/address-review.php stops when loaded outside WordPress
--FILE--
<?php
require __DIR__ . '/../../admin/address-review.php';
echo 'still running';
--EXPECT--
