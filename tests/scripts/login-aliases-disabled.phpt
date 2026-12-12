--TEST--
Login aliases disabled: no directory writes or scheduled synchronization
--ENV--
TEST_ALIASES_DISABLED=1
--FILE--
<?php
require __DIR__ . '/../../scripts/test-login-aliases.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
