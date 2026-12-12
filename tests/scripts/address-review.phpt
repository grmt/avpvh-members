--TEST--
scripts/test-address-review.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-address-review.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
