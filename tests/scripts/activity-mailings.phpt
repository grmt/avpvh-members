--TEST--
scripts/test-activity-mailings.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-activity-mailings.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
