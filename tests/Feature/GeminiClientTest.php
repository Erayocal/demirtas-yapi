<?php

namespace Tests\Feature;

use App\Core\Config;
use App\Services\Assistant\GeminiClient;
use App\Services\SalesException;
use PHPUnit\Framework\TestCase;

/** Gemini istemcisinin yeniden deneme/yedek model davranışı (internete çıkmadan, sahte HTTP ile). */
class GeminiClientTest extends TestCase
{
    protected function setUp(): void
    {
        Config::set('GEMINI_API_KEY', 'test-key');
        Config::set('GEMINI_MODEL', 'ana-model');
        Config::set('GEMINI_FALLBACK_MODELS', 'yedek-model');
    }

    protected function tearDown(): void
    {
        Config::set('GEMINI_API_KEY', '');
    }

    private function ok(string $text): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]]];
    }

    /** @param callable(string $url): array{0:int,1:array} $responder */
    private function client(callable $responder): GeminiClient
    {
        return new class($responder) extends GeminiClient {
            public array $sent = [];
            public function __construct(private $responder) {}
            protected function post(string $url, string $payload, string $key): array
            {
                $this->sent[] = ['url' => $url, 'key' => $key];
                return ($this->responder)($url);
            }
        };
    }

    public function test_503_yeniden_denenir_sonra_basarili(): void
    {
        $n = 0;
        $c = $this->client(function () use (&$n) { return ++$n === 1 ? [503, ['error' => ['message' => 'overloaded']]] : [200, $this->ok('tamam')]; });
        $this->assertSame('tamam', $c->generate([], [], 'x')['parts'][0]['text']);
        $this->assertCount(2, $c->sent);
        $this->assertStringNotContainsString('test-key', $c->sent[0]['url']);   // anahtar URL'de değil, başlıkta
        $this->assertSame('test-key', $c->sent[0]['key']);
    }

    public function test_ana_model_hep_yogunsa_yedek_modele_gecilir(): void
    {
        $c = $this->client(fn ($url) => str_contains($url, 'ana-model') ? [503, ['error' => ['message' => 'overloaded']]] : [200, $this->ok('yedekten')]);
        $this->assertSame('yedekten', $c->generate([], [], 'x')['parts'][0]['text']);
    }

    public function test_gecersiz_anahtar_hemen_anlasilir_mesaj(): void
    {
        $c = $this->client(fn () => [400, ['error' => ['message' => 'API key not valid']]]);
        try {
            $c->generate([], [], 'x');
            $this->fail('istisna bekleniyordu');
        } catch (SalesException $e) {
            $this->assertStringContainsString('API key not valid', $e->getMessage());
        }
        $this->assertCount(1, $c->sent);
    }
}
