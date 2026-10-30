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
    /** Guarda el video de portada. Vacío = volver al video local por defecto. */
    public function actualizarVideo(Request $request): JsonResponse
    {
        $data = $request->validate(['url' => 'nullable|string|max:255']);
        $entrada = trim((string) ($data['url'] ?? ''));

        $id = $entrada === '' ? null : ConfiguracionSitio::idYoutube($entrada);
        if ($entrada !== '' && $id === null) {
            return response()->json(['success' => false, 'error' => 'Pegá un enlace de YouTube (watch?v=, youtu.be/, embed/ o shorts/) o su ID de 11 caracteres.'], 422);
        }

        ConfiguracionSitio::updateOrCreate(['clave' => ConfiguracionSitio::VIDEO_PORTADA], ['valor' => $id]);
        Cache::forget(SitioController::CACHE_VIDEO); // la portada lo ve al instante
        $this->auditar('admin.sitio_video', null, ['video_id' => $id]);

        return response()->json(['success' => true, 'video_id' => $id]);
    }
}
