<?php
// SPDX-License-Identifier: GPL-3.0-only
/**
 * Minimal standalone KopiBox server written in plain PHP.
 *
 * It does NOT use kopibox-common or any Java code: every packet, field, and
 * file format is implemented directly from the data dump produced by
 * GameDataDumper (protocol.json, blocks.json, world.json, player_data.json,
 * golden/*.bin). Treat this as a starting point for a custom server (plugins,
 * optimizations, databases, etc.).
 *
 * Usage:
 *   php src/server.php [--port 25565] [--world ./world] [--flat]
 *                  [--host-name "PHP Server"] [--gamemode SURVIVAL]
 *                  [--console] [--pid-file ./server.pid]
 *
 * Commands are run in game chat (e.g. "/help"). On Unix terminals, pass
 * --console to also accept console commands from stdin.
 *
 * Requires PHP 8.1+ on a 64-bit platform (for pack('J') / unpack('J')).
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Protocol constants (protocol.json, protocol_version = 1152)
// ---------------------------------------------------------------------------
const PROTOCOL_VERSION   = 1152;
const REJECT_DUPLICATE_NAME = 100;

const HELLO         = 1;
const WELCOME       = 2;
const PLAYER_JOIN   = 3;
const PLAYER_LEAVE  = 4;
const PLAYER_MOVE   = 5;
const CHAT          = 6;
const BLOCK_CHANGE  = 7;
const BLOCK_ACTION  = 8;
const REJECT        = 9;
const PLAYER_DATA   = 10;
const PING          = 11;
const PONG          = 12;
const DISCONNECT    = 13;

const MAX_CHAT_LENGTH     = 80;
const CONNECT_TIMEOUT_SEC = 4;
const READ_TIMEOUT_MS      = 15000;
const KEEPALIVE_MS         = 5000;

// ---------------------------------------------------------------------------
// World / block constants (world.json, blocks.json)
// ---------------------------------------------------------------------------
const TILE_SIZE       = 16;
const WORLD_WIDTH     = 200;
const WORLD_HEIGHT    = 100;
const MIN_X           = -100;
const MAX_X           = 99;
const MIN_Y           = -30;
const MAX_Y           = 69;
const BEDROCK_Y       = 24;
const FLAT_SURFACE_Y  = -1;
const DIRT_DEPTH      = 4;
const MAX_HEALTH      = 20;
const MAX_STACK_SIZE  = 64;
const HOTBAR_SIZE     = 9;
const INVENTORY_SIZE  = 27;

/** Ordinals match BlockType.values() and the byte values in WELCOME.snapshot. */
const BLOCK_TYPES = [
    'AIR', 'GRASS', 'DIRT', 'STONE', 'COAL_ORE', 'IRON_ORE', 'GOLD_ORE',
    'DIAMOND_ORE', 'GRAVEL', 'COBBLESTONE', 'BEDROCK', 'WOOD_PLANKS',
    'WOOD_LOG', 'SAND', 'LEAVES',
];

const STARTER_HOTBAR = [
    'GRASS', 'DIRT', 'STONE', 'COBBLESTONE', 'GRAVEL',
    'WOOD_PLANKS', 'WOOD_LOG', 'SAND', 'LEAVES',
];

function blockOrdinal(string $name): int {
    $index = array_search($name, BLOCK_TYPES, true);
    return $index === false ? 0 : $index;
}

function blockId(string $name): string {
    return $name === 'GRASS' ? 'kopibox:grass_block' : 'kopibox:' . strtolower($name);
}

/** Resolves ids like "kopibox:stone", "minecraft:stone", "grass_block", "STONE". */
function blockFromId(string $value): ?string {
    $normalized = strtolower(trim($value));
    if ($normalized === '') return null;
    $colon = strpos($normalized, ':');
    if ($colon !== false) {
        $namespace = substr($normalized, 0, $colon);
        if ($namespace !== 'kopibox' && $namespace !== 'minecraft') return null;
        $normalized = substr($normalized, $colon + 1);
    }
    if ($normalized === 'grass_block') $normalized = 'grass';
    foreach (BLOCK_TYPES as $type) {
        if ($type === 'AIR') continue;
        $lower = strtolower($type);
        if ($lower === $normalized || blockId($type) === 'kopibox:' . $normalized
                || $lower . '_block' === $normalized) {
            return $type;
        }
    }
    return null;
}

// ---------------------------------------------------------------------------
// Java DataInput / DataOutput primitives (big-endian, modified UTF-8)
// ---------------------------------------------------------------------------
class IncompletePacket extends RuntimeException {}

function putInt(int $value): string { return pack('N', $value); }
function putFloat(float $value): string { return pack('G', $value); } // big-endian float32
function putLong(int $value): string { return pack('J', $value); }    // big-endian int64
function putBool(bool $value): string { return $value ? "\x01" : "\x00"; }

function takeByte(string $buf, int &$pos): int {
    if ($pos + 1 > strlen($buf)) throw new IncompletePacket();
    return ord($buf[$pos++]);
}
function takeInt(string $buf, int &$pos): int {
    if ($pos + 4 > strlen($buf)) throw new IncompletePacket();
    $v = unpack('N', substr($buf, $pos, 4))[1];
    $pos += 4;
    return $v >= 0x80000000 ? $v - 0x100000000 : $v;
}
function takeFloat(string $buf, int &$pos): float {
    if ($pos + 4 > strlen($buf)) throw new IncompletePacket();
    $v = unpack('G', substr($buf, $pos, 4))[1];
    $pos += 4;
    return $v;
}
function takeLong(string $buf, int &$pos): int {
    if ($pos + 8 > strlen($buf)) throw new IncompletePacket();
    $v = unpack('J', substr($buf, $pos, 8))[1];
    $pos += 8;
    return $v;
}
function takeBool(string $buf, int &$pos): bool {
    return takeByte($buf, $pos) !== 0;
}
function takeBytes(string $buf, int &$pos, int $length): string {
    if ($length < 0 || $pos + $length > strlen($buf)) throw new IncompletePacket();
    $data = substr($buf, $pos, $length);
    $pos += $length;
    return $data;
}

