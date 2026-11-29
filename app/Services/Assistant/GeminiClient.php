<?php

namespace App\Services\Assistant;

use App\Services\SalesException;
use Illuminate\Support\Facades\Http;

/** Google Gemini generateContent + function calling (REST, v1beta). */
final class GeminiClient implements LlmClient
{
    public function generate(array $contents, array $functionDeclarations, string $systemInstruction): array
    {
        $key = config('services.gemini.key');
        if (!$key) throw new SalesException('Yapay zekâ asistanı yapılandırılmamış (GEMINI_API_KEY tanımlı değil).');
        $model = config('services.gemini.model');

        try {
            $res = Http::withHeaders(['x-goog-api-key' => $key])           // anahtar URL'de değil başlıkta: loglara düşmez
                ->timeout(config('services.gemini.timeout'))
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                    'systemInstruction' => ['parts' => [['text' => $systemInstruction]]],
                    'contents' => $contents,
                    'tools' => [['functionDeclarations' => $functionDeclarations]],
                    'generationConfig' => ['temperature' => 0.1],
                ]);
        } catch (\Throwable) {
            throw new SalesException('Yapay zekâ servisine ulaşılamadı, lütfen tekrar deneyin.');
        }
        if ($res->status() === 429) throw new SalesException('Yapay zekâ servisinin ücretsiz kullanım sınırına ulaşıldı, biraz sonra tekrar deneyin.');
        if (!$res->ok()) throw new SalesException('Yapay zekâ servisi hata döndürdü (' . $res->status() . ').');

        $content = $res->json('candidates.0.content');
        if (!is_array($content) || empty($content['parts'])) {
            throw new SalesException('Yapay zekâ boş yanıt döndürdü (' . ($res->json('candidates.0.finishReason') ?? 'bilinmiyor') . ').');
        }
        return $content;
    }
}
