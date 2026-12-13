--TEST--
scripts/test-redirect-exit.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-redirect-exit.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
