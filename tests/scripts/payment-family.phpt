--TEST--
scripts/test-payment-family.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-payment-family.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
