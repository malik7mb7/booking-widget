<?php

declare(strict_types=1);

namespace BookingWidget;

/** Reads the web request, calls App and writes the JSON answer. */
final class Http
{
    private const MAX_BODY = 8192;

    public static function run(string $publicDir, string $configFile): void
    {
        ini_set('display_errors', '0');
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Vary: Origin');
        try {
            $file = getenv('BOOKING_CONFIG') ?: $configFile;
            [$status, $body] = self::handle(Config::load($file, $publicDir));
        } catch (ApiError $e) {
            $status = $e->status;
            $body = ['error' => $e->error] + ($e->field === null ? [] : ['field' => $e->field]);
        } catch (\Throwable $e) {
            // The log gets the reason; the visitor gets only a code. Messages hold no visitor data.
            error_log('booking-widget: ' . $e->getMessage());
            $google = $e instanceof GoogleError;
            $status = $google ? 502 : 500;
            $body = ['error' => $google ? 'calendar_unavailable' : 'server_error'];
        }
        http_response_code($status);
        if ($status !== 204) {
            echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function handle(array $config): array
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        // Another site can still make a browser send a plain GET, such as an image address. Such a request
        // has no Origin; refuse it before it counts against any limit.
        if ($origin === '' && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
            throw new ApiError(403, 'forbidden_origin');
        }
        if ($origin !== '') {
            // This stops other websites from using the API through their visitors' browsers. It is not a password.
            $parts = parse_url($origin);
            $originHost = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $same = $originHost !== '' && strcasecmp($originHost, $_SERVER['HTTP_HOST'] ?? '') === 0;
            if (!$same && !in_array($origin, $config['allowed_origins'], true)) {
                // The widget only sees a failed connection here, so tell the owner why in the log.
                $shown = preg_match('#^https?://[A-Za-z0-9.:\[\]-]{1,200}$#D', $origin) ? $origin : '(unreadable)';
                error_log("booking-widget: refused a request from $shown. If this is your site, add it to allowed_origins.");
                throw new ApiError(403, 'forbidden_origin');
            }
            header('Access-Control-Allow-Origin: ' . $origin);
        }
        if ($method === 'OPTIONS') {
            header('Access-Control-Allow-Methods: GET, POST');
            header('Access-Control-Allow-Headers: Content-Type');
            header('Access-Control-Max-Age: 600');
            return [204, []];
        }

        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if ($config['client_ip_header'] !== '') {
            // Only for sites behind a proxy that sets this header. The last entry is the one the proxy added.
            $name = 'HTTP_' . strtoupper(str_replace('-', '_', $config['client_ip_header']));
            $parts = explode(',', $_SERVER[$name] ?? '');
            $forwarded = trim($parts[count($parts) - 1]);
            if (filter_var($forwarded, FILTER_VALIDATE_IP)) {
                $ip = $forwarded;
            }
        }
        $query = static fn (string $key): string => is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
        $action = $query('action');
        $expected = ['config' => 'GET', 'slots' => 'GET', 'book' => 'POST'][$action] ?? null;
        if ($expected === null) {
            throw new ApiError(404, 'not_found');
        }
        if ($method !== $expected) {
            header('Allow: ' . $expected);
            throw new ApiError(405, 'method_not_allowed');
        }
        $app = new App($config, time());
        if ($action === 'config') {
            return [200, $app->publicConfig($ip)];
        }
        if ($action === 'slots') {
            return [200, $app->slots($query('service'), $query('date'), $ip)];
        }
        // Requiring JSON means a plain HTML form on another site cannot post here.
        if (!preg_match('#^application/json\s*(;|$)#i', $_SERVER['CONTENT_TYPE'] ?? '')) {
            throw new ApiError(415, 'unsupported_media_type');
        }
        $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (strlen($raw) > self::MAX_BODY) {
            throw new ApiError(413, 'too_large');
        }
        $data = json_decode($raw, true, 4);
        if (!is_array($data)) {
            throw new ApiError(400, 'invalid_input');
        }
        $result = $app->book($data, $ip);
        return [$result['status'], $result['body']];
    }
}
