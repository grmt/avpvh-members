--TEST--
scripts/test-page-translations.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-page-translations.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
