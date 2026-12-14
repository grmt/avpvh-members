--TEST--
scripts/test-tenant-site.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-tenant-site.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
