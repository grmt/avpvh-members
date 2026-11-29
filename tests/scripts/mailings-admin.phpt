--TEST--
scripts/test-mailings-admin.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-mailings-admin.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
