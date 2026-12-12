--TEST--
scripts/test-login-attempt-email.php with deterministic DNS
--INI--
disable_functions=checkdnsrr
--FILE--
<?php
require __DIR__ . '/../../scripts/test-login-attempt-email.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
