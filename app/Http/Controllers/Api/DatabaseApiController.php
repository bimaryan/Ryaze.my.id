<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HostingDatabase;
use Illuminate\Http\Request;
use Tqdev\PhpCrudApi\Api;
use Tqdev\PhpCrudApi\Config\Config;
use Tqdev\PhpCrudApi\RequestFactory;

class DatabaseApiController extends Controller
{
    /**
     * Handle incoming API requests for a specific database using php-crud-api.
     */
    public function handle(Request $request, $hashid, $path = '')
    {
        // 1. Authenticate using API Key
        $apiKey = $request->bearerToken() ?? $request->header('x-api-key');
        
        if (!$apiKey) {
            return response()->json(['error' => 'API Key is missing. Use Bearer token or x-api-key header.'], 401);
        }

        $decoded = \Vinkla\Hashids\Facades\Hashids::decode($hashid);
        if (empty($decoded)) {
            return response()->json(['error' => 'Invalid database ID.'], 404);
        }

        $database = HostingDatabase::where('id', $decoded[0])->first();

        if (!$database || !hash_equals((string) $database->api_key, (string) $apiKey)) {
            return response()->json(['error' => 'Unauthorized or invalid API Key for this database.'], 401);
        }

        // 2. Setup php-crud-api configuration
        $config = new Config([
            'driver' => 'mysql',
            'address' => $database->host,
            'port' => $database->port ?? '3306',
            'username' => $database->db_username,
            'password' => $database->db_password, // Decrypted via model accessor
            'database' => $database->db_name,
            'basePath' => '/api/v1/db/' . $hashid,
            'middlewares' => 'cors',
            'cors.allowedOrigins' => config('services.api.cors_allowed_origins', 'https://ryaze.my.id'),
            'debug' => config('services.api.debug', false),
        ]);

        // 3. Create the API instance and handle the request
        $originalUri = $_SERVER['REQUEST_URI'] ?? '';
        try {
            $api = new Api($config);

            // Auto-inject /records/ to make it implicit
            $base = '/api/v1/db/' . $hashid;

            $relativePath = substr($originalUri, strlen($base));
            if ($relativePath && !preg_match('#^/(records|openapi|status|columns|cache|login|register|me|password)#', $relativePath)) {
                $newUri = $base . '/records' . ($relativePath[0] === '/' ? '' : '/') . ltrim($relativePath, '/');
                $_SERVER['REQUEST_URI'] = $newUri;
            }

            try {
                $psrRequest = RequestFactory::fromGlobals();
                $psrResponse = $api->handle($psrRequest);
            } finally {
                $_SERVER['REQUEST_URI'] = $originalUri;
            }

            // Kembalikan sebagai response Laravel biasa — tanpa exit/echo,
            // agar middleware & logging Laravel tetap berjalan.
            $laravelResponse = response((string) $psrResponse->getBody(), $psrResponse->getStatusCode());
            foreach ($psrResponse->getHeaders() as $name => $values) {
                $laravelResponse->headers->set($name, $values);
            }

            return $laravelResponse;

        } catch (\Exception $e) {
            // Jangan bocorkan detail error ke client
            \Illuminate\Support\Facades\Log::error('Database API error: ' . $e->getMessage());

            return response()->json(['error' => 'Internal Server Error'], 500);
        }
    }
}
