<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfiguracionSitio extends Model
{
    public const VIDEO_PORTADA = 'video_portada_url';

    protected $table = 'configuraciones_sitio';

    protected $fillable = ['clave', 'valor'];

    /** Dominios de YouTube aceptados para el video de portada (ningún otro host se guarda). */
    private const HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com', 'youtu.be'];

    /**
     * Extrae el ID de 11 caracteres de un enlace de YouTube (watch, youtu.be, embed, shorts, live) o del ID pelado.
     * Devuelve null si la entrada no es un enlace o ID de YouTube válido.
     */
    public static function idYoutube(?string $entrada): ?string
    {
        $entrada = trim((string) $entrada);
        if ($entrada === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_-]{11}$/', $entrada)) {
            return $entrada;
        }
        if (! str_contains($entrada, '://')) {
            $entrada = 'https://'.$entrada;
        }

        $partes = parse_url($entrada);
        $host = strtolower((string) ($partes['host'] ?? ''));
        if (! in_array($partes['scheme'] ?? '', ['http', 'https'], true) || ! in_array($host, self::HOSTS, true)) {
            return null;
        }

        $id = null;
        if ($host === 'youtu.be') {
            $id = explode('/', trim((string) ($partes['path'] ?? ''), '/'))[0] ?? null;
        } else {
            parse_str((string) ($partes['query'] ?? ''), $q);
            $id = $q['v'] ?? null;
            if (! $id && preg_match('#^/(embed|shorts|live)/([A-Za-z0-9_-]{11})#', (string) ($partes['path'] ?? ''), $m)) {
                $id = $m[2];
            }
        }

        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) ? $id : null;
    }

    /** Valor guardado de una clave, o el default si no hay fila. */
    public static function valor(string $clave, ?string $default = null): ?string
    {
        return static::where('clave', $clave)->value('valor') ?? $default;
    }
}
