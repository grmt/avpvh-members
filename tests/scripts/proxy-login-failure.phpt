--TEST--
scripts/test-proxy-login-failure.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-proxy-login-failure.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
