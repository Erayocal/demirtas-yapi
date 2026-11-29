<?php

namespace Tests\Feature;

use App\Services\Assistant\GeminiClient;
use App\Services\SalesException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GeminiClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini.key' => 'test-key', 'services.gemini.model' => 'ana-model', 'services.gemini.fallback_models' => ['yedek-model']]);
    }

    private function ok(string $text): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]]];
    }

    public function test_503_yeniden_denenir_sonra_basarili(): void
    {
        Http::fakeSequence('*ana-model*')->push(['error' => ['message' => 'overloaded']], 503)->push($this->ok('tamam'));
        $r = (new GeminiClient())->generate([], [], 'x');
        $this->assertSame('tamam', $r['parts'][0]['text']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($req) => $req->hasHeader('x-goog-api-key', 'test-key') && !str_contains($req->url(), 'test-key'));
    }

    public function test_ana_model_hep_yogunsa_yedek_modele_gecilir(): void
    {
        Http::fake(['*ana-model*' => Http::response(['error' => ['message' => 'overloaded']], 503), '*yedek-model*' => Http::response($this->ok('yedekten'))]);
        $this->assertSame('yedekten', (new GeminiClient())->generate([], [], 'x')['parts'][0]['text']);
    }

    public function test_gecersiz_anahtar_hemen_anlasilir_mesaj(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'API key not valid']], 400)]);
        try {
            (new GeminiClient())->generate([], [], 'x');
            $this->fail('istisna bekleniyordu');
        } catch (SalesException $e) {
            $this->assertStringContainsString('API key not valid', $e->getMessage());
        }
        Http::assertSentCount(1);
    }
}
