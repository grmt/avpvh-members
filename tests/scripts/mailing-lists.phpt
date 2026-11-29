--TEST--
scripts/test-mailing-lists.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-mailing-lists.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
