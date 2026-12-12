--TEST--
scripts/test-login-attempts-list-names.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-login-attempts-list-names.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
