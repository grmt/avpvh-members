--TEST--
scripts/test-deferred-mail.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-deferred-mail.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
