<?php

namespace Tests\Support\Webhooks;

use RuntimeException;

/**
 * A throwaway webhook receiver for tests that must drive real curl: PHP's
 * built-in server in a child process, bound to 127.0.0.1 on a port the system
 * picks. Http::fake() only ever sees the options the sender asked for; what
 * curl does with them (which address it connects to, how much of an answer it
 * reads) can only be seen from the other end of a real connection.
 *
 * It logs every request it receives, then answers by path:
 *   /ok        204
 *   /redirect  302 to /followed on the same listener
 *   /big       200 with a 30 MB body, logging how much of it was written
 *              before the client went away
 * Nothing leaves the machine. start() returns null where a child process
 * can't be started, so the caller can skip.
 */
final class LoopbackReceiver
{
    /** @var resource */
    private $process;

    private function __construct($process, public readonly int $port, private readonly string $directory)
    {
        $this->process = $process;
    }

    public static function start(): ?self
    {
        if (! function_exists('proc_open') || ! function_exists('stream_socket_server')) {
            return null;
        }

        $probe = @stream_socket_server('tcp://127.0.0.1:0');

        if ($probe === false) {
            return null;
        }

        $port = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $directory = sys_get_temp_dir().'/lineledger-webhook-receiver-'.bin2hex(random_bytes(6));

        if (! @mkdir($directory) && ! is_dir($directory)) {
            return null;
        }

        file_put_contents($directory.'/router.php', self::ROUTER);

        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $directory.'/router.php'],
            [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes,
            $directory,
        );

        if (! is_resource($process)) {
            return null;
        }

        $receiver = new self($process, $port, $directory);

        for ($i = 0; $i < 100; $i++) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);

            if ($connection !== false) {
                fclose($connection);

                return $receiver;
            }

            usleep(50_000);
        }

        $receiver->stop();

        return null;
    }

    /**
     * Every request received so far, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function hits(): array
    {
        return $this->lines('hits.jsonl');
    }

    /**
     * How many bytes of the /big answer were written before the client left.
     */
    public function bytesWritten(): ?int
    {
        // The server notices the client has gone a moment after it has.
        for ($i = 0; $i < 100; $i++) {
            $written = $this->lines('written.jsonl');

            if ($written !== []) {
                return (int) $written[0]['bytes'];
            }

            usleep(50_000);
        }

        return null;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        foreach (glob($this->directory.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(string $file): array
    {
        $path = $this->directory.'/'.$file;

        if (! is_file($path)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (string $line): ?array => json_decode($line, true),
            file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: throw new RuntimeException("Unreadable: {$path}"),
        )));
    }

    private const string ROUTER = <<<'PHP_ROUTER'
        <?php
        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

        file_put_contents(__DIR__.'/hits.jsonl', json_encode([
            'method' => $_SERVER['REQUEST_METHOD'],
            'path' => $path,
            'host' => $_SERVER['HTTP_HOST'] ?? null,
            'remote' => $_SERVER['REMOTE_ADDR'] ?? null,
            'event' => $_SERVER['HTTP_LINELEDGER_EVENT'] ?? null,
            'delivery' => $_SERVER['HTTP_LINELEDGER_DELIVERY'] ?? null,
            'signature' => $_SERVER['HTTP_LINELEDGER_SIGNATURE'] ?? null,
            'accept_encoding' => $_SERVER['HTTP_ACCEPT_ENCODING'] ?? null,
            'body' => file_get_contents('php://input'),
        ])."\n", FILE_APPEND | LOCK_EX);

        if ($path === '/redirect') {
            header('Location: http://'.$_SERVER['HTTP_HOST'].'/followed', true, 302);

            return;
        }

        if ($path === '/big') {
            ignore_user_abort(true);
            header('Content-Type: application/json');
            $chunk = str_repeat('x', 65536);
            $written = 0;

            for ($i = 0; $i < 480 && ! connection_aborted(); $i++) {
                echo $chunk;
                flush();
                $written += strlen($chunk);
            }

            file_put_contents(__DIR__.'/written.jsonl', json_encode(['bytes' => $written])."\n", LOCK_EX);

            return;
        }

        http_response_code(204);
        PHP_ROUTER;
}
