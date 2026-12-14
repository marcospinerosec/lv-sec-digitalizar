<?php

namespace App\Http\Controllers;

use App\SoapService;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Monitor de conectividad con SIMP2 (lo consulta UptimeRobot cada 5 min).
 *
 * En cada chequeo:
 *  - Abre y cierra hasta SIMP2_INTENTOS conexiones TLS nuevas a SIMP2, SIN
 *    mandar ningún pedido HTTP (no genera nada en la aplicación de SIMP2).
 *    Mide lo que nos interesa: si la conexión se establece o se cuelga.
 *  - Hace 1 conexión de control a un sitio externo, para distinguir
 *    "falla SIMP2" de "falla la salida a internet del SEC".
 *
 *   GET /simp2-status?k=CLAVE
 *     200 {"simp2":"ok", ...}      -> todas las conexiones a SIMP2 se establecieron
 *     503 {"simp2":"falla", ...}   -> al menos una conexión a SIMP2 falló
 *     404                          -> clave incorrecta o SIMP2_MONITOR_KEY sin definir
 *
 *   "diagnostico": ok | simp2 (falla SIMP2, el control anda) | red_sec (falla también el control)
 *
 * Las fallas se registran en el log de Laravel (WARNING "simp2-status").
 */
class Simp2StatusController extends Controller
{
    const SIMP2_INTENTOS = 4;
    const CONTROL_URL    = 'https://www.google.com/generate_204';
    const TIMEOUT        = 5;   // segundos por conexión
    const PRESUPUESTO    = 20;  // segundos máximos para todos los intentos a SIMP2

    public function __invoke(Request $request)
    {
        $key = env('SIMP2_MONITOR_KEY');
        if (!$key || !hash_equals($key, (string) $request->query('k', ''))) {
            abort(404);
        }

        $host   = parse_url(SoapService::URL, PHP_URL_HOST);
        $inicio = microtime(true);

        // 1) Varias conexiones TLS nuevas a SIMP2 (sin pedido HTTP)
        $intentos = [];
        for ($i = 0; $i < self::SIMP2_INTENTOS; $i++) {
            if (microtime(true) - $inicio > self::PRESUPUESTO) {
                break;
            }
            $intentos[] = $this->conectarTls($host, 443);
        }
        $fallas  = count(array_filter($intentos, function ($r) { return !$r['ok']; }));
        $simp2Ok = $fallas === 0;

        // 2) Conexión de control (salida a internet del SEC)
        $control = $this->probarControl();

        if ($simp2Ok) {
            $diagnostico = 'ok';
        } elseif ($control['ok']) {
            $diagnostico = 'simp2';
        } else {
            $diagnostico = 'red_sec';
        }

        $data = [
            'simp2'       => $simp2Ok ? 'ok' : 'falla',
            'diagnostico' => $diagnostico,
            'fallas'      => $fallas . '/' . count($intentos),
            'intentos'    => $intentos,
            'control'     => $control,
            'host'        => $host . ':443',
            'ms'          => (int) round((microtime(true) - $inicio) * 1000),
            'checked_at'  => now()->toIso8601String(),
        ];

        if (!$simp2Ok || !$control['ok']) {
            Log::warning('simp2-status', $data);
        }

        return response()
            ->json($data, $simp2Ok ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Abre una conexión TLS (TCP + handshake) y la cierra sin enviar nada.
     */
    private function conectarTls(string $host, int $port): array
    {
        $t   = microtime(true);
        $ctx = stream_context_create(['ssl' => [
            'peer_name'        => $host,
            'SNI_enabled'      => true,
            'verify_peer'      => true,
            'verify_peer_name' => true,
        ]]);

        $prev = ini_set('default_socket_timeout', (string) self::TIMEOUT);
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client(
            "ssl://{$host}:{$port}",
            $errno,
            $errstr,
            self::TIMEOUT,
            STREAM_CLIENT_CONNECT,
            $ctx
        );
        if ($prev !== false) {
            ini_set('default_socket_timeout', $prev);
        }

        $ms = (int) round((microtime(true) - $t) * 1000);

        if ($fp) {
            fclose($fp);
            return ['ok' => true, 'ms' => $ms];
        }

        $err = $errstr !== '' ? "{$errno} {$errstr}" : (error_get_last()['message'] ?? 'sin detalle');
        return ['ok' => false, 'error' => substr($err, 0, 200), 'ms' => $ms];
    }

    private function probarControl(): array
    {
        $t = microtime(true);
        try {
            $code = (new Client(['timeout' => self::TIMEOUT, 'http_errors' => false]))
                ->get(self::CONTROL_URL)
                ->getStatusCode();
            return ['ok' => true, 'status' => $code, 'ms' => (int) round((microtime(true) - $t) * 1000)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => substr($e->getMessage(), 0, 200), 'ms' => (int) round((microtime(true) - $t) * 1000)];
        }
    }
}
