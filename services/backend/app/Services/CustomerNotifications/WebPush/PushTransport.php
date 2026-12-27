<?php

namespace App\Services\CustomerNotifications\WebPush;

interface PushTransport
{
    /** @param array{endpoint:string,public_key:string,auth_token:string,payload:string,vapid?:array} $prepared */
    public function send(array $prepared): string;
}
