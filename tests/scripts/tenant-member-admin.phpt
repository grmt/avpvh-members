--TEST--
scripts/test-tenant-member-admin.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-tenant-member-admin.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
