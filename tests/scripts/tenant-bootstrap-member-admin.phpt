--TEST--
Tenant bootstrap with the member screen
--FILE--
<?php
$argv = [__FILE__, "", "member_admin"];
require __DIR__ . "/../../scripts/test-tenant-bootstrap.php";
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
