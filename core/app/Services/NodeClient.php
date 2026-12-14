<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Cliente del demonio Node (services.daemon.url, NODE_URL), autenticado con el secreto compartido. */
final class NodeClient
{
    /** Respuesta cuando el demonio no responde (caído o inalcanzable): 503, no 500. */
    public const NO_DISPONIBLE = 'El servicio de servidores no está disponible en este momento. Probá de nuevo en unos minutos.';

    private static function base(): string
    {
        return rtrim((string) config('services.daemon.url'), '/');
    }

    /** @return array{ok: bool, status: int, data: array<string, mixed>} */
    public function get(string $path, array $query = [], int $timeout = 20): array
    {
        // connectTimeout: con un timeout corto (checkout), tampoco se espera más para conectar (por defecto, 10 s).
        return $this->send(fn (PendingRequest $h) => $h->connectTimeout(min($timeout, 10))->timeout($timeout)->get(self::base() . $path, $query));
    }

    /** @return array{ok: bool, status: int, data: array<string, mixed>} */
    public function post(string $path, array $data = [], int $timeout = 25): array
    {
        return $this->send(fn (PendingRequest $h) => $h->timeout($timeout)->post(self::base() . $path, $data));
    }

    private function send(callable $call): array
    {
        $http = Http::acceptJson()->withHeaders(['x-daemon-secret' => (string) config('services.daemon.secret')]);

        try {
            $r = $call($http);

            return ['ok' => $r->successful(), 'status' => $r->status(), 'data' => (array) $r->json()];
        } catch (ConnectionException $e) {
            report(new \RuntimeException('El demonio Node no responde: '.$e->getMessage()));

            return ['ok' => false, 'status' => 503, 'data' => ['codigo' => 'nodo_no_disponible', 'error' => self::NO_DISPONIBLE]];
        }
    }
}
