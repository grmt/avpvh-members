<?php
declare(strict_types=1);

/**
 * A real HTTP server for tests that need what only a request gives, such
 * as an uploaded file (is_uploaded_file()). Starts `php -S` with a router
 * script, sends multipart POSTs like `curl -F`, and stops it at the end.
 *
 * When the test runs under PHPUnit with pcov, the server measures its own
 * coverage and that is added to the coverage of this .phpt job, so code
 * that only runs in the server counts in Codecov too. Without pcov the
 * test runs the same, without coverage.
 */

final class Test_Http_Server {

    private $process;
    private string $coverage_dir;
    public string $url;

    public function __construct(string $router) {
        $port = self::free_port();
        $this->url = 'http://127.0.0.1:' . $port . '/';
        $this->coverage_dir = sys_get_temp_dir() . '/avpvh-http-coverage-' . bin2hex(random_bytes(6));
        mkdir($this->coverage_dir, 0700);
        $ini = [];
        if (extension_loaded('pcov') && self::phpunit_coverage_file() !== null) {
            $ini = ['-d', 'pcov.enabled=1', '-d', 'pcov.directory=' . dirname(__DIR__, 2)];
        }
        $command = array_merge([PHP_BINARY], $ini, ['-S', '127.0.0.1:' . $port, $router]);
        $this->process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null,
            ['AVPVH_TEST_HTTP_COVERAGE_DIR' => $ini ? $this->coverage_dir : ''] + getenv());
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket) {
                fclose($socket);
                break;
            }
            usleep(50000);
        }
        // Registered after PHPUnit's own shutdown function, which writes
        // job.coverage, so the server's lines are added to a written file.
        register_shutdown_function(function (): void {
            $this->stop();
            $this->merge_coverage();
        });
    }

    /**
     * POSTs $fields and $files ([field => [filename, content]]) as
     * multipart/form-data; returns the response body.
     */
    public function post(array $fields, array $files = []): string {
        $boundary = '----avpvh' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $name => $value) {
            foreach ((array) $value as $one) {
                $field = is_array($value) ? $name . '[]' : $name;
                $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$field\"\r\n\r\n$one\r\n";
            }
        }
        foreach ($files as $name => [$filename, $content]) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"; filename=\"$filename\"\r\n"
                . "Content-Type: application/octet-stream\r\n\r\n$content\r\n";
        }
        $body .= "--$boundary--\r\n";
        $context = stream_context_create(['http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: multipart/form-data; boundary=$boundary\r\n",
            'content'       => $body,
            'ignore_errors' => true,
            'timeout'       => 10,
        ]]);
        return (string) file_get_contents($this->url, false, $context);
    }

    public function stop(): void {
        if (!is_resource($this->process)) {
            return;
        }
        proc_terminate($this->process);
        proc_close($this->process);
    }

    /**
     * PHPUnit's .phpt template writes this job's coverage to job.coverage
     * next to the job file, in a shutdown function that runs before ours.
     * Add the server's lines to it.
     */
    private function merge_coverage(): void {
        $file = self::phpunit_coverage_file();
        $server = glob($this->coverage_dir . '/*.json') ?: [];
        if ($file !== null && $server !== [] && class_exists(\SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData::class)) {
            $raw = @unserialize((string) @file_get_contents($file), ['allowed_classes' => [\SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData::class]]);
            if ($raw instanceof \SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData) {
                $lines = $raw->lineCoverage();
                foreach ($server as $json) {
                    foreach ((array) json_decode((string) file_get_contents($json), true) as $path => $hits) {
                        foreach ((array) $hits as $line => $hit) {
                            // 1 executed, -1 not executed, -2 not executable.
                            $lines[$path][$line] = max($lines[$path][$line] ?? -2, (int) $hit);
                        }
                    }
                }
                file_put_contents($file, serialize(\SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData::fromLineCoverage($lines)));
            }
        }
        array_map('unlink', glob($this->coverage_dir . '/*') ?: []);
        @rmdir($this->coverage_dir);
    }

    /** job.coverage of the running .phpt job, or null outside PHPUnit. */
    private static function phpunit_coverage_file(): ?string {
        foreach ($GLOBALS['__PHPUNIT_ISOLATION_EXCLUDE_LIST'] ?? [] as $job) {
            if (str_ends_with((string) $job, 'job.php')) {
                return dirname((string) $job) . '/job.coverage';
            }
        }
        return null;
    }

    private static function free_port(): int {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        return $port;
    }
}

/** For the router: measure this request's coverage when the test asks for it. */
function test_http_server_coverage(): void {
    $dir = (string) getenv('AVPVH_TEST_HTTP_COVERAGE_DIR');
    if ($dir === '' || !function_exists('pcov\start')) {
        return;
    }
    \pcov\start();
    register_shutdown_function(static function () use ($dir): void {
        \pcov\stop();
        $data = \pcov\collect(\pcov\inclusive, \pcov\waiting());
        file_put_contents($dir . '/' . bin2hex(random_bytes(6)) . '.json', json_encode($data));
    });
}
