<?php

namespace App\Http\Controllers;

use App\SoapService;
use GuzzleHttp\Client;
use Illuminate\Http\Request;

/**
 * Monitor de conectividad con SIMP2.
 *
 * Hace un GET a la misma URL que usa SoapService::postDebt(), desde este
 * server (o sea, con la IP que SIMP2 tiene en su whitelist).
 *
 *   GET /simp2-status?k=CLAVE
 *     200 {"simp2":"ok", ...}     -> SIMP2 responde (cualquier código HTTP;
 *                                    el GET a /debt sin código devuelve 500)
 *     503 {"simp2":"caido", ...}  -> no hubo conexión (refused, timeout, DNS, SSL)
 *     404                         -> clave incorrecta o SIMP2_MONITOR_KEY sin definir
 */
class Simp2StatusController extends Controller
{
    public function __invoke(Request $request)
    {
        $key = env('SIMP2_MONITOR_KEY');
        if (!$key || !hash_equals($key, (string) $request->query('k', ''))) {
            abort(404);
        }

        $start = microtime(true);

        try {
            $client = new Client(SoapService::getHttpHeaders() + [
                'http_errors'     => false,
                'connect_timeout' => 5,
                'timeout'         => 10,
            ]);

            // Si SIMP2 contesta algo (aunque sea un 500 a este GET sin código),
            // la conexión está abierta: eso es lo que monitoreamos.
            $code = $client->get(SoapService::URL)->getStatusCode();
            $ok   = true;
            $data = ['simp2' => 'ok', 'http_status' => $code];
        } catch (\Throwable $e) {
            $ok   = false;
            $data = ['simp2' => 'caido', 'error' => $e->getMessage()];
        }

        $data['url']        = SoapService::URL;
        $data['ms']         = (int) round((microtime(true) - $start) * 1000);
        $data['checked_at'] = now()->toIso8601String();

        return response()
            ->json($data, $ok ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
