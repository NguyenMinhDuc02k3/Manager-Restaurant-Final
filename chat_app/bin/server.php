<?php

//server.php

// Ensure Ratchet server uses the same timezone as the web app.
date_default_timezone_set('Asia/Ho_Chi_Minh');

use Ratchet\Server\IoServer;
use Ratchet\Http\HttpServer;
use Ratchet\WebSocket\WsServer;
use MyApp\Chat;

    require dirname(__DIR__) . '/vendor/autoload.php';

$server = IoServer::factory(
    new HttpServer(
        new WsServer(
            new Chat()
        )
    ),
    8080,
    '127.0.0.1'
);

    $server->run();


?>