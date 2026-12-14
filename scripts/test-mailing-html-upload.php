<?php
declare(strict_types=1);

/**
 * The HTML upload of a mailing, through a real HTTP request: `php -S`
 * runs AVPVH_Mailings_Admin::handle_save() (tests/fixtures/
 * mailing-upload-router.php) and this script posts multipart forms to it,
 * as `curl -F` would. Only then does is_uploaded_file() accept the file.
 * Fictitious content only.
 *
 * Run: php scripts/test-mailing-html-upload.php
 */

require_once dirname(__DIR__) . '/tests/fixtures/http-server.php';

$failures = 0;
function check(string $label, bool $ok, mixed $detail = null): void {
    global $failures;
    echo ($ok ? '[OK] ' : '[FAIL] ') . $label . ($ok || $detail === null ? '' : ' — ' . json_encode($detail)) . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

$server = new Test_Http_Server(dirname(__DIR__) . '/tests/fixtures/mailing-upload-router.php');
$save = static fn(array $fields, array $files = []): array => (array) json_decode($server->post($fields, $files), true);

$html = "<!doctype html><html><head><title>Brief</title><style>p{color:red}</style></head>"
    . "<body class=\"x\">\n<p>Beste leden,</p><script>alert(1)</script><p>Tot ziens</p>\n</body></html>";
$r = $save(['subject' => 'Nieuwsbrief', 'body' => '<p>uit het veld</p>'], ['html_file' => ['brief.html', $html]]);
check('the server received a real upload', ($r['uploaded'] ?? false) === true, $r);
check('the uploaded file becomes the body', ($r['body'] ?? '') === '<p>Beste leden,</p><p>Tot ziens</p>', $r);
check('only the body of the document is kept, without head or style', !str_contains((string) ($r['body'] ?? ''), 'Brief') && !str_contains((string) ($r['body'] ?? ''), 'color'), $r);
check('scripts are removed from the upload', !str_contains((string) ($r['body'] ?? ''), 'script'), $r);
check('the draft is saved and opened again', str_contains((string) ($r['redirect'] ?? ''), 'view=edit'), $r);

$r = $save(['subject' => 'Zonder body-tag'], ['html_file' => ['brief.HTM', '<p>Alleen een fragment</p>']]);
check('a fragment without <body> is used whole (.HTM, any case)', ($r['body'] ?? '') === '<p>Alleen een fragment</p>', $r);

$r = $save(['subject' => 'Verkeerd bestand', 'body' => '<p>blijft</p>'], ['html_file' => ['brief.pdf', '%PDF-1.4']]);
check('a file that is not .html is refused', str_contains((string) ($r['redirect'] ?? ''), 'mailing_error=html') && ($r['body'] ?? null) === null, $r);

$r = $save(['subject' => 'Zonder bestand', 'body' => '<p>uit het veld</p>']);
check('without a file the editor body is kept', ($r['body'] ?? '') === '<p>uit het veld</p>' && ($r['uploaded'] ?? true) === false, $r);

$server->stop();
echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) FAILED.\n";
exit($failures === 0 ? 0 : 1);
