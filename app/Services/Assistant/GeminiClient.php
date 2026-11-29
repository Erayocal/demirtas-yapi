<?php

namespace App\Services\Assistant;

use App\Services\SalesException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Google Gemini generateContent + function calling (REST, v1beta).
 *
 * Dayanıklılık: Ücretsiz katmanda modeller yoğunlukta 503 (UNAVAILABLE) / 500 döndürebilir.
 * Önce aynı model kısa beklemelerle yeniden denenir, olmazsa yedek modele geçilir.
 * 429 (kota) modele özgü olduğu için doğrudan yedek modele geçilir.
 */
final class GeminiClient implements LlmClient
{
    public function generate(array $contents, array $functionDeclarations, string $systemInstruction): array
    {
        $key = config('services.gemini.key');
        if (!$key) throw new SalesException('Yapay zekâ asistanı yapılandırılmamış (GEMINI_API_KEY tanımlı değil).');

        $models = array_values(array_unique(array_filter([config('services.gemini.model'), ...config('services.gemini.fallback_models', [])])));
        $payload = [
            'systemInstruction' => ['parts' => [['text' => $systemInstruction]]],
            'contents' => $contents,
            'tools' => [['functionDeclarations' => $functionDeclarations]],
            'generationConfig' => ['temperature' => 0.1],
        ];

        $lastStatus = null;
        foreach ($models as $model) {
            foreach ([0, 700, 1500] as $i => $waitMs) {
                if ($waitMs) usleep($waitMs * 1000);
                try {
                    $res = Http::withHeaders(['x-goog-api-key' => $key])   // anahtar URL'de değil başlıkta: loglara düşmez
                        ->connectTimeout(5)->timeout(config('services.gemini.timeout'))
                        ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", $payload);
                } catch (\Throwable $e) {
                    $lastStatus = 'bağlantı';
                    Log::warning('Gemini bağlantı hatası', ['model' => $model, 'hata' => $e->getMessage()]);
                    continue;
                }
                if ($res->ok()) {
                    $content = $res->json('candidates.0.content');
                    if (is_array($content) && !empty($content['parts'])) return $content;
                    Log::warning('Gemini boş yanıt', ['model' => $model, 'finishReason' => $res->json('candidates.0.finishReason')]);
                    throw new SalesException('Yapay zekâ boş yanıt döndürdü (' . ($res->json('candidates.0.finishReason') ?? 'bilinmiyor') . ').');
                }
                $lastStatus = $res->status();
                Log::warning('Gemini hata', ['model' => $model, 'deneme' => $i + 1, 'status' => $lastStatus, 'mesaj' => $res->json('error.message')]);
                if (in_array($lastStatus, [400, 401, 403], true)) {
                    throw new SalesException('Yapay zekâ isteği reddedildi (' . $lastStatus . '): ' . ($res->json('error.message') ?? 'API anahtarını kontrol edin.'));
                }
                if ($lastStatus === 404 || $lastStatus === 429) break;   // model yok / kota doldu: hemen yedek modele geç
            }
        }
        if ($lastStatus === 429) throw new SalesException('Yapay zekâ servisinin ücretsiz kullanım sınırına ulaşıldı, biraz sonra tekrar deneyin.');
        throw new SalesException('Yapay zekâ servisi şu an yoğun (' . $lastStatus . '). Birkaç saniye sonra tekrar deneyin.');
    }
}
