<?php
// SPDX-License-Identifier: GPL-3.0-only
/**
 * Pure-PHP smoke test: starts src/server.php and checks the wire protocol without
 * depending on the official Java client or any external PHP package.
 *
 *   php tests/smoke.php
 */

declare(strict_types=1);

$serverArg = $argv[1] ?? 'src/server.php';
$serverPath = str_starts_with($serverArg, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $serverArg) === 1
    ? $serverArg
    : dirname(__DIR__) . DIRECTORY_SEPARATOR . $serverArg;
if (!is_file($serverPath)) {
    fwrite(STDERR, "Server file not found: $serverPath\n");
    exit(1);
}

require_once __DIR__ . '/../src/server.php';

function assertTrue(bool $ok, string $what): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: $what\n");
        exit(1);
    }
    echo "OK: $what\n";
}

/** Returns the number of bytes consumed from $buf, or throws IncompletePacket. */
function parsePacket(string $buf): int {
    $pos = 0;
    $id = takeByte($buf, $pos);
    switch ($id) {
        case WELCOME:
            takeInt($buf, $pos); takeFloat($buf, $pos); takeFloat($buf, $pos);
            $length = takeInt($buf, $pos);
            takeBytes($buf, $pos, $length);
            takeUtf($buf, $pos); takeUtf($buf, $pos);
            readPlayerData($buf, $pos, 'Alice');
            break;
        case REJECT:
            takeByte($buf, $pos); takeInt($buf, $pos); takeUtf($buf, $pos);
            break;
        case PLAYER_JOIN:
        case PLAYER_MOVE:
            takeInt($buf, $pos); takeUtf($buf, $pos); takeFloat($buf, $pos);
            takeFloat($buf, $pos); takeBool($buf, $pos); takeBool($buf, $pos);
            break;
        case PLAYER_LEAVE:
            takeInt($buf, $pos);
            break;
        case CHAT:
            takeUtf($buf, $pos); takeUtf($buf, $pos);
            break;
        case BLOCK_CHANGE:
            takeInt($buf, $pos); takeInt($buf, $pos); takeInt($buf, $pos);
            break;
        case PLAYER_DATA:
            readPlayerData($buf, $pos, 'Alice'); takeLong($buf, $pos);
            break;
        case PING:
        case PONG:
            break;
        case DISCONNECT:
            takeUtf($buf, $pos);
            break;
        default:
            throw new RuntimeException("Unknown packet id $id");
    }
    return $pos;
}

/** Buffered socket reader so large packets (WELCOME) don't need 1-byte reads. */
final class Peer {
    public string $buf = '';
    public function __construct(public $socket) {
        stream_set_timeout($socket, 3);
    }
    public function fill(int $atLeast): void {
        while (strlen($this->buf) < $atLeast) {
            $chunk = @fread($this->socket, max(4096, $atLeast - strlen($this->buf)));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                throw new RuntimeException('socket closed/timeout after '
                    . strlen($this->buf) . ' buffered bytes, timed_out='
                    . ($meta['timed_out'] ? 'yes' : 'no'));
            }
            $this->buf .= $chunk;
        }
    }
    /** @return array{0: int, 1: string} packet id and payload */
    public function readPacket(): array {
        $this->fill(1);
        while (true) {
            try {
                $length = parsePacket($this->buf);
                $raw = substr($this->buf, 0, $length);
                $this->buf = substr($this->buf, $length);
                return [ord($raw[0]), substr($raw, 1)];
            } catch (IncompletePacket $e) {
                // One more byte is enough to retry parsing; read in 4 KB chunks.
                $this->fill(strlen($this->buf) + 1);
            }
        }
    }
}

function quoteArg(string $value): string {
    if (PHP_OS_FAMILY === 'Windows') {
        return '"' . str_replace('"', '\\"', $value) . '"';
    }
    return escapeshellarg($value);
}

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
assertTrue($probe !== false, 'ephemeral port available');
$addr = (string) stream_socket_get_name($probe, false);
$port = (int) substr($addr, (int) strrpos($addr, ':') + 1);
fclose($probe);

$worldDir = sys_get_temp_dir() . '/kopibox-php-smoke-' . getmypid();
$pidFile = $worldDir . '/server.pid';
$command = quoteArg(PHP_BINARY) . ' ' . quoteArg($serverPath)
    . ' --port ' . $port . ' --world ' . quoteArg($worldDir)
    . ' --flat --host-name SmokeHost --pid-file ' . quoteArg($pidFile);
$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
assertTrue(is_resource($process), 'server process started');
fclose($pipes[0]);

