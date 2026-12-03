--TEST--
scripts/test-filelist-send.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-filelist-send.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
