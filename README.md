# PHP reference server

A minimal, **standalone** KopiBox server written in plain PHP. It does not use
`kopibox-common` or any Java code — every packet, field, and save file is
implemented directly from the output of `GameDataDumper`
(`protocol.json`, `blocks.json`, `world.json`, `player_data.json`, `golden/*.bin`).

Its purpose is to show that independent server software (for example a PHP
server with plugins, a database, or custom optimizations) can join the official
client cleanly, and to serve as a template you can copy and extend.

## Requirements

- PHP 8.1+ on a 64-bit platform (uses `pack('J')` / `unpack('J')` for 64-bit revisions)
- No external PHP extensions or Composer packages

## Run

```sh
php src/server.php --port 25565 --world ./world --flat --host-name "My PHP Server"
```

### Building a PHAR

`scripts/build.php` bundles `src/server.php` and `LICENSE` into a single
executable `.phar` archive:

```sh
php -d phar.readonly=0 scripts/build.php
php dist/reference-server.phar --port 25565 --world ./world
```

Optional flags: `--output <path>` changes the archive path, and `--gzip`
compresses the bundled files. When run from a PHAR, the default world directory
is `world/` next to the archive.

Options:

| Option | Default | Description |
| --- | --- | --- |
| `--port <port>` | `25565` | TCP listen port |
| `--world <dir>` | `./world` | World/player-data directory |
| `--flat` | off | Generate a flat plain instead of rolling hills |
| `--host-name <name>` | `PHP Server` | Display name in WELCOME; this name has operator level 4 |
| `--gamemode <SURVIVAL\|BUILDING>` | `SURVIVAL` | Server default game mode |
| `--console` | off | Accept console commands from stdin (Unix terminals; avoid on Windows pipes) |
| `--pid-file <path>` | off | Write the server PID to a file (removed on clean shutdown) |

Commands are entered in game chat with a leading `/` (for example `/help`).
The host name (from `--host-name`) has permission level 4; `/op <player> [level]`
assigns levels 1–4 to others. Level 2 is required for `/say`, `/gamemode`,
`/give`, `/tp`, and `/clearinventory`; level 3 for `/op` and `/deop`; level 4 for
`/stop`. Command syntax is listed in `/help` and in the KopiBox repository docs.

## What it implements

- Handshake: `HELLO` → `WELCOME` / `REJECT` (version check and case-insensitive duplicate name check)
- `WELCOME` with world snapshot, spawn position, host name, game mode, and saved `PlayerData`
- Multiplayer state: `PLAYER_JOIN`, `PLAYER_LEAVE`, `PLAYER_MOVE`, `CHAT`, `PING`/`PONG`, `DISCONNECT`
- Authoritative `BLOCK_ACTION` → `BLOCK_CHANGE` (air-only placement, indestructible bedrock)
- Authoritative `PlayerData` uploads and command updates with revision checking (`PLAYER_DATA`)
- Commands: `/help`, `/say`, `/gamemode`, `/give`, `/tp`, `/clearinventory`, `/op`, `/deop`, `/stop`
- Save formats: `world.dat` (`KBW1` palette + row-major block bytes) and
  `player-data/<Name>.dat` (version 2), plus `ops.json` for permission levels

## Java interoperability notes for other languages

These are the details most likely to trip up an independent implementation:

- All integers are **big-endian** (`DataInput`/`DataOutput`), booleans are one byte,
  floats are big-endian IEEE-754 (`pack('G')`), and `PLAYER_DATA` revisions are 64-bit.
- Strings use Java's **modified UTF-8** with a 2-byte unsigned length prefix
  (`writeUTF`): U+0000 is `C0 80` and supplementary characters are encoded as
  two 3-byte UTF-16 surrogates. `encodeJavaUtf` / `decodeJavaUtf` in `src/server.php`
  show the full encoding.
- `WELCOME.snapshot` is a **raw length-prefixed byte array** (200 × 100 = 20,000
  bytes), row-major by `y` then `x` from `(-100, -30)` to `(99, 69)`, where each
  byte is a `BlockType` ordinal (see `blocks.json`). It is *not* `writeUTF`.
- `PLAYER_DATA` is bidirectional: client→server sends `PlayerData` + the last
  server revision acknowledged; server→client sends `PlayerData` + an incremented
  revision. A simple server can always write `0` and accept all uploads; increment
  the revision when applying command results to prevent stale uploads from
  overwriting them.
- `PLAYER_MOVE` and `BLOCK_ACTION` are requests; the server re-stamps player
  identity and broadcasts the authoritative result.

To extend this server, add a `case` to `executeCommand()` (or add a plugin/hook
there) and keep `protocol.json` / `GameDataDumper` in the KopiBox repository in
sync if you add packets.

## Testing

```sh
php -l src/server.php
php -l scripts/build.php
php tests/smoke.php
```

`tests/smoke.php` is a pure-PHP protocol smoke test: it launches the given server
file (`src/server.php` by default, or a built PHAR) on an ephemeral port and
checks `HELLO` → `WELCOME`, flat spawn/snapshot/hotbar fields,
`BLOCK_ACTION` → `BLOCK_CHANGE`, and version-mismatch `REJECT`. It needs
no Java runtime or Composer packages. GitHub Actions runs lint, the PHAR build,
and smoke tests on every push and pull request (`.github/workflows/ci.yml`).
