--TEST--
scripts/test-address-quality.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-address-quality.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
