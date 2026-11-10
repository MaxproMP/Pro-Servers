<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Idiomas del producto (es, en, zh). El español es el texto original y la clave de cada traducción:
 * lang/en.json y lang/zh.json mapean "texto en español" => traducción. Sin entrada se devuelve el español.
 * No usa la caída a idioma de respaldo de Laravel, para que un texto en español nunca salga en inglés por accidente.
 */
final class Idioma
{
    public const VALIDOS = ['es', 'en', 'zh'];

    /** @var array<string, array<string, string>> */
    private static array $tablas = [];

    /** Código válido (es|en|zh) a partir de cualquier valor ("zh-CN", "EN"…), o null. */
    public static function valido(?string $codigo): ?string
    {
        $l = strtolower(substr(trim((string) $codigo), 0, 2));

        return in_array($l, self::VALIDOS, true) ? $l : null;
    }

    /** Idioma elegido por la cuenta; si no eligió ninguno, el de la petición en curso. */
    public static function de(?object $cuenta): string
    {
        return self::valido($cuenta?->idioma) ?? self::actual();
    }

    /** Ejecuta $fn con ese idioma y restaura el anterior (los correos lo hacen solos con ->locale()). */
    public static function con(string $idioma, \Closure $fn): mixed
    {
        $anterior = app()->getLocale();
        app()->setLocale(self::valido($idioma) ?? 'es');
        try {
            return $fn();
        } finally {
            app()->setLocale($anterior);
        }
    }

    public static function actual(): string
    {
        return self::valido(app()->getLocale()) ?? 'es';
    }

    /** Traduce un texto (texto plano). Los reemplazos son pares ':clave' => valor. */
    public static function t(string $es, array $reemplazos = [], ?string $idioma = null): string
    {
        $l = self::valido($idioma) ?? self::actual();
        $texto = $l === 'es' ? $es : (self::tabla($l)[$es] ?? $es);

        return $reemplazos === [] ? $texto : strtr($texto, array_map('strval', $reemplazos));
    }

    /** Igual que t() para HTML: $reemplazos se escapan y $html entra tal cual (solo contenido propio de confianza). */
    public static function h(string $es, array $reemplazos = [], array $html = [], ?string $idioma = null): string
    {
        return self::t($es, array_map(fn ($v) => e((string) $v), $reemplazos) + $html, $idioma);
    }

    /** @return array<string, string> */
    private static function tabla(string $idioma): array
    {
        if (! isset(self::$tablas[$idioma])) {
            $ruta = lang_path($idioma.'.json');
            $datos = is_file($ruta) ? json_decode((string) file_get_contents($ruta), true) : null;
            self::$tablas[$idioma] = is_array($datos) ? $datos : [];
        }

        return self::$tablas[$idioma];
    }
}
