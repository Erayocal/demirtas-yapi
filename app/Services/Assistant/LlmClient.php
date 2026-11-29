<?php

namespace App\Services\Assistant;

/** Dil modeli soyutlaması: testlerde sahte istemci kullanılır, internete çıkılmaz. */
interface LlmClient
{
    /**
     * @param array $contents  Gemini "contents" dizisi (rol + parts)
     * @param array $functionDeclarations
     * @return array  modelin döndürdüğü content: ['role' => 'model', 'parts' => [...]]
     */
    public function generate(array $contents, array $functionDeclarations, string $systemInstruction): array;
}
