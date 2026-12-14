--TEST--
scripts/test-tenant-healthcheck.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-tenant-healthcheck.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