/**
 * Java's writeUTF uses *modified* UTF-8: U+0000 is C0 80, supplementary code
 * points are written as two 3-byte UTF-16 surrogates, prefixed by a uint16 length.
 * Plain UTF-8 works for ASCII chat, but this keeps emoji and NUL compatible.
 */
function encodeJavaUtf(string $text): string {
    $units = utf8ToUtf16Units($text);
    $out = '';
    foreach ($units as $u) {
        if ($u === 0) {
            $out .= "\xC0\x80";
        } elseif ($u <= 0x7F) {
            $out .= chr($u);
        } elseif ($u <= 0x7FF) {
            $out .= chr(0xC0 | ($u >> 6)) . chr(0x80 | ($u & 0x3F));
        } else {
            $out .= chr(0xE0 | ($u >> 12))
                  . chr(0x80 | (($u >> 6) & 0x3F))
                  . chr(0x80 | ($u & 0x3F));
        }
    }
    if (strlen($out) > 65535) $out = substr($out, 0, 65535);
    return pack('n', strlen($out)) . $out;
}

function decodeJavaUtf(string $bytes): string {
    $len = strlen($bytes);
    $units = [];
    for ($i = 0; $i < $len;) {
        $b1 = ord($bytes[$i++]);
        if ($b1 < 0x80) {
            $units[] = $b1;
        } elseif (($b1 & 0xE0) === 0xC0 && $i < $len) {
            $b2 = ord($bytes[$i++]);
            $units[] = (($b1 & 0x1F) << 6) | ($b2 & 0x3F);
        } elseif (($b1 & 0xF0) === 0xE0 && $i + 1 < $len) {
            $b2 = ord($bytes[$i++]);
            $b3 = ord($bytes[$i++]);
            $units[] = (($b1 & 0x0F) << 12) | (($b2 & 0x3F) << 6) | ($b3 & 0x3F);
        } else {
            $units[] = 0xFFFD;
        }
    }
    $out = '';
    $count = count($units);
    for ($i = 0; $i < $count; $i++) {
        $u = $units[$i];
        if ($u >= 0xD800 && $u <= 0xDBFF && $i + 1 < $count) {
            $low = $units[$i + 1];
            if ($low >= 0xDC00 && $low <= 0xDFFF) {
                $code = 0x10000 + (($u - 0xD800) << 10) + ($low - 0xDC00);
                $i++;
                $out .= codepointToUtf8($code);
                continue;
            }
        }
        $out .= codepointToUtf8($u);
    }
    return $out;
}

function putUtf(string $text): string { return encodeJavaUtf($text); }

function takeUtf(string $buf, int &$pos): string {
    if ($pos + 2 > strlen($buf)) throw new IncompletePacket();
    $len = unpack('n', substr($buf, $pos, 2))[1];
    $pos += 2;
    return decodeJavaUtf(takeBytes($buf, $pos, $len));
}

function utf8ToUtf16Units(string $text): array {
    $units = [];
    $len = strlen($text);
    for ($i = 0; $i < $len;) {
        $b = ord($text[$i]);
        if ($b < 0x80) {
            $cp = $b; $i += 1;
        } elseif (($b & 0xE0) === 0xC0) {
            $cp = (($b & 0x1F) << 6) | (ord($text[$i + 1]) & 0x3F); $i += 2;
        } elseif (($b & 0xF0) === 0xE0) {
            $cp = (($b & 0x0F) << 12) | ((ord($text[$i + 1]) & 0x3F) << 6)
                | (ord($text[$i + 2]) & 0x3F); $i += 3;
        } elseif (($b & 0xF8) === 0xF0) {
            $cp = (($b & 0x07) << 18) | ((ord($text[$i + 1]) & 0x3F) << 12)
                | ((ord($text[$i + 2]) & 0x3F) << 6) | (ord($text[$i + 3]) & 0x3F); $i += 4;
        } else {
            $cp = 0xFFFD; $i += 1;
        }
        if ($cp <= 0xFFFF) {
            $units[] = $cp;
        } else {
            $cp -= 0x10000;
            $units[] = 0xD800 + ($cp >> 10);
            $units[] = 0xDC00 + ($cp & 0x3FF);
        }
    }
    return $units;
}

function codepointToUtf8(int $cp): string {
    if ($cp < 0x80) return chr($cp);
    if ($cp < 0x800) return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
    if ($cp < 0x10000) {
        return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F))
             . chr(0x80 | ($cp & 0x3F));
    }
    return chr(0xF0 | ($cp >> 18)) . chr(0x80 | (($cp >> 12) & 0x3F))
         . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
}

function cleanText(string $value, int $maxLength): string {
    $clean = trim($value);
    if (strlen($clean) <= $maxLength) return $clean;
    $out = '';
    $count = 0;
    for ($i = 0, $len = strlen($clean); $i < $len && $count < $maxLength;) {
        $b = ord($clean[$i]);
        $step = $b < 0x80 ? 1 : (($b & 0xE0) === 0xC0 ? 2 : (($b & 0xF0) === 0xE0 ? 3 : 4));
        $out .= substr($clean, $i, $step);
        $i += $step;
        $count++;
    }
    return $out;
}

