<?php

namespace App\Core;

final class Request
{
    private static ?Request $current = null;
    public array $params = [];

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $body = [],
        public readonly array $server = [],
        public readonly array $files = [],
    ) {}

    public static function capture(): self
    {
        $path = '/' . trim(rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/'), '/');
        $body = $_POST;
        if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            $body = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
        }
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        return self::$current = new self($method, $path === '/' ? '/' : rtrim($path, '/'), $_GET, $body, $_SERVER, $_FILES);
    }

    public static function current(): ?self { return self::$current; }
    public static function setCurrent(?self $r): void { self::$current = $r; }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    public function all(): array { return array_merge($this->query, $this->body); }

    public function param(string $key): string { return $this->params[$key] ?? ''; }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return $this->server[$key] ?? ($name === 'Content-Type' ? ($this->server['CONTENT_TYPE'] ?? null) : null);
    }

    public function bearerToken(): ?string
    {
        $h = $this->header('Authorization') ?? ($this->server['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        return str_starts_with($h, 'Bearer ') ? substr($h, 7) : null;
    }

    public function isApi(): bool { return str_starts_with($this->path, '/api/'); }

    public function wantsJson(): bool
    {
        return $this->isApi() || str_contains($this->header('Accept') ?? '', 'application/json');
    }

    public function ip(): string
    {
        // Railway / yük dengeleyici arkasında gerçek istemci adresi X-Forwarded-For'un ilk değeridir
        $fwd = $this->server['HTTP_X_FORWARDED_FOR'] ?? '';
        return $fwd !== '' ? trim(explode(',', $fwd)[0]) : ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function userAgent(): string { return (string) ($this->server['HTTP_USER_AGENT'] ?? ''); }

    public function isSecure(): bool
    {
        return ($this->server['HTTPS'] ?? '') === 'on' || ($this->server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }
}
