<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\PresupuestoMail;
use App\Services\AvisoVentaDiscord;
use App\Models\Cliente;
use App\Models\MensajeTicket;
use App\Models\TicketSoporte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class SupportController extends Controller
{
    // ===== Staff (ceo | soporte) =====

    public function adminTickets(): JsonResponse
    {
        $tickets = MensajeTicket::with('ticket.cliente')
            ->whereHas('ticket', fn ($q) => $q->where('estado', 'abierto')->whereHas('cliente'))
            ->orderBy('id')
            ->get()
            ->map(fn (MensajeTicket $m) => [
                'id' => $m->id,
                'uid' => $m->ticket->cliente->firebase_uid,
                'email' => $m->ticket->cliente->email,
                'message' => $m->mensaje,
                'timestamp' => $m->created_at?->toIso8601String(),
                'sender' => $m->remitente,
            ])->values();

        return response()->json(['success' => true, 'tickets' => $tickets]);
    }

    public function adminReply(Request $request): JsonResponse
    {
        $data = $request->validate(['uid' => 'required|string', 'reply' => 'required|string|max:2000']);
        $cliente = Cliente::where('firebase_uid', $data['uid'])->first();

        if (!$cliente) {
            return response()->json(['error' => 'Cliente no encontrado.'], 404);
        }

        $this->ticketAbierto($cliente)->mensajes()->create(['remitente' => 'admin', 'mensaje' => $data['reply'], 'autor_id' => Auth::id()]);

        return response()->json(['success' => true]);
    }

    public function adminClose(Request $request): JsonResponse
    {
        $uid = $request->validate(['uid' => 'required|string'])['uid'];
        $cliente = Cliente::where('firebase_uid', $uid)->first();

        if ($cliente) {
            TicketSoporte::where('cliente_id', $cliente->id)->where('estado', 'abierto')->update(['estado' => 'cerrado']);
        }

        return response()->json(['success' => true]);
    }

    // ===== Cliente =====

    public function chat(Request $request): JsonResponse
    {
        $data = $request->validate(['message' => 'required|string|max:2000']);

        $this->ticketAbierto(Auth::user())->mensajes()->create(['remitente' => 'user', 'mensaje' => $data['message']]);

        return response()->json([
            'success' => true,
            'reply' => 'Mensaje enviado al equipo de soporte. Un administrador te responderá a la brevedad.',
        ]);
    }

    /**
     * POST /api/presupuesto: pedido de presupuesto a medida. Queda en el ticket del cliente (como hasta ahora) y avisa por
     * correo a services.presupuestos.correo. Si el correo falla o no está configurado, el pedido igual queda en el ticket.
     */
    public function presupuesto(Request $request): JsonResponse
    {
        $data = $request->validate([
            // Cualquier plan del catálogo (Ghost Warrior, Enterprise, Netherite o el que pase a "solo cotizar").
            'plan' => ['required', 'string', Rule::in(array_keys((array) config('planes')))],
            'mensaje' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $cliente = Auth::user();
        $plan = (string) (config("planes.{$data['plan']}.titulo") ?: $data['plan']);
        $ticket = $this->ticketAbierto($cliente);
        $ticket->mensajes()->create([
            'remitente' => 'user',
            'mensaje' => "[Presupuesto · {$plan}] Solicitud de presupuesto a medida\n\n{$data['mensaje']}",
        ]);
        // Aviso al canal de ventas de Discord, además del correo (si falla, solo se registra).
        app(AvisoVentaDiscord::class)->presupuesto($cliente, $plan, $data['mensaje'], (int) $ticket->id);

        $destino = trim((string) config('services.presupuestos.correo'));
        if ($destino === '') {
            Log::warning('Pedido de presupuesto sin correo de destino (PRESUPUESTOS_CORREO)', ['cliente' => $cliente->id]);
        } else {
            try {
                Mail::to($destino)->locale('es')->send(new PresupuestoMail($plan, $data['mensaje'], (int) $cliente->id,
                    (string) ($cliente->username ?: '—'), (string) $cliente->email));
            } catch (\Throwable $e) {
                Log::warning('No se pudo enviar el aviso de presupuesto', ['cliente' => $cliente->id, 'error' => $e->getMessage()]);
            }
        }

        return response()->json(['success' => true]);
    }

    /** La columna nueva puede faltar hasta correr la migración al desplegar: sin ella el soporte sigue andando. */
    private static function calificacionDisponible(): bool
    {
        return Cache::remember('tickets_soporte.calificacion', 300, fn () => Schema::hasColumn('tickets_soporte', 'calificacion'));
    }

    /** POST /api/tickets/{id}/calificacion: el cliente califica (1 a 5) su ticket ya cerrado, una sola vez. */
    public function calificar(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['calificacion' => ['required', 'integer', Rule::in([1, 2, 3, 4, 5])]]);
        if (! self::calificacionDisponible()) {
            return response()->json(['success' => false, 'error' => 'La calificación todavía no está disponible.'], 503);
        }
        $ticket = TicketSoporte::where('id', $id)->where('cliente_id', Auth::id())->first();
        if (! $ticket) {
            return response()->json(['success' => false, 'error' => 'Ticket no encontrado.'], 404);
        }
        if ($ticket->estado !== 'cerrado') {
            return response()->json(['success' => false, 'error' => 'Solo se puede calificar un ticket cerrado.'], 422);
        }
        if ($ticket->calificacion !== null) {
            return response()->json(['success' => false, 'error' => 'Este ticket ya fue calificado.'], 409);
        }
        $ticket->update(['calificacion' => (int) $data['calificacion'], 'calificado_at' => now()]);

        return response()->json(['success' => true]);
    }

    /** Minutos sin actividad en el Panel Admin tras los que el equipo deja de figurar "En línea". */
    private const EN_LINEA_MIN = 5;

    /**
     * Mensajes del ticket abierto posteriores al id indicado (el cliente los consulta periódicamente).
     * Por defecto solo las respuestas del staff; con ?todos=1, el hilo completo con remitente y hora.
     * "equipo" informa quién atiende (nombre de pila del último operador que respondió) y la presencia real del staff.
     */
    public function messages(Request $request): JsonResponse
    {
        $after = (int) $request->query('after', 0);
        $todos = $request->boolean('todos');
        $ticket = TicketSoporte::where('cliente_id', Auth::id())->where('estado', 'abierto')->first();

        $mensajes = $ticket
            ? $ticket->mensajes()->with('autor:id,nombre')->when(! $todos, fn ($q) => $q->where('remitente', 'admin'))
                ->where('id', '>', $after)->orderBy('id')->limit(200)->get()
                ->map(fn (MensajeTicket $m) => [
                    'id' => $m->id,
                    'mensaje' => $m->mensaje,
                    'remitente' => $m->remitente,
                    'autor' => $m->autor ? self::nombreDePila($m->autor->nombre) : null,
                    'fecha' => $m->created_at?->toIso8601String(),
                ])->values()
            : collect();

        $operador = $ticket?->mensajes()->where('remitente', 'admin')->whereNotNull('autor_id')->latest('id')->with('autor:id,nombre')->first()?->autor;
        $ultima = Cliente::whereIn('role', ['ceo', 'admin', 'soporte'])->max('ultima_actividad');

        // Último ticket cerrado sin calificar: el cliente ve el botón de calificar solo cuando el soporte lo cerró.
        $porCalificar = ! $ticket && self::calificacionDisponible()
            ? TicketSoporte::where('cliente_id', Auth::id())->where('estado', 'cerrado')->whereNull('calificacion')->latest('id')->value('id')
            : null;

        return response()->json([
            'success' => true,
            'messages' => $mensajes,
            'por_calificar' => $porCalificar,
            'equipo' => [
                'operador' => $operador ? self::nombreDePila($operador->nombre) : null,
                'en_linea' => $ultima !== null && \Illuminate\Support\Carbon::parse($ultima)->gte(now()->subMinutes(self::EN_LINEA_MIN)),
                'ultima_conexion' => $ultima ? \Illuminate\Support\Carbon::parse($ultima)->toIso8601String() : null,
            ],
        ]);
    }

    /** Solo el nombre de pila: el cliente nunca ve correo, usuario ni apellido del staff. */
    private static function nombreDePila(?string $nombre): ?string
    {
        $n = trim((string) $nombre);

        return $n === '' ? null : mb_substr(explode(' ', $n)[0], 0, 40);
    }

    private function ticketAbierto(Cliente $cliente): TicketSoporte
    {
        return TicketSoporte::firstOrCreate(['cliente_id' => $cliente->id, 'estado' => 'abierto']);
    }
}
