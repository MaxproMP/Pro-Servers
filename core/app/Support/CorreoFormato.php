<?php

declare(strict_types=1);

namespace App\Support;

final class CorreoFormato
{
    /** Enmascara la IP para los correos: 190.12.x.x (IPv4) o 2800:af:x:x (IPv6). */
    public static function ip(?string $ip): string
    {
        $ip = trim((string) $ip);
        if ($ip === '') {
            return '—';
        }
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
            [$a, $b] = explode('.', $ip);

            return "{$a}.{$b}.x.x";
        }
        if (filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            $g = explode(':', $ip);

            return ($g[0] ?? '').':'.($g[1] ?? '').':x:x';
        }

        return '—';
    }

    /** Dispositivo legible y corto a partir del User-Agent. */
    public static function dispositivo(?string $ua): string
    {
        $ua = (string) $ua;
        if ($ua === '') {
            return '—';
        }
        $nav = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => Idioma::t('Navegador'),
        };
        $so = match (true) {
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => Idioma::t('sistema desconocido'),
        };

        return Idioma::t(':nav en :so', [':nav' => $nav, ':so' => $so]);
    }

    /** Número con los separadores del idioma: 15.390,00 (es) · 15,390.00 (en, zh). */
    public static function numero(float $n, int $decimales = 0): string
    {
        return Idioma::actual() === 'es' ? number_format($n, $decimales, ',', '.') : number_format($n, $decimales, '.', ',');
    }

    /** Fecha corta del día en Argentina: 29/11/2026 (es) · Nov 29, 2026 (en) · 2026/11/29 (zh). */
    public static function fechaCorta(\DateTimeInterface $d): string
    {
        $formato = ['es' => 'd/m/Y', 'en' => 'M j, Y', 'zh' => 'Y/m/d'][Idioma::actual()];

        return \Carbon\Carbon::instance($d)->timezone('America/Argentina/Buenos_Aires')->locale(Idioma::actual())->translatedFormat($formato);
    }

    public static function fecha(?\DateTimeInterface $d = null): string
    {
        $l = Idioma::actual();
        $formato = ['es' => 'd \d\e F \d\e Y, H:i', 'en' => 'F j, Y, H:i', 'zh' => 'Y年n月j日 H:i'][$l];

        return \Carbon\Carbon::instance($d ?? now())->timezone('America/Argentina/Buenos_Aires')->locale($l)->translatedFormat($formato).Idioma::t(' (hora de Argentina)');
    }
}
