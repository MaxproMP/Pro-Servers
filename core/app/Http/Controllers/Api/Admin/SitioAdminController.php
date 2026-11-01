<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\SitioController;
use App\Models\ConfiguracionSitio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class SitioAdminController extends AdminController
{
    /** Guarda el video de portada. Vacío = sin video de YouTube (login: video local; landing: imagen de portada). */
    public function actualizarVideo(Request $request): JsonResponse
    {
        $data = $request->validate(['url' => 'nullable|string|max:255']);
        $entrada = trim((string) ($data['url'] ?? ''));

        $id = $entrada === '' ? null : ConfiguracionSitio::idYoutube($entrada);
        if ($entrada !== '' && $id === null) {
            return response()->json(['success' => false, 'error' => 'Enlace no válido. Usá un enlace de YouTube con uno de estos formatos: youtube.com/watch?v=…, youtu.be/…, youtube.com/embed/… o youtube-nocookie.com/embed/…'], 422);
        }

        ConfiguracionSitio::updateOrCreate(['clave' => ConfiguracionSitio::VIDEO_PORTADA], ['valor' => $id]);
        Cache::forget(SitioController::CACHE_VIDEO); // la portada lo ve al instante
        $this->auditar('admin.sitio_video', null, ['video_id' => $id]);

        return response()->json(['success' => true, 'video_id' => $id]);
    }
}
