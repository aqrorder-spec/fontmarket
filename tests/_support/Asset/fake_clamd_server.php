#!/usr/bin/env php
<?php

/**
 * Fake clamd server for ClamdAssetScannerTest — a standalone PHP
 * process speaking the REAL clamd INSTREAM protocol (zINSTREAM\0 +
 * length-prefixed chunks + zero terminator) so the scanner adapter is
 * exercised at the protocol level. Modes: ok | infected | garbage |
 * drop | hang. Received payload bytes are written to
 * <port>.received for byte-exactness assertions.
 *
 * This is test infrastructure (a protocol-level MOCK) — never shipped,
 * never registered in the module bindings.
 */

declare(strict_types=1);

$port = (int) ($argv[1] ?? 0);
$mode = (string) ($argv[2] ?? 'ok');

if ($port <= 0) {
    fwrite(STDERR, "usage: fake_clamd_server.php <port> <ok|infected|garbage|drop|hang>\n");
    exit(1);
}

// Self-diagnostics so CI failures explain themselves: argv, listen result.
file_put_contents(__DIR__ . '/' . $port . '.err', sprintf(
    "argv=%s listen=...\n",
    json_encode([$argv]),
));

$server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);

if ($server === false) {
    file_put_contents(__DIR__ . '/' . $port . '.err', sprintf(
        "listen failed: (%d) %s argv=%s php=%s\n",
        $errno,
        $errstr,
        json_encode($argv),
        PHP_BINARY,
    ), FILE_APPEND);
    fwrite(STDERR, "fake clamd: listen failed: $errstr\n");
    exit(1);
}

// Ready marker so tests can wait for the listener without consuming
// the single connection slot.
file_put_contents(__DIR__ . '/' . $port . '.ready', 'up');
file_put_contents(__DIR__ . '/' . $port . '.err', "ready marker written\n", FILE_APPEND);

$connection = @stream_socket_accept($server, 10);

if ($connection === false) {
    file_put_contents(__DIR__ . '/' . $port . '.err', "accept failed/timed out\n", FILE_APPEND);
    exit(1);
}

stream_set_timeout($connection, 10);

// Greeting: exactly "zINSTREAM\0" (10 bytes) — a fixed-length read, or
// fread(N>10) would swallow chunk-frame bytes when the client's writes
// coalesce on the wire.
$greeting = '';
while (strlen($greeting) < 10) {
    $part = fread($connection, 10 - strlen($greeting));

    if ($part === false || $part === '') {
        break;
    }

    $greeting .= $part;
}

// Read length-prefixed chunks until the zero-length terminator.
$received = '';

while (true) {
    $lengthBytes = '';

    while (strlen($lengthBytes) < 4) {
        $part = fread($connection, 4 - strlen($lengthBytes));

        if ($part === false || $part === '') {
            $lengthBytes = false;

            break;
        }

        $lengthBytes .= $part;
    }

    if ($lengthBytes === false || $lengthBytes === '') {
        break;
    }

    if (strlen((string) $lengthBytes) < 4) {
        break;
    }

    $length = unpack('N', (string) $lengthBytes)[1];

    if ($length === 0) {
        break; // terminator chunk
    }

    $chunk = '';

    while (strlen($chunk) < $length) {
        $part = fread($connection, $length - strlen($chunk));

        if ($part === false || $part === '') {
            break;
        }

        $chunk .= $part;
    }

    $received .= $chunk;
}

file_put_contents(__DIR__ . '/' . $port . '.received', $received);

switch ($mode) {
    case 'ok':
        fwrite($connection, "stream: OK\0");
        break;

    case 'infected':
        fwrite($connection, "stream: Eicar-Test-Signature FOUND\0");
        break;

    case 'garbage':
        fwrite($connection, "ERROR: unknown command\0");
        break;

    case 'drop':
        // close WITHOUT any verdict
        break;

    case 'hang':
        sleep(5);
        fwrite($connection, "stream: OK\0");
        break;
}

fclose($connection);
fclose($server);
