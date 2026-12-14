<?php
declare(strict_types=1);

/**
 * Router for `php -S` in scripts/test-mailing-html-upload.php: one real
 * HTTP request per mailing save, so PHP itself received the uploaded file.
 * Every request starts from the in-memory fixture, saves a draft for the
 * boek group through AVPVH_Mailings_Admin::handle_save() with the posted
 * fields and file, and answers with JSON: where it redirects and the body.
 */

require_once __DIR__ . '/http-server.php';
test_http_server_coverage();
require_once __DIR__ . '/mailings.php';

$post  = $_POST;
$files = $_FILES;
test_reset();
$GLOBALS['test']['groups'] = ['leden', 'boek'];
$boek = make_list('Boek', 'practical', ['boek'], ['boek'], [], [['activity', 30]]);
$_POST  = $post + ['id' => 0, 'list_ids' => [$boek]];
$_FILES = $files;

$redirect = run_handler([AVPVH_Mailings_Admin::class, 'handle_save']);
$id = (int) (preg_match('/[?&]id=(\d+)/', $redirect, $m) ? $m[1] : 0);
header('Content-Type: application/json');
echo json_encode([
    'redirect' => $redirect,
    'body'     => $id ? AVPVH_Mailings::get_mailing($id)->body : null,
    'uploaded' => isset($files['html_file']['tmp_name']) && is_uploaded_file((string) $files['html_file']['tmp_name']),
]);