// ---------------------------------------------------------------------------
// World generation & persistence (KBW1 format, world.json)
// ---------------------------------------------------------------------------
function surfaceY(int $tileX, bool $flat): int {
    if ($flat) return FLAT_SURFACE_Y;
    $h = sin($tileX * 0.18) * 2.2
       + sin($tileX * 0.07 + 1.3) * 2.8
       + sin($tileX * 0.33 + 0.4) * 0.8;
    return -1 - (int) floor($h + 0.5); // Java Math.round
}

function generateWorld(bool $flat): array {
    $blocks = array_fill(0, WORLD_WIDTH * WORLD_HEIGHT, 'AIR');
    for ($y = MIN_Y; $y <= MAX_Y; $y++) {
        for ($x = MIN_X; $x <= MAX_X; $x++) {
            $surface = surfaceY($x, $flat);
            if ($y > MAX_Y) $type = 'BEDROCK';
            elseif ($y < $surface) $type = 'AIR';
            elseif ($y === $surface) $type = 'GRASS';
            elseif ($y <= $surface + DIRT_DEPTH) $type = 'DIRT';
            elseif ($y < BEDROCK_Y) $type = $flat ? 'STONE' : 'STONE'; // ores omitted in this minimal example
            else $type = 'BEDROCK';
            $blocks[($y - MIN_Y) * WORLD_WIDTH + ($x - MIN_X)] = $type;
        }
    }
    return $blocks;
}

function loadWorld(string $file, bool $flat): array {
    if (!is_file($file)) {
        $world = generateWorld($flat);
        saveWorld($file, $world);
        return $world;
    }
    $data = @file_get_contents($file);
    $pos = 0;
    try {
        if (takeBytes($data, $pos, 4) !== 'KBW1') throw new RuntimeException('bad magic');
        $version = takeInt($data, $pos);
        $minX = takeInt($data, $pos);
        $minY = takeInt($data, $pos);
        $width = takeInt($data, $pos);
        $height = takeInt($data, $pos);
        $paletteCount = takeInt($data, $pos);
        $palette = [];
        for ($i = 0; $i < $paletteCount; $i++) $palette[] = takeUtf($data, $pos);
        if ($version !== 1 || $minX !== MIN_X || $minY !== MIN_Y
                || $width !== WORLD_WIDTH || $height !== WORLD_HEIGHT) {
            throw new RuntimeException('unsupported world layout');
        }
        $blocks = [];
        for ($i = 0; $i < $width * $height; $i++) {
            $ordinal = takeByte($data, $pos);
            $blocks[] = $palette[$ordinal] ?? 'AIR';
        }
        return $blocks;
    } catch (Throwable $e) {
        fwrite(STDERR, "[WARN] Could not load $file ({$e->getMessage()}); generating a new world.\n");
        $world = generateWorld($flat);
        saveWorld($file, $world);
        return $world;
    }
}

function saveWorld(string $file, array $blocks): void {
    $out = 'KBW1' . putInt(1) . putInt(MIN_X) . putInt(MIN_Y)
         . putInt(WORLD_WIDTH) . putInt(WORLD_HEIGHT) . putInt(count(BLOCK_TYPES));
    foreach (BLOCK_TYPES as $type) $out .= putUtf($type);
    foreach ($blocks as $type) $out .= chr(blockOrdinal($type));
    $tmp = $file . '.tmp';
    file_put_contents($tmp, $out);
    rename($tmp, $file);
}

function worldBlock(array $world, int $x, int $y): string {
    if ($x < MIN_X || $x > MAX_X || $y < MIN_Y || $y > MAX_Y) return 'AIR';
    return $world[($y - MIN_Y) * WORLD_WIDTH + ($x - MIN_X)];
}

function setWorldBlock(array &$world, int $x, int $y, string $type): void {
    if ($x >= MIN_X && $x <= MAX_X && $y >= MIN_Y && $y <= MAX_Y) {
        $world[($y - MIN_Y) * WORLD_WIDTH + ($x - MIN_X)] = $type;
    }
}

function worldSnapshot(array $world): string {
    $snapshot = '';
    foreach ($world as $type) $snapshot .= chr(blockOrdinal($type));
    return $snapshot;
}

// ---------------------------------------------------------------------------
// PlayerData: network format (player_data.json) and disk format (version 2)
// ---------------------------------------------------------------------------
function defaultPlayerData(string $name, float $spawnX, float $spawnY, string $gameMode): array {
    $hotbar = [];
    foreach (STARTER_HOTBAR as $type) $hotbar[] = ['item' => $type, 'count' => MAX_STACK_SIZE];
    return [
        'name' => $name, 'x' => $spawnX, 'y' => $spawnY, 'health' => MAX_HEALTH,
        'gameMode' => $gameMode, 'hotbar' => $hotbar,
        'inventory' => array_fill(0, INVENTORY_SIZE, ['item' => '', 'count' => 0]),
    ];
}

function writePlayerData(array $data): string {
    $out = putUtf($data['name']) . putFloat($data['x']) . putFloat($data['y'])
         . putInt($data['health']) . putUtf($data['gameMode']);
    $out .= putInt(count($data['hotbar']));
    foreach ($data['hotbar'] as $slot) $out .= putUtf($slot['item']) . putInt($slot['count']);
    $out .= putInt(count($data['inventory']));
    foreach ($data['inventory'] as $slot) $out .= putUtf($slot['item']) . putInt($slot['count']);
    return $out;
}

