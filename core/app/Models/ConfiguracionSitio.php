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
    private const HOSTS = ['youtube.com', 'www.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com', 'youtu.be'];

    /**
     * Extrae el ID de 11 caracteres de un enlace de YouTube. Formatos aceptados, y solo estos:
     * youtube.com/watch?v=ID, youtu.be/ID, youtube.com/embed/ID y youtube-nocookie.com (watch o embed).
     * Devuelve null para cualquier otro dominio o formato (shorts, live, ID pelado, etc.).
     */
    public static function idYoutube(?string $entrada): ?string
    {
        $entrada = trim((string) $entrada);
        if ($entrada === '') {
            return null;
        }
        if (! str_contains($entrada, '://')) {
            $entrada = 'https://'.$entrada;
        }

        $partes = parse_url($entrada);
        $host = strtolower((string) ($partes['host'] ?? ''));
        if (! in_array($partes['scheme'] ?? '', ['http', 'https'], true) || ! in_array($host, self::HOSTS, true)) {
            return null;
        }

        $path = (string) ($partes['path'] ?? '');
        $id = null;
        if ($host === 'youtu.be') {
            $id = explode('/', trim($path, '/'))[0];
        } elseif ($path === '/watch') {
            parse_str((string) ($partes['query'] ?? ''), $q);
            $id = $q['v'] ?? null;
        } elseif (preg_match('#^/embed/([A-Za-z0-9_-]{11})/?$#', $path, $m)) {
            $id = $m[1];
        }

        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) ? $id : null;
    }

    /**
     * ID del video guardado. En la base se guarda solo el ID de 11 caracteres (lo extrae idYoutube al guardar),
     * así que se lee tal cual; si hubiera un enlace completo guardado de antes, se vuelve a validar con idYoutube.
     */
    public static function videoPortadaId(): ?string
    {
        $v = trim((string) static::valor(self::VIDEO_PORTADA));

        return preg_match('/^[A-Za-z0-9_-]{11}$/', $v) ? $v : static::idYoutube($v);
    }

    /** Valor guardado de una clave, o el default si no hay fila. */
    public static function valor(string $clave, ?string $default = null): ?string
    {
        return static::where('clave', $clave)->value('valor') ?? $default;
    }
}
