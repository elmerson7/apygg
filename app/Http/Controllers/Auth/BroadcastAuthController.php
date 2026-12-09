<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * BroadcastAuthController
 *
 * Controlador para autenticación de canales de broadcasting.
 * Permite a los clientes autenticarse para escuchar canales privados.
 *
 * NOTA: WebSockets es OPCIONAL. Este endpoint solo funciona si
 * BROADCAST_CONNECTION=reverb está configurado en .env
 */
class BroadcastAuthController extends Controller
{
    /**
     * Autenticar canal de broadcasting
     * Endpoint usado por Laravel Echo para autenticar canales privados
     *
     * POST /broadcasting/auth
     *
     * Éxito: el cuerpo crudo que Echo espera (`{"auth": "..."}`, y `channel_data` en presencia), sin el envelope
     * de la API; los drivers pusher/reverb devuelven un array, que Laravel serializa como JSON.
     *
     * @return JsonResponse|array<string, mixed>
     */
    public function authenticate(Request $request): JsonResponse|array
    {
        // Laravel Echo envía el channel_name y socket_id
        $channelName = $request->input('channel_name');
        $socketId = $request->input('socket_id');

        if (! $channelName || ! $socketId) {
            return $this->sendError('channel_name y socket_id son requeridos', 422);
        }

        // Verificar que el usuario esté autenticado
        if (! $request->user()) {
            return $this->sendError('No autenticado', 401);
        }

        // Usar el sistema de autenticación de broadcasting de Laravel
        // Esto maneja automáticamente la autorización según routes/channels.php
        try {
            $response = Broadcast::auth($request);

            // Con BROADCAST_CONNECTION=null/log el driver devuelve null: no hay broadcasting, no es un fallo que reportar.
            if (! is_array($response) && ! $response instanceof JsonResponse) {
                return $this->sendError('Broadcasting no está habilitado', 404);
            }

            /** @var JsonResponse|array<string, mixed> $response */
            return $response;
        } catch (AccessDeniedHttpException) {
            return $this->sendError('No autorizado para este canal', 403);
        } catch (\Throwable $e) {
            // Sin el mensaje de la excepción: puede traer rutas, SQL o datos internos.
            report($e);

            return $this->sendError('No se pudo autenticar el canal', 403);
        }
    }
}