function readPlayerData(string $buf, int &$pos, string $defaultName): array {
    $name = takeUtf($buf, $pos);
    if ($name === '') $name = $defaultName;
    $x = takeFloat($buf, $pos);
    $y = takeFloat($buf, $pos);
    $health = takeInt($buf, $pos);
    $gameMode = takeUtf($buf, $pos);
    if ($gameMode !== 'SURVIVAL' && $gameMode !== 'BUILDING') $gameMode = 'SURVIVAL';
    $health = max(0, min(MAX_HEALTH, $health));
    $hotbarSize = takeInt($buf, $pos);
    if ($hotbarSize < 0 || $hotbarSize > 64) throw new RuntimeException('invalid hotbar size');
    $hotbar = [];
    for ($i = 0; $i < $hotbarSize; $i++) $hotbar[] = readSlot($buf, $pos);
    $inventorySize = takeInt($buf, $pos);
    if ($inventorySize < 0 || $inventorySize > 256) throw new RuntimeException('invalid inventory size');
    $inventory = [];
    for ($i = 0; $i < $inventorySize; $i++) $inventory[] = readSlot($buf, $pos);
    return compact('name', 'x', 'y', 'health', 'gameMode', 'hotbar', 'inventory');
}

function readSlot(string $buf, int &$pos): array {
    $item = takeUtf($buf, $pos);
    $count = max(0, min(MAX_STACK_SIZE, takeInt($buf, $pos)));
    if ($item === 'AIR') $item = '';
    if ($item === '') $count = 0;
    return ['item' => $item, 'count' => $count];
}

function writePlayerDataSync(array $data, int $revision): string {
    return writePlayerData($data) . putLong($revision);
}

function playerDataFile(string $worldDir, string $name): string {
    $safe = preg_replace('/[^A-Za-z0-9_.\-]/', '_', trim($name)) ?? '_';
    return $worldDir . DIRECTORY_SEPARATOR . 'player-data' . DIRECTORY_SEPARATOR . $safe . '.dat';
}

function loadPlayerData(string $worldDir, string $name, array $fallback): array {
    $file = playerDataFile($worldDir, $name);
    if (!is_file($file)) return $fallback;
    $data = @file_get_contents($file);
    if ($data === false) return $fallback;
    $pos = 0;
    try {
        if (takeInt($data, $pos) !== 2) return $fallback;
        $loaded = readPlayerData($data, $pos, $name);
        $loaded['name'] = $name;
        return $loaded;
    } catch (Throwable $e) {
        fwrite(STDERR, "[WARN] Could not read $file: {$e->getMessage()}\n");
        return $fallback;
    }
}

function savePlayerData(string $worldDir, array $data): void {
    $file = playerDataFile($worldDir, $data['name']);
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    file_put_contents($file . '.tmp', putInt(2) . writePlayerData($data));
    rename($file . '.tmp', $file);
}

function withAddedItem(array $data, string $type, int $count): array {
    if (blockFromId($type) === null || $type === 'AIR' || $count <= 0) return $data;
    foreach (['hotbar', 'inventory'] as $key) {
        for ($i = 0; $i < count($data[$key]) && $count > 0; $i++) {
            if ($data[$key][$i]['item'] === $type && $data[$key][$i]['count'] < MAX_STACK_SIZE) {
                $add = min($count, MAX_STACK_SIZE - $data[$key][$i]['count']);
                $data[$key][$i]['count'] += $add;
                $count -= $add;
            }
        }
        for ($i = 0; $i < count($data[$key]) && $count > 0; $i++) {
            if ($data[$key][$i]['count'] === 0) {
                $add = min($count, MAX_STACK_SIZE);
                $data[$key][$i] = ['item' => $type, 'count' => $add];
                $count -= $add;
            }
        }
    }
    return $data;
}

function withClearedInventory(array $data): array {
    foreach (['hotbar', 'inventory'] as $key) {
        $data[$key] = array_fill(0, count($data[$key]), ['item' => '', 'count' => 0]);
    }
    return $data;
}

// ---------------------------------------------------------------------------
// Server state & networking
// ---------------------------------------------------------------------------
function args(array $argv): array {
    $runningPhar = Phar::running(false);
    $defaultWorld = ($runningPhar !== ''
        ? dirname($runningPhar) . DIRECTORY_SEPARATOR . 'world'
        : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'world');
    $options = [
        'port' => 25565, 'world' => $defaultWorld,
        'flat' => false, 'console' => false, 'pid-file' => '',
        'host-name' => 'PHP Server', 'gamemode' => 'SURVIVAL',
    ];
    for ($i = 1; $i < count($argv); $i++) {
        $flag = $argv[$i];
        if ($flag === '--flat') { $options['flat'] = true; continue; }
        if ($flag === '--console') { $options['console'] = true; continue; }
        if (str_starts_with($flag, '--') && isset($options[substr($flag, 2)])) {
            $key = substr($flag, 2);
            $options[$key] = $i + 1 < count($argv) ? $argv[++$i] : $options[$key];
        }
    }
    $options['port'] = (int) $options['port'];
    $options['gamemode'] = strtoupper((string) $options['gamemode']) === 'BUILDING'
        ? 'BUILDING' : 'SURVIVAL';
    return $options;
}

function logLine(string $message): void {
    echo '[' . date('H:i:s') . '] ' . $message . "\n";
}

