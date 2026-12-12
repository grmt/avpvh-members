--TEST--
scripts/test-login-aliases.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-login-aliases.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
