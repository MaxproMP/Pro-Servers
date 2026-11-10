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

    public static function fecha(?\DateTimeInterface $d = null): string
    {
        $l = Idioma::actual();
        $formato = ['es' => 'd \d\e F \d\e Y, H:i', 'en' => 'F j, Y, H:i', 'zh' => 'Y年n月j日 H:i'][$l];

        return \Carbon\Carbon::instance($d ?? now())->timezone('America/Argentina/Buenos_Aires')->locale($l)->translatedFormat($formato).Idioma::t(' (hora de Argentina)');
    }
}
