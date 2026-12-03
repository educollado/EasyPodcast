#!/usr/bin/env php
<?php

declare(strict_types=1);

$socket = @fsockopen('127.0.0.1', 80, $errorCode, $errorMessage, 2.0);
if ($socket === false) {
    exit(1);
}

stream_set_timeout($socket, 2);
fwrite(
    $socket,
    "GET /feed.php HTTP/1.0\r\nHost: localhost\r\nConnection: close\r\n\r\n"
);

$statusLine = fgets($socket);
fclose($socket);

$healthy = is_string($statusLine)
    && preg_match('/^HTTP\/\d(?:\.\d)? [23]\d{2}\b/', $statusLine) === 1;

exit($healthy ? 0 : 1);
