--TEST--
scripts/test-mailing-html-upload.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-mailing-html-upload.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