$socket = null;
for ($attempt = 0; $attempt < 100 && !is_resource($socket); $attempt++) {
    $candidate = @stream_socket_client('tcp://127.0.0.1:' . $port, $connectErrno, $connectErrstr, 0.1);
    if (is_resource($candidate)) {
        $socket = $candidate;
    } else {
        usleep(20000);
    }
}
assertTrue(is_resource($socket), 'server accepted connection');

try {
    $peer = new Peer($socket);
    fwrite($socket, chr(HELLO) . putInt(PROTOCOL_VERSION) . putUtf('Alice'));
    [$packetId, $buf] = $peer->readPacket();
    assertTrue($packetId === WELCOME, 'HELLO -> WELCOME');
    $pos = 0;
    $clientId = takeInt($buf, $pos);
    $spawnX = takeFloat($buf, $pos);
    $spawnY = takeFloat($buf, $pos);
    $snapshotLength = takeInt($buf, $pos);
    $snapshot = takeBytes($buf, $pos, $snapshotLength);
    $hostName = takeUtf($buf, $pos);
    $gameMode = takeUtf($buf, $pos);
    $playerData = readPlayerData($buf, $pos, 'Alice');
    assertTrue($clientId === 1, 'WELCOME client id');
    assertTrue($spawnY === -32.0, 'WELCOME flat spawn Y');
    assertTrue($snapshotLength === WORLD_WIDTH * WORLD_HEIGHT, 'WELCOME snapshot size');
    assertTrue($hostName === 'SmokeHost', 'WELCOME host name');
    assertTrue($gameMode === 'SURVIVAL', 'WELCOME game mode');
    assertTrue(count($playerData['hotbar']) === HOTBAR_SIZE, 'WELCOME hotbar size');
    assertTrue(count($playerData['inventory']) === INVENTORY_SIZE, 'WELCOME inventory size');

    fwrite($socket, chr(BLOCK_ACTION) . putInt(4) . putInt(-5)
        . putBool(true) . putUtf('kopibox:stone'));
    $change = null;
    for ($i = 0; $i < 10 && $change === null; $i++) {
        [$id, $payload] = $peer->readPacket();
        if ($id === BLOCK_CHANGE) {
            $p = 0;
            $change = [takeInt($payload, $p), takeInt($payload, $p), takeInt($payload, $p)];
        }
    }
    assertTrue($change === [4, -5, blockOrdinal('STONE')], 'BLOCK_ACTION -> authoritative BLOCK_CHANGE');
    fclose($socket);
    $socket = null;

    $old = @stream_socket_client('tcp://127.0.0.1:' . $port, $e1, $e2, 1.0);
    assertTrue(is_resource($old), 'second connection for version check');
    $oldPeer = new Peer($old);
    fwrite($old, chr(HELLO) . putInt(PROTOCOL_VERSION - 1) . putUtf('OldClient'));
    [$rejectId, $rejectBody] = $oldPeer->readPacket();
    assertTrue($rejectId === REJECT, 'outdated client -> REJECT');
    $p = 0;
    assertTrue(takeByte($rejectBody, $p) === 1, 'REJECT reason OUTDATED_CLIENT');
    assertTrue(takeInt($rejectBody, $p) === PROTOCOL_VERSION, 'REJECT server version');
    assertTrue(takeUtf($rejectBody, $p) !== '', 'REJECT message present');
    fclose($old);

    echo "ALL PHP SMOKE CHECKS PASSED\n";
} catch (Throwable $e) {
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    fwrite(STDERR, 'STDOUT: ' . (string) @fread($pipes[1], 4096)
        . "\nSTDERR: " . (string) @fread($pipes[2], 4096) . "\n");
    throw $e;
} finally {
    if (is_resource($socket)) fclose($socket);
    $childPid = is_file($pidFile) ? (int) trim((string) file_get_contents($pidFile)) : 0;
    proc_terminate($process);
    if ($childPid > 0) {
        // proc_open wraps commands in cmd.exe on Windows, so also kill the child.
        if (PHP_OS_FAMILY === 'Windows') {
            @proc_close(@proc_open('taskkill /F /PID ' . $childPid,
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $killPipes));
            foreach ($killPipes as $pipe) {
                if (is_resource($pipe)) fclose($pipe);
            }
        } elseif (function_exists('posix_kill')) {
            @posix_kill($childPid, 15);
        }
    }
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) fclose($pipe);
    }
    proc_close($process);
    @unlink($pidFile);
    foreach (glob($worldDir . DIRECTORY_SEPARATOR . 'player-data' . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        @unlink($file);
    }
    foreach (glob($worldDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($worldDir . DIRECTORY_SEPARATOR . 'player-data');
    @rmdir($worldDir);
}
