--TEST--
scripts/test-directory-without-ldap.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-directory-without-ldap.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
