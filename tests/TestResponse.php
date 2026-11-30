<?php

namespace Tests;

use App\Core\Response;
use App\Core\Session;
use PHPUnit\Framework\Assert;

final class TestResponse
{
    public function __construct(public readonly Response $response) {}

    public function status(): int { return $this->response->status; }
    public function body(): string { return $this->response->body; }
    public function json(?string $key = null): mixed
    {
        $d = json_decode($this->response->body, true);
        if ($key === null) return $d;
        foreach (explode('.', $key) as $k) $d = $d[$k] ?? null;
        return $d;
    }

    public function assertStatus(int $s): self
    {
        Assert::assertSame($s, $this->status(), "Beklenen $s, gelen {$this->status()}: " . mb_substr(strip_tags($this->body()), 0, 400));
        return $this;
    }

    public function assertOk(): self { return $this->assertStatus(200); }
    public function assertForbidden(): self { return $this->assertStatus(403); }
    public function assertNotFound(): self { return $this->assertStatus(404); }

    public function assertRedirect(?string $to = null): self
    {
        Assert::assertContains($this->status(), [301, 302, 303], 'Yönlendirme bekleniyordu: ' . $this->status() . ' ' . mb_substr(strip_tags($this->body()), 0, 300));
        if ($to !== null) Assert::assertStringContainsString($to, $this->response->headers['Location'] ?? '');
        return $this;
    }

    public function assertSee(string $text): self
    {
        Assert::assertStringContainsString($text, $this->body());
        return $this;
    }

    public function assertDontSee(string $text): self
    {
        Assert::assertStringNotContainsString($text, $this->body());
        return $this;
    }

    public function assertSessionHas(string $key, mixed $value = null): self
    {
        $v = Session::flashed($key);
        Assert::assertNotNull($v, "Oturumda '$key' yok");
        if ($value !== null) Assert::assertSame($value, $v);
        return $this;
    }

    public function assertSessionHasErrors(string $field): self
    {
        Assert::assertArrayHasKey($field, Session::flashed('_errors', []), 'Beklenen alan hatası yok: ' . $field);
        return $this;
    }

    public function assertHeader(string $name, ?string $contains = null): self
    {
        Assert::assertArrayHasKey($name, $this->response->headers);
        if ($contains !== null) Assert::assertStringContainsString($contains, $this->response->headers[$name]);
        return $this;
    }
}
