<?php

// Синтетический SMTP: принимает только локальное соединение и никогда
// не сохраняет/не печатает письмо, адреса или параметры SMTP.
$mode = $argv[1] ?? '';
if (! in_array($mode, ['accept', 'closed-port', 'reject-connection', 'reject-451', 'reject-550', 'drop-ack'], true)) {
    exit(2);
}
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (! $server) {
    exit(3);
}
$port = substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
if ($mode === 'closed-port') {
    fclose($server);
    echo $port.PHP_EOL.'0'.PHP_EOL;
    exit(0);
}
echo $port.PHP_EOL;
flush();
$client = stream_socket_accept($server, 5);
fclose($server);
if (! $client) {
    exit(4);
}
stream_set_timeout($client, 5);
$respond = static function (string $reply) use ($client): void {
    fwrite($client, $reply."\r\n");
    fflush($client);
};
$count = 0;
if ($mode === 'reject-connection') {
    $respond('554 synthetic no connection');
} else {
    $respond('220 localhost SMTP test');
    $readingData = false;
    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($readingData) {
            if ($line === '.') {
                $count++;
                $readingData = false;
                if ($mode === 'drop-ack') {
                    // Закрываем направление, в котором сервер возвращает ACK.
                    // Продолжаем читать RSET/QUIT до закрытия клиента: не
                    // провоцируем постороннюю ошибку записи в закрытый socket
                    // при штатной попытке Symfony очистить SMTP-сеанс.
                    stream_socket_shutdown($client, STREAM_SHUT_WR);
                    while (fgets($client) !== false) {
                        // Ничего не сохранять и не отвечать.
                    }
                    break;
                }
                $respond(match ($mode) {
                    'reject-451' => '451 synthetic blocked after DATA',
                    'reject-550' => '550 synthetic blocked after DATA',
                    default => '250 synthetic accepted',
                });
            }
            continue;
        }
        $command = strtoupper(strtok($line, ' ') ?: '');
        if ($command === 'DATA') {
            $readingData = true;
            $respond('354 send data');
        } elseif ($command === 'QUIT') {
            $respond('221 goodbye');
            break;
        } elseif (in_array($command, ['HELO', 'EHLO', 'NOOP', 'MAIL', 'RCPT', 'RSET'], true)) {
            $respond('250 okay');
        } else {
            $respond('502 unsupported');
        }
    }
}
fclose($client);
echo $count.PHP_EOL;