function sendPacket(array &$client, int $packet, string $payload): void {
    if ($client['closed']) return;
    $client['outbuf'] .= chr($packet) . $payload;
}

function broadcast(array &$clients, int $packet, string $payload, ?int $excludeId = null): void {
    foreach ($clients as $id => &$client) {
        if ($id !== $excludeId) sendPacket($client, $packet, $payload);
    }
    unset($client);
}

function sendSystem(array &$clients, ?int $targetId, string $message): void {
    $payload = putUtf('System') . putUtf(cleanText($message, MAX_CHAT_LENGTH));
    if ($targetId === null) broadcast($clients, CHAT, $payload);
    else sendPacket($clients[$targetId], CHAT, $payload);
}

function writePlayerState(int $id, string $name, float $x, float $y, bool $facing, bool $walking): string {
    return putInt($id) . putUtf($name) . putFloat($x) . putFloat($y)
         . putBool($facing) . putBool($walking);
}

function playerStateFromClient(array $client): string {
    return writePlayerState($client['id'], $client['name'],
        $client['data']['x'], $client['data']['y'], false, false);
}

function clientByName(array $clients, string $name): ?int {
    foreach ($clients as $id => $client) {
        if (strcasecmp($client['name'], $name) === 0) return $id;
    }
    return null;
}

/** Applies an authoritative update to an online or saved offline player. */
function applyToPlayer(array &$clients, array $state, ?string $targetName,
                       callable $updater, ?int $senderId): bool {
    if (($targetName === null || trim($targetName) === '') && $senderId === null) {
        reply($clients, null, 'Specify a target player for this command.');
        return false;
    }
    $name = ($targetName === null || trim($targetName) === '')
        ? $clients[$senderId]['name']
        : trim($targetName);

    $targetId = clientByName($clients, $name);
    if ($targetId !== null) {
        $data = $updater($clients[$targetId]['data']);
        $data['name'] = $clients[$targetId]['name'];
        $clients[$targetId]['data'] = $data;
        $revision = ++$clients[$targetId]['revision'];
        savePlayerData($state['worldDir'], $data);
        // Server->client PLAYER_DATA has a trailing long revision; the client
        // echoes it back on uploads so stale uploads cannot undo command results.
        sendPacket($clients[$targetId], PLAYER_DATA, writePlayerDataSync($data, $revision));
        return true;
    }

    $file = playerDataFile($state['worldDir'], $name);
    if (is_file($file)) {
        $data = loadPlayerData($state['worldDir'], $name, defaultPlayerData(
            $name, $state['spawnX'], $state['spawnY'], $state['gameMode']));
        $data = $updater($data);
        savePlayerData($state['worldDir'], $data);
        if ($senderId !== null) {
            sendSystem($clients, $senderId,
                "$name is offline; changes will apply next time they join.");
        }
        return true;
    }
    if ($senderId !== null) sendSystem($clients, $senderId, "Unknown player: $name");
    else logLine("[Console] Unknown player: $name");
    return false;
}

function reply(array &$clients, ?int $senderId, string $message): void {
    if ($senderId === null) logLine('[Console] ' . $message);
    else sendSystem($clients, $senderId, $message);
}

// ---------------------------------------------------------------------------
// Commands (the place to add plugins / custom behavior)
// ---------------------------------------------------------------------------
function commandPermission(array $state, string $name): int {
    return $state['ops'][strtolower($name)] ?? ($name === $state['hostName'] ? 4 : 0);
}

function requirePermission(array &$clients, array $state, ?int $senderId, int $level): bool {
    $name = $senderId === null ? $state['hostName'] : $clients[$senderId]['name'];
    if (commandPermission($state, $name) >= $level) return true;
    reply($clients, $senderId, "You do not have permission (requires level $level).");
    return false;
}

