--TEST--
scripts/test-wp-cli-guards.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-wp-cli-guards.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
