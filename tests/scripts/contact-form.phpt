--TEST--
scripts/test-contact-form.php
--FILE--
<?php
require __DIR__ . '/../../scripts/test-contact-form.php';
--EXPECTREGEX--
\A(?s)(?!.*(?:\[FAIL\]|\bFAIL\b|Fatal error|Warning: |Deprecated: |Notice: )).*
