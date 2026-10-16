<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ConfiguracionSitio;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/** Lectura pública (pantalla de acceso, antes de iniciar sesión) de los ajustes visibles del sitio. */
class SitioController extends Controller
{
    public const CACHE_VIDEO = 'sitio:video:v1';

    public function video(): JsonResponse
    {
        $datos = Cache::remember(self::CACHE_VIDEO, 600, function (): array {
            $id = ConfiguracionSitio::idYoutube(ConfiguracionSitio::valor(ConfiguracionSitio::VIDEO_PORTADA));

            return [
                'video_id' => $id,
                // Embed sin cookies de seguimiento; loop + playlist para que el fondo no se corte.
                'embed' => $id ? 'https://www.youtube-nocookie.com/embed/'.$id.'?autoplay=1&mute=1&loop=1&playlist='.$id.'&controls=0&playsinline=1&modestbranding=1&rel=0&disablekb=1' : null,
            ];
        });

        return response()->json(['success' => true] + $datos);
    }
}
