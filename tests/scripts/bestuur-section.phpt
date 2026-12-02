--TEST--
scripts/test-bestuur-section.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-bestuur-section.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
