<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\BayiYazilimi;
use App\Support\Branding;
use App\Support\Mcp\DealerMcpTools;
use App\Support\Mcp\McpTools;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * MCP (Model Context Protocol) sunucusu, Streamable HTTP taşıma (oturumsuz,
 * yalnız JSON yanıt). İstemci JSON-RPC 2.0 iletisini POST eder; kimlik REST
 * API ile aynı Bearer anahtarıdır. Desteklenen yöntemler: initialize, ping,
 * tools/list, tools/call. Araç çağrısı REST API'ye iç istek olarak iletilir
 * (aynı doğrulama, yetki ve yanıt); yetkisi olmayan araç listelenmez.
 */
class McpController extends Controller
{
    public const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    /** Tek HTTP isteğindeki en çok JSON-RPC iletisi. */
    public const MAX_BATCH = 20;

    /** Yazan araçlarda tekrar anahtarı argümanı (API'ye Idempotency-Key başlığı olarak gider). */
    public const IDEMPOTENCY_ARGUMENT = 'idempotency_key';

    public function __invoke(Request $request): JsonResponse|Response
    {
        if (! $request->isMethod('post')) {
            // Sunucudan istemciye akış (SSE) ve oturum yoktur.
            return response('', 405, ['Allow' => 'POST']);
        }

        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload)) {
            return response()->json(self::error(null, -32700, 'Parse error'), 400);
        }

        $batch = array_is_list($payload);

        // Toplu istek hız sınırını tek istekte aşmasın.
        if ($batch && count($payload) > self::MAX_BATCH) {
            return response()->json(self::error(null, -32600, 'Batch too large (max '.self::MAX_BATCH.')'), 400);
        }

        $responses = [];

        foreach ($batch ? $payload : [$payload] as $message) {
            $response = $this->handle(is_array($message) ? $message : [], $request);

            if ($response !== null) {
                $responses[] = $response;
            }
        }

        if ($responses === []) {
            return response('', 202);
        }

        return response()->json($batch ? $responses : $responses[0]);
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>|null
     */
    private function handle(array $message, Request $request): ?array
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $isNotification = ! array_key_exists('id', $message);

        if (($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($method)) {
            return $isNotification ? null : self::error($id, -32600, 'Invalid Request');
        }

        if ($isNotification) {
            return null; // notifications/initialized, notifications/cancelled …
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        return match ($method) {
            'initialize' => self::result($id, $this->initialize($params, $request)),
            'ping' => self::result($id, new \stdClass),
            'tools/list' => self::result($id, ['tools' => $this->tools($request)]),
            'tools/call' => $this->call($id, $params, $request),
            default => self::error($id, -32601, 'Method not found: '.$method),
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function initialize(array $params, Request $request): array
    {
        $requested = (string) ($params['protocolVersion'] ?? '');

        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'bayiyazilimi', 'title' => Branding::name(), 'version' => BayiYazilimi::VERSION],
            'instructions' => self::isDealer($request)
                ? __('Bayi asistanı: kullanıcının kendi bayi hesabı. Size özel ürün fiyatları ve stok, siparişler, cari bakiye ve ekstre okunur. Sipariş verilmez; prepare_cart kayıtlı sepet hazırlar, kullanıcı siparişi panelde Kayıtlı Sepetler\'den tamamlar. Tutarlar string olarak döner, ana para birimindedir.')
                : __('Bayi Yazılımı B2B sistemi: ürün, stok, fiyat, sipariş ve cari hesap araçları. Tutarlar string olarak döner; ürün fiyatları KDV hariç ve ürünün para birimindedir, sipariş ve cari tutarları ana para birimindedir. Yazan araçlar gerçek kayıt oluşturur; kullanıcıya sormadan çağırmayın.'),
        ];
    }

    /** Bayi anahtarıyla gelen istek mi (bayi araç seti). */
    private static function isDealer(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && ! $user->user_type->isAdmin();
    }

    /** @return array<string, array<string, mixed>> anahtarın sahibine göre araç seti */
    private static function catalog(Request $request): array
    {
        return self::isDealer($request) ? DealerMcpTools::all() : McpTools::all();
    }

    /** @return list<array<string, mixed>> */
    private function tools(Request $request): array
    {
        $list = [];

        foreach (self::catalog($request) as $name => $tool) {
            if (! $this->allowed($tool, $request)) {
                continue;
            }

            $list[] = [
                'name' => $name,
                'title' => $tool['title'],
                'description' => $tool['description'],
                'inputSchema' => self::schema($tool),
                'annotations' => ['title' => $tool['title'], 'readOnlyHint' => $tool['readOnly'], 'destructiveHint' => false, 'openWorldHint' => false],
            ];
        }

        return $list;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function call(mixed $id, array $params, Request $request): array
    {
        $name = (string) ($params['name'] ?? '');
        $tool = self::catalog($request)[$name] ?? null;
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        if ($tool === null || ! $this->allowed($tool, $request)) {
            return self::error($id, -32602, 'Unknown tool: '.$name);
        }

        // Tekrar anahtarı API'ye Idempotency-Key başlığı olarak gider; aracın kendi argümanı değildir.
        $idempotencyKey = $tool['readOnly'] ? '' : trim((string) ($arguments[self::IDEMPOTENCY_ARGUMENT] ?? ''));
        unset($arguments[self::IDEMPOTENCY_ARGUMENT]);

        if ($idempotencyKey === '' && ($tool['idempotent'] ?? false) && ! $tool['readOnly']) {
            return self::result($id, [
                'content' => [['type' => 'text', 'text' => (string) json_encode(['message' => __('Bu araç idempotency_key ister: işlem için benzersiz bir değer gönderin, yeniden denerken aynısını kullanın.')], JSON_UNESCAPED_UNICODE)]],
                'isError' => true,
            ]);
        }

        $call = ($tool['request'])($arguments);
        [$status, $body] = $this->forward($request, $call[0], $call[1], $call[2] ?? [], $idempotencyKey);
        $text = $body === '' ? '{}' : $body;
        $decoded = json_decode($text, true);

        return self::result($id, array_filter([
            'content' => [['type' => 'text', 'text' => $text]],
            'structuredContent' => is_array($decoded) && ! array_is_list($decoded) ? $decoded : null,
            'isError' => $status >= 400,
        ], fn ($v) => $v !== null));
    }

    /**
     * Aracın giriş şeması. Yazan araçlara `idempotency_key` eklenir: asistan aynı
     * işlemi yeniden denerse (zaman aşımı, bağlantı kopması) API ilk yanıtı döndürür,
     * işlem iki kez yapılmaz. `idempotent => true` olan araçta zorunludur.
     *
     * @param  array{readOnly: bool, schema: array<string, mixed>, idempotent?: bool}  $tool
     * @return array<string, mixed>
     */
    private static function schema(array $tool): array
    {
        $schema = $tool['schema'];

        if ($tool['readOnly']) {
            return $schema;
        }

        $schema['properties'] = (object) [
            ...(array) ($schema['properties'] ?? []),
            self::IDEMPOTENCY_ARGUMENT => [
                'type' => 'string',
                'maxLength' => 255,
                'description' => 'Bu işlem için benzersiz bir değer (ör. UUID). Aynı işlemi yeniden denerken aynı değeri gönderin; işlem 24 saat içinde iki kez yapılmaz, ilk sonuç döner.',
            ],
        ];

        if ($tool['idempotent'] ?? false) {
            $schema['required'] = [...($schema['required'] ?? []), self::IDEMPOTENCY_ARGUMENT];
        }

        return $schema;
    }

    /** @param  array{ability: ?string}  $tool */
    private function allowed(array $tool, Request $request): bool
    {
        $token = $request->user()?->currentAccessToken();

        return $tool['ability'] === null || ($token !== null && $token->can($tool['ability']));
    }

    /**
     * REST API'ye iç istek: aynı anahtar, JSON gövde. Ana isteğin bağlamı geri yüklenir.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: string}
     */
    private function forward(Request $request, string $method, string $path, array $data, string $idempotencyKey = ''): array
    {
        $uri = '/api/'.ltrim($path, '/');
        $sub = $method === 'GET'
            ? Request::create($uri.($data === [] ? '' : '?'.http_build_query($data)), 'GET')
            : Request::create($uri, $method, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($data));

        $sub->headers->set('Authorization', (string) $request->header('Authorization'));
        $sub->headers->set('Accept', 'application/json');
        $sub->server->set('REMOTE_ADDR', $request->ip());

        if ($idempotencyKey !== '') {
            $sub->headers->set('Idempotency-Key', $idempotencyKey);
        }

        $app = app();
        $original = $app->make('request');

        try {
            $response = $app->make(Kernel::class)->handle($sub);

            return [$response->getStatusCode(), (string) $response->getContent()];
        } catch (Throwable $e) {
            report($e);

            return [500, (string) json_encode(['message' => __('Araç çalıştırılamadı.')])];
        } finally {
            $app->instance('request', $original);
        }
    }

    /** @return array<string, mixed> */
    private static function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