function executeCommand(array &$clients, array &$state, string $raw, ?int $senderId): void {
    $trimmed = ltrim(trim($raw), '/');
    if ($trimmed === '') return;
    $parts = preg_split('/\s+/', $trimmed) ?: [];
    $command = strtolower(array_shift($parts));
    logLine('[' . ($senderId === null ? 'Console' : $clients[$senderId]['name']) . "] /$trimmed");

    switch ($command) {
        case 'help':
            reply($clients, $senderId, 'Commands: /help, /say, /gamemode, /give, /tp, /clearinventory, /op, /deop, /stop');
            reply($clients, $senderId, 'Usage: /gamemode <survival|building> [player], /give <block_id> [count] [player], /tp <x> <y> [player], /clearinventory [player]');
            return;

        case 'say':
            if (!requirePermission($clients, $state, $senderId, 2)) return;
            sendSystem($clients, null, implode(' ', $parts));
            return;

        case 'gamemode':
            if (!requirePermission($clients, $state, $senderId, 2)) return;
            if (count($parts) < 1 || count($parts) > 2) {
                reply($clients, $senderId, 'Usage: /gamemode <survival|s|building|b> [player]');
                return;
            }
            $mode = strtolower($parts[0]);
            if ($mode === 's' || $mode === 'survival') $mode = 'SURVIVAL';
            elseif ($mode === 'b' || $mode === 'building') $mode = 'BUILDING';
            else { reply($clients, $senderId, 'Unknown game mode: ' . $parts[0]); return; }
            $target = $parts[1] ?? null;
            if ($target === null && $senderId === null) {
                reply($clients, null, 'Usage: /gamemode <survival|s|building|b> [player]');
                return;
            }
            applyToPlayer($clients, $state, $target, function (array $data) use ($mode): array {
                $data['gameMode'] = $mode;
                if ($mode === 'BUILDING') $data['health'] = MAX_HEALTH;
                return $data;
            }, $senderId);
            reply($clients, $senderId, 'Set game mode to ' . strtolower($mode) . ($target ? " for $target" : '') . '.');
            return;

        case 'give':
            if (!requirePermission($clients, $state, $senderId, 2)) return;
            if (count($parts) < 1 || count($parts) > 3) {
                reply($clients, $senderId, 'Usage: /give <block_id> [count] [player]');
                return;
            }
            $type = blockFromId($parts[0]);
            if ($type === null) { reply($clients, $senderId, 'Unknown block id: ' . $parts[0]); return; }
            $count = 64;
            $target = null;
            if (count($parts) >= 2) {
                if (ctype_digit($parts[1])) $count = (int) $parts[1];
                else $target = $parts[1];
            }
            if (count($parts) === 3) {
                if ($target !== null) { reply($clients, $senderId, 'Usage: /give <block_id> [count] [player]'); return; }
                $target = $parts[2];
            }
            if ($count <= 0) { reply($clients, $senderId, 'Count must be greater than 0.'); return; }
            $count = min($count, 999);
            applyToPlayer($clients, $state, $target,
                fn(array $data): array => withAddedItem($data, $type, $count), $senderId);
            reply($clients, $senderId, "Gave $count {$type}.");
            return;

        case 'tp':
            if (!requirePermission($clients, $state, $senderId, 2)) return;
            if (count($parts) < 2 || count($parts) > 3
                    || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
                reply($clients, $senderId, 'Usage: /tp <x> <y> [player]');
                return;
            }
            $x = (float) $parts[0];
            $y = (float) $parts[1];
            $target = $parts[2] ?? null;
            if ($target === null && $senderId === null) {
                reply($clients, null, 'Usage: /tp <x> <y> [player]');
                return;
            }
            applyToPlayer($clients, $state, $target, function (array $data) use ($x, $y): array {
                $data['x'] = $x;
                $data['y'] = $y;
                return $data;
            }, $senderId);
            reply($clients, $senderId, "Teleported to $x, $y.");
            return;

        case 'clearinventory':
        case 'clear':
            if (!requirePermission($clients, $state, $senderId, 2)) return;
            if (count($parts) > 1) { reply($clients, $senderId, 'Usage: /clearinventory [player]'); return; }
            applyToPlayer($clients, $state, $parts[0] ?? null,
                'withClearedInventory', $senderId);
            reply($clients, $senderId, 'Cleared inventory and hotbar.');
            return;

        case 'op':
            if (!requirePermission($clients, $state, $senderId, 3)) return;
            if (count($parts) < 1) { reply($clients, $senderId, 'Usage: /op <player> [level]'); return; }
            $level = isset($parts[1]) ? max(1, min(4, (int) $parts[1])) : 4;
            $state['ops'][strtolower($parts[0])] = $level;
            saveOps($state['worldDir'], $state['ops']);
            reply($clients, $senderId, "Set {$parts[0]}'s permission level to $level.");
            return;

        case 'deop':
            if (!requirePermission($clients, $state, $senderId, 3)) return;
            if (count($parts) !== 1) { reply($clients, $senderId, 'Usage: /deop <player>'); return; }
            unset($state['ops'][strtolower($parts[0])]);
            saveOps($state['worldDir'], $state['ops']);
            reply($clients, $senderId, "Removed {$parts[0]}'s operator status.");
            return;

        case 'stop':
            if (!requirePermission($clients, $state, $senderId, 4)) return;
            $state['stopping'] = true;
            sendSystem($clients, null, 'Server stopped.');
            return;

        default:
            reply($clients, $senderId, "Unknown command: /$command");
    }
}

function opsFile(string $worldDir): string {
    return $worldDir . DIRECTORY_SEPARATOR . 'ops.json';
}

function loadOps(string $worldDir): array {
    $file = opsFile($worldDir);
    if (!is_file($file)) return [];
    $decoded = json_decode((string) file_get_contents($file), true);
    return is_array($decoded) ? $decoded : [];
}

function saveOps(string $worldDir, array $ops): void {
    file_put_contents(opsFile($worldDir), json_encode($ops, JSON_PRETTY_PRINT));
}

// ---------------------------------------------------------------------------
// Handshake & packet dispatch
// ---------------------------------------------------------------------------
function rejectHandshake($socket, int $reasonCode, string $message): void {
    fwrite($socket, chr(REJECT) . putByteCode($reasonCode) . putInt(PROTOCOL_VERSION) . putUtf($message));
}

function putByteCode(int $value): string { return chr($value); }

