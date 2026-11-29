<?php

return [
    // Testlerde (bellek içi SQLite) ayrı bağlantı boş bir veritabanı olurdu; varsayılan bağlantı kullanılır.
    'connection' => env('ASSISTANT_DB_CONNECTION') ?: (env('APP_ENV') === 'testing' ? null : 'assistant'),
    'max_tool_rounds' => 4,
    'history_turns' => 6,
];
