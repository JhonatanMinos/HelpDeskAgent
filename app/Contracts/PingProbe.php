<?php

namespace App\Contracts;

interface PingProbe
{
    /** @return array{is_online: bool, latency_ms: int|null} */
    public function ping(string $ip, int $timeoutMs, int $count): array;
}