function acceptClient($socket, array &$clients, array &$state): ?int {
    stream_set_blocking($socket, true);
    stream_set_timeout($socket, CONNECT_TIMEOUT_SEC);
    $hello = '';
    while (true) {
        try {
            $pos = 0;
            $id = takeByte($hello, $pos);
            if ($id !== HELLO) {
                logLine("[debug] Rejected handshake packet id $id.");
                return null;
            }
            $version = takeInt($hello, $pos);
            $name = cleanText(takeUtf($hello, $pos), 20);
            $rest = substr($hello, $pos); // any pipelined bytes belong to this client
            break;
        } catch (IncompletePacket $e) {
            $chunk = fread($socket, 256);
            if ($chunk === false || $chunk === '') {
                fclose($socket);
                return null;
            }
            $hello .= $chunk;
        }
    }
    if ($name === '') $name = 'Player';

    if ($version !== PROTOCOL_VERSION) {
        $code = $version < PROTOCOL_VERSION ? 1 : 2; // OUTDATED_CLIENT / OUTDATED_SERVER
        $message = $code === 1
            ? "Outdated client! Please use " . PROTOCOL_VERSION
            : "Outdated server! I'm still on " . PROTOCOL_VERSION;
        rejectHandshake($socket, $code, $message);
        fclose($socket);
        logLine("Rejected $name (protocol $version).");
        return null;
    }
    if (clientByName($clients, $name) !== null) {
        rejectHandshake($socket, REJECT_DUPLICATE_NAME,
            "A player with the name $name is already connected.");
        fclose($socket);
        logLine("Rejected duplicate name $name.");
        return null;
    }

    $id = ++$state['nextId'];
    $data = loadPlayerData($state['worldDir'], $name, defaultPlayerData(
        $name, $state['spawnX'], $state['spawnY'], $state['gameMode']));
    $data['name'] = $name;
    $client = [
        'socket' => $socket, 'id' => $id, 'name' => $name, 'data' => $data,
        'revision' => 0, 'inbuf' => $rest, 'outbuf' => '',
        'lastPong' => microtime(true), 'closed' => false,
    ];

    $welcome = putInt($id) . putFloat($state['spawnX']) . putFloat($state['spawnY'])
             . putInt(strlen($state['snapshot'])) . $state['snapshot']
             . putUtf($state['hostName']) . putUtf($state['gameMode'])
             . writePlayerData($data);
    sendPacket($client, WELCOME, $welcome);
    foreach ($clients as $existing) {
        sendPacket($client, PLAYER_JOIN, playerStateFromClient($existing));
    }

    $clients[$id] = $client;
    stream_set_blocking($socket, false);
    broadcast($clients, PLAYER_JOIN, playerStateFromClient($clients[$id]), $id);
    sendSystem($clients, null, "$name joined the LAN world.");
    flushClient($clients[$id]);
    logLine("$name joined (id $id).");
    return $id;
}

function flushClient(array &$client): void {
    if ($client['closed'] || $client['outbuf'] === '') return;
    $written = @fwrite($client['socket'], $client['outbuf']);
    if ($written === false) {
        $client['closed'] = true;
        return;
    }
    $client['outbuf'] = substr($client['outbuf'], $written);
}

function handlePacket(int $id, int $packet, string $buf, int &$pos,
                      array &$clients, array &$state): void {
    $client = &$clients[$id];
    switch ($packet) {
        case PLAYER_MOVE: {
            // Ignore the claimed id/name; re-stamp with the server-assigned identity.
            takeInt($buf, $pos);
            takeUtf($buf, $pos);
            $x = takeFloat($buf, $pos);
            $y = takeFloat($buf, $pos);
            $facing = takeBool($buf, $pos);
            $walking = takeBool($buf, $pos);
            $client['data']['x'] = $x;
            $client['data']['y'] = $y;
            $statePayload = writePlayerState($id, $client['name'], $x, $y, $facing, $walking);
            broadcast($clients, PLAYER_MOVE, $statePayload, $id);
            return;
        }
        case PLAYER_DATA: {
            $incoming = readPlayerData($buf, $pos, $client['name']);
            $ack = takeLong($buf, $pos);
            if ($ack < $client['revision']) {
                logLine("Ignored stale player data from {$client['name']} (ack $ack < {$client['revision']}).");
                return;
            }
            $incoming['name'] = $client['name'];
            $client['data'] = $incoming;
            savePlayerData($state['worldDir'], $incoming);
            return;
        }
        case CHAT: {
            $message = cleanText(takeUtf($buf, $pos), MAX_CHAT_LENGTH);
            if ($message === '') return;
            if (str_starts_with($message, '/')) {
                executeCommand($clients, $state, $message, $id);
            } else {
                broadcast($clients, CHAT, putUtf($client['name']) . putUtf($message));
            }
            return;
        }
        case BLOCK_ACTION: {
            $x = takeInt($buf, $pos);
            $y = takeInt($buf, $pos);
            $place = takeBool($buf, $pos);
            $type = blockFromId(takeUtf($buf, $pos));
            if ($type === null || $type === 'AIR') return;
            $current = worldBlock($state['world'], $x, $y);
            $changed = false;
            if ($place && $type !== 'BEDROCK' && $current === 'AIR') {
                setWorldBlock($state['world'], $x, $y, $type);
                $changed = true;
            } elseif (!$place && $current !== 'AIR' && $current !== 'BEDROCK') {
                setWorldBlock($state['world'], $x, $y, 'AIR');
                $changed = true;
            }
            if ($changed) {
                saveWorld($state['worldFile'], $state['world']);
                broadcast($clients, BLOCK_CHANGE,
                    putInt($x) . putInt($y) . putInt(blockOrdinal($place ? $type : 'AIR')));
            }
            return;
        }
        case PING:
            sendPacket($client, PONG, '');
            return;
        case PONG:
            $client['lastPong'] = microtime(true);
            return;
        case DISCONNECT:
            takeUtf($buf, $pos);
            $client['closed'] = true;
            logLine("{$client['name']} disconnected.");
            return;
        default:
            throw new RuntimeException('Unknown packet ' . $packet);
    }
}

function closeClient(int $id, array &$clients, array &$state): void {
    $client = $clients[$id];
    savePlayerData($state['worldDir'], $client['data']);
    if (is_resource($client['socket'])) fclose($client['socket']);
    unset($clients[$id]);
    broadcast($clients, PLAYER_LEAVE, putInt($id));
    sendSystem($clients, null, $client['name'] . ' left the LAN world.');
    logLine("{$client['name']} left.");
}

