<?php

namespace App\Services;

use App\Contracts\PingProbe;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class ProcessPingProbe implements PingProbe
{
    public function ping(string $ip, int $timeoutMs, int $count): array
    {
        $timeoutSeconds = max(1, (int) ceil($timeoutMs / 1000));

        $process = new Process([
            'ping',
            '-c',
            (string) $count,
            '-W',
            (string) $timeoutSeconds,
            $ip,
        ]);
        $process->setTimeout($timeoutSeconds * $count + 2);

        try {
            $process->run();
        } catch (\Throwable $e) {
            Log::warning("Ping falló para {$ip}", ['error' => $e->getMessage()]);

            return ['is_online' => false, 'latency_ms' => null];
        }

        $isOnline = $process->isSuccessful();
        $latency = null;

        if ($isOnline && preg_match('/time[=<]([\d.]+)\s*ms/', $process->getOutput(), $m)) {
            $latency = (int) round((float) $m[1]);
        }

        return ['is_online' => $isOnline, 'latency_ms' => $latency];
    }
}
