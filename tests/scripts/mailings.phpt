--TEST--
scripts/test-mailings.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-mailings.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
