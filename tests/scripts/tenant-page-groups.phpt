--TEST--
scripts/test-tenant-page-groups.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-tenant-page-groups.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
