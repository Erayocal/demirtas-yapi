<?php

namespace App\Services\Assistant;

use App\Core\Config;
use App\Services\SalesException;

/**
 * Google Gemini generateContent + function calling (REST, v1beta).
 *
 * Dayanıklılık: Ücretsiz katmanda modeller yoğunlukta 503 (UNAVAILABLE) / 500 döndürebilir.
 * Önce aynı model kısa beklemelerle yeniden denenir, olmazsa yedek modele geçilir.
 * 429 (kota) modele özgü olduğu için doğrudan yedek modele geçilir.
 */
class GeminiClient implements LlmClient
{
    public function generate(array $contents, array $functionDeclarations, string $systemInstruction): array
    {
        $key = Config::get('GEMINI_API_KEY');
        if (!$key) throw new SalesException('Yapay zekâ asistanı yapılandırılmamış (GEMINI_API_KEY tanımlı değil).');
        $fallback = array_map('trim', explode(',', (string) Config::get('GEMINI_FALLBACK_MODELS', 'gemini-flash-lite-latest,gemini-2.5-flash')));
        $models = array_values(array_unique(array_filter([Config::get('GEMINI_MODEL', 'gemini-flash-latest'), ...$fallback])));
        $payload = json_encode([
            'systemInstruction' => ['parts' => [['text' => $systemInstruction]]],
            'contents' => $contents,
            'tools' => [['functionDeclarations' => $functionDeclarations]],
            'generationConfig' => ['temperature' => 0.1],
        ], JSON_UNESCAPED_UNICODE);

        $lastStatus = null;
        foreach ($models as $model) {
            foreach ([0, 700, 1500] as $i => $waitMs) {
                if ($waitMs) usleep($waitMs * 1000);
                [$status, $json] = $this->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", $payload, (string) $key);
                if ($status === 0) {
                    $lastStatus = 'bağlantı';
                    error_log("Gemini bağlantı hatası ($model)");
                    continue;
                }
                if ($status === 200) {
                    $content = $json['candidates'][0]['content'] ?? null;
                    if (is_array($content) && !empty($content['parts'])) return $content;
                    $reason = $json['candidates'][0]['finishReason'] ?? 'bilinmiyor';
                    throw new SalesException("Yapay zekâ boş yanıt döndürdü ($reason).");
                }
                $lastStatus = $status;
                error_log("Gemini hata ($model, deneme " . ($i + 1) . ", $status): " . ($json['error']['message'] ?? ''));
                if (in_array($status, [400, 401, 403], true)) {
                    throw new SalesException("Yapay zekâ isteği reddedildi ($status): " . ($json['error']['message'] ?? 'API anahtarını kontrol edin.'));
                }
                if ($status === 404 || $status === 429) break;   // model yok / kota doldu: hemen yedek modele geç
            }
        }
        if ($lastStatus === 429) throw new SalesException('Yapay zekâ servisinin ücretsiz kullanım sınırına ulaşıldı, biraz sonra tekrar deneyin.');
        throw new SalesException("Yapay zekâ servisi şu an yoğun ($lastStatus). Birkaç saniye sonra tekrar deneyin.");
    }

    /** @return array{0:int,1:array} [HTTP kodu (0 = bağlanılamadı), JSON gövde] */
    protected function post(string $url, string $payload, string $key): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true,
            // anahtar URL'de değil başlıkta: sunucu loglarına düşmez
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', "x-goog-api-key: $key"],
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => (int) Config::get('GEMINI_TIMEOUT', 25),
        ]);
        $body = curl_exec($ch);
        if ($body === false) return [0, []];
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode((string) $body, true) ?: []];
    }
}
