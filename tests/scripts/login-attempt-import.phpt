--TEST--
scripts/test-login-attempt-import.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-login-attempt-import.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
