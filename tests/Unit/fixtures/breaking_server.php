<?php

declare(strict_types=1);

// A server on 127.0.0.1 for BrokenConnectionTest. Usage: php breaking_server.php <answers>
//
// It answers the first <answers> requests and keeps their connections open. Every later request it reads to
// the end, and then closes the connection without an answer. The first line of its output is the address;
// after that comes one line for each request that arrived whole.

$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");

$answers = (int) $argv[1];
$body = '{"status":"success","result":null}';
$connections = [];
$received = [];
while (true) {
    $readable = [$server, ...$connections];
    $write = $except = null;
    if (stream_select($readable, $write, $except, 60) === 0) {
        exit(0); // nobody has asked for anything in a minute: the test is gone
    }
    foreach ($readable as $socket) {
        if ($socket === $server) {
            $connection = stream_socket_accept($server);
            if ($connection !== false) {
                $connections[(int) $connection] = $connection;
                $received[(int) $connection] = '';
            }
            continue;
        }
        $id = (int) $socket;
        $more = fread($socket, 65536);
        $done = $more === false || $more === '';
        if (!$done) {
            $received[$id] .= $more;
            $end = strpos($received[$id], "\r\n\r\n");
            if ($end === false) {
                continue;
            }
            $head = substr($received[$id], 0, $end);
            $bodySoFar = strlen($received[$id]) - $end - 4;
            if ($bodySoFar === 0 && preg_match('/^expect:\s*100-continue/mi', $head) === 1) {
                fwrite($socket, "HTTP/1.1 100 Continue\r\n\r\n");
            }
            if (preg_match('/^content-length:\s*(\d+)/mi', $head, $m) === 1 && $bodySoFar < (int) $m[1]) {
                continue;
            }
            fwrite(STDOUT, "request\n");
            $received[$id] = '';
            if ($answers-- > 0) {
                fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n"
                    . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
            } else {
                $done = true;
            }
        }
        if ($done) {
            fclose($socket);
            unset($connections[$id], $received[$id]);
        }
    }
}