// ---------------------------------------------------------------------------
// Main event loop
// ---------------------------------------------------------------------------
function main(array $argv): void {
    $options = args($argv);
        $worldDir = rtrim($options['world'], '/\\');
        if (!is_dir($worldDir)) mkdir($worldDir, 0777, true);
        $server = stream_socket_server('tcp://0.0.0.0:' . $options['port'], $errno, $errstr);
        if ($server === false) {
            fwrite(STDERR, "Could not bind port {$options['port']}: $errstr\n");
            exit(1);
        }
        stream_set_blocking($server, false);

        $spawnX = 0.0;
        $spawnY = surfaceY(0, (bool) $options['flat']) * TILE_SIZE - TILE_SIZE;
        $state = [
            'worldDir' => $worldDir,
            'worldFile' => $worldDir . DIRECTORY_SEPARATOR . 'world.dat',
            'world' => loadWorld($worldDir . DIRECTORY_SEPARATOR . 'world.dat', (bool) $options['flat']),
            'spawnX' => $spawnX,
            'spawnY' => $spawnY,
            'hostName' => (string) $options['host-name'],
            'gameMode' => (string) $options['gamemode'],
            'ops' => loadOps($worldDir),
            'nextId' => 0,
            'stopping' => false,
        ];
        $state['snapshot'] = worldSnapshot($state['world']);
        $clients = [];
        $lastKeepalive = microtime(true);
        $consoleBuf = '';
        stream_set_blocking(STDIN, false);

        if ($options['pid-file'] !== '') {
            file_put_contents((string) $options['pid-file'], (string) getmypid());
        }

        logLine('KopiBox PHP reference server listening on port ' . $options['port']
            . ' (protocol ' . PROTOCOL_VERSION . '), world: ' . $worldDir);
        if ($options['console']) logLine('Type /help, /stop etc. on stdin to run console commands.');

        while (!$state['stopping']) {
            // Accept pending connections.
            while ($socket = @stream_socket_accept($server, 0)) {
                acceptClient($socket, $clients, $state);
            }

            // Wait for client traffic (and console input when enabled).
            $read = array_values(array_filter(array_map(
                fn(array $c) => $c['closed'] ? null : $c['socket'], $clients)));
            $write = array_values(array_filter(array_map(
                fn(array $c) => ($c['closed'] || $c['outbuf'] === '') ? null : $c['socket'], $clients)));
            if ($options['console']) $read[] = STDIN;
            $except = null;
            if ($read || $write) {
                @stream_select($read, $write, $except, 0, 50000);
            } else {
                usleep(50000);
            }
            if ($options['console'] && in_array(STDIN, $read, true)) {
                $chunk = @fread(STDIN, 1024);
                if ($chunk !== false && $chunk !== '') {
                    $consoleBuf .= $chunk;
                    while (($newline = strpos($consoleBuf, "\n")) !== false) {
                        $line = trim(substr($consoleBuf, 0, $newline));
                        $consoleBuf = substr($consoleBuf, $newline + 1);
                        if ($line !== '') executeCommand($clients, $state, $line, null);
                    }
                }
            }

            foreach (array_keys($clients) as $id) {
                $client = &$clients[$id];
                $chunk = @fread($client['socket'], 65536);
                if ($chunk !== false && $chunk !== '') $client['inbuf'] .= $chunk;
                elseif (!empty(stream_get_meta_data($client['socket'])['eof'])) $client['closed'] = true;

                $view = $client['inbuf'];
                $pos = 0;
                $packetStart = 0;
                try {
                    while ($pos < strlen($view) && !$client['closed'] && !$state['stopping']) {
                        $packetStart = $pos;
                        $packet = takeByte($view, $pos);
                        handlePacket($id, $packet, $view, $pos, $clients, $state);
                    }
                    $client['inbuf'] = $client['closed'] ? '' : substr($view, $pos);
                } catch (IncompletePacket $e) {
                    // Keep the whole incomplete packet (including its id) for the next read.
                    $client['inbuf'] = substr($view, $packetStart);
                } catch (Throwable $e) {
                    logLine("[ERROR] Packet from {$client['name']}: {$e->getMessage()}");
                    $client['closed'] = true;
                }
                flushClient($client);
                unset($client);

                if (isset($clients[$id]) && $clients[$id]['closed']) closeClient($id, $clients, $state);
            }

            // Keepalive & idle timeout.
            $now = microtime(true);
            if (($now - $lastKeepalive) * 1000 >= KEEPALIVE_MS) {
                $lastKeepalive = $now;
                foreach (array_keys($clients) as $id) {
                    if (($now - $clients[$id]['lastPong']) * 1000 >= READ_TIMEOUT_MS) {
                        sendSystem($clients, $id, 'Timed out');
                        $clients[$id]['closed'] = true;
                    } else {
                        sendPacket($clients[$id], PING, '');
                    }
                }
            }
        }

        saveWorld($state['worldFile'], $state['world']);
        foreach (array_keys($clients) as $id) closeClient($id, $clients, $state);
        fclose($server);
        logLine('Server stopped.');
        if ($options['pid-file'] !== '') @unlink((string) $options['pid-file']);
}

// Run only when executed directly, so tests can require this file as a library.
if (!defined('KOBOXY_REFERENCE_SERVER_PHAR')
        && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    main($argv);
}
