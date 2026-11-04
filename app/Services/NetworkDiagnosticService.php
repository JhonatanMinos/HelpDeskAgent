<?php

namespace App\Services;

use App\Contracts\PingProbe;
use App\Models\PingLog;
use App\Models\Store;

class NetworkDiagnosticService
{
    private readonly int $timeoutMs;

    private readonly int $count;

    private readonly PingProbe $probe;

    public function __construct(?int $timeoutMs = null, ?int $count = null, ?PingProbe $probe = null)
    {
        // Se resuelve el valor final ANTES de asignarlo, así la propiedad
        // readonly se asigna una sola vez y nunca se reescribe.
        $this->timeoutMs = $timeoutMs ?? (int) config('network.ping_timeout_ms', 800);
        $this->count = $count ?? (int) config('network.ping_count', 2);
        $this->probe = $probe ?? new ProcessPingProbe;
    }

    /**
     * Hace ping a la IP principal de la tienda (ajusta a tu campo real,
     * ej: $store->ip_red o $store->ipForDevice(...) si ya calculas IPs
     * por dispositivo como vimos antes) y actualiza status + last_seen_at.
     *
     * @return array<string, PingLog>
     */
    public function pingStore(Store $store): array
    {
        $results = [];

        foreach ($store->device_ips as $deviceKey => $ip) {
            $result = $this->pingIp($ip);

            $log = $store->pingLogs()->create([
                'ip' => $ip,
                'device_label' => $deviceKey, // o el label bonito si prefieres
                'is_online' => $result['is_online'],
                'latency_ms' => $result['latency_ms'],
                'checked_at' => now(),
            ]);

            $results[$deviceKey] = $log;
        }

        // El status global de la tienda refleja VPN + servidor, que son los
        // dos dispositivos críticos — sin VPN no hay salida a la matriz,
        // sin servidor no hay impresión ni caja funcionando.
        $vpnOk = $results['vpn']->is_online;
        $servidorOk = $results['servidor']->is_online;

        $store->update([
            'status' => ($vpnOk && $servidorOk) ? 'online' : 'offline',
            'last_seen_at' => now(),
        ]);

        return $results;
    }

    /**
     * Ping a través del probe configurado.
     *
     * @return array{is_online: bool, latency_ms: int|null}
     */
    public function pingIp(string $ip): array
    {
        return $this->probe->ping($ip, $this->timeoutMs, $this->count);
    }

    /**
     * @return array{servidor_ip: string, servidor_online: bool, compartida_puerto_abierto: bool, protocolo: string, estado: 'servidor_caido'|'compartir_caido'|'ok', checked_at: string}
     */
    public function checkPrintChain(Store $store, string $shareProtocol = 'smb'): array
    {
        $servidorIp = $store->ipForDevice('servidor');
        $port = $shareProtocol === 'cups' ? 631 : 445;

        $servidorPing = $this->pingIp($servidorIp);
        $shareOpen = $this->isPortOpen($servidorIp, $port);

        return [
            'servidor_ip' => $servidorIp,
            'servidor_online' => $servidorPing['is_online'],
            'compartida_puerto_abierto' => $shareOpen,
            'protocolo' => $shareProtocol,
            // Estado interpretado para la UI: si el server responde pero el
            // puerto de compartición no, es la señal más útil para N2/N3 —
            // "el server está vivo pero algo tumbó el servicio de impresión".
            'estado' => match (true) {
                ! $servidorPing['is_online'] => 'servidor_caido',
                ! $shareOpen => 'compartir_caido',
                default => 'ok',
            },
            'checked_at' => now()->toIso8601String(),
        ];
    }

    private function isPortOpen(string $ip, int $port, int $timeoutSeconds = 2): bool
    {
        $connection = @fsockopen($ip, $port, $errno, $errstr, $timeoutSeconds);

        if ($connection) {
            fclose($connection);

            return true;
        }

        return false;
    }
}
