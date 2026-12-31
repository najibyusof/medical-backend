<?php

$provider = env('AI_PROVIDER', env('AI_LLM_DRIVER', 'template') === 'openai' ? 'openai' : env('AI_LLM_DRIVER', 'template'));
$fastModel = env('AI_MODEL_FAST', env('AI_LLM_MODEL', 'gpt-4o-mini'));
$advancedModel = env('AI_MODEL_ADVANCED', env('AI_LLM_MODEL', 'gpt-4o'));

return [

    /*
    |--------------------------------------------------------------------------
    | Privacy gate for external providers
    |--------------------------------------------------------------------------
    | External providers (OpenAI, Anthropic, Gemini and generic HTTP OCR) are
    | blocked unless explicitly enabled AND listed as approved. Local drivers
    | (template, fake, command OCR, local Ollama) do not send data off-device.
    | Only enable an external provider after a data-processing agreement and
    | privacy review are in place for medical data.
    */
    'privacy' => [
        'allow_external_providers' => filter_var(env('AI_ALLOW_EXTERNAL_PROVIDERS', false), FILTER_VALIDATE_BOOLEAN),
        'approved_external_providers' => array_values(array_filter(array_map(
            fn ($value) => strtolower(trim($value)),
            explode(',', (string) env('AI_APPROVED_EXTERNAL_PROVIDERS', ''))
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Provider registry (provider-independent)
    |--------------------------------------------------------------------------
    | Each provider has a driver, endpoint/key, models for the "fast" and
    | "advanced" tiers, and an "external" flag for the privacy gate.
    | Drivers: openai (OpenAI-compatible chat completions), anthropic, gemini,
    |          ollama (OpenAI-compatible local server), template, fake.
    */
    'default_provider' => $provider,

    'providers' => [
        'openai' => [
            'driver' => 'openai',
            'base_url' => env('AI_OPENAI_BASE_URL', env('AI_LLM_BASE_URL', 'https://api.openai.com/v1')),
            'api_key' => env('AI_OPENAI_API_KEY', env('AI_LLM_API_KEY')),
            'models' => [
                'fast' => $fastModel,
                'advanced' => $advancedModel,
            ],
            'external' => true,
            'timeout' => (int) env('AI_LLM_TIMEOUT', 90),
        ],
        'anthropic' => [
            'driver' => 'anthropic',
            'base_url' => env('AI_ANTHROPIC_BASE_URL', 'https://api.anthropic.com/v1'),
            'api_key' => env('AI_ANTHROPIC_API_KEY'),
            'models' => [
                'fast' => env('AI_ANTHROPIC_MODEL_FAST', 'claude-3-5-haiku-latest'),
                'advanced' => env('AI_ANTHROPIC_MODEL_ADVANCED', 'claude-3-5-sonnet-latest'),
            ],
            'external' => true,
            'timeout' => (int) env('AI_LLM_TIMEOUT', 90),
            'max_tokens' => (int) env('AI_LLM_MAX_TOKENS', 1500),
        ],
        'gemini' => [
            'driver' => 'gemini',
            'base_url' => env('AI_GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
            'api_key' => env('AI_GEMINI_API_KEY'),
            'models' => [
                'fast' => env('AI_GEMINI_MODEL_FAST', 'gemini-2.0-flash'),
                'advanced' => env('AI_GEMINI_MODEL_ADVANCED', 'gemini-2.5-pro'),
            ],
            'external' => true,
            'timeout' => (int) env('AI_LLM_TIMEOUT', 90),
            'max_tokens' => (int) env('AI_LLM_MAX_TOKENS', 1500),
        ],
        'ollama' => [
            'driver' => 'ollama',
            'base_url' => env('OLLAMA_BASE_URL', 'http://127.0.0.1:11434/v1'),
            'api_key' => env('OLLAMA_API_KEY'),
            'models' => [
                'fast' => env('OLLAMA_MODEL_FAST', 'llama3.2'),
                'advanced' => env('OLLAMA_MODEL_ADVANCED', env('OLLAMA_MODEL_FAST', 'llama3.2')),
            ],
            'external' => false,
            'timeout' => (int) env('AI_LLM_TIMEOUT', 120),
        ],
        'template' => [
            'driver' => 'template',
            'models' => ['fast' => 'rule-based-v1', 'advanced' => 'rule-based-v1'],
            'external' => false,
        ],
        'fake' => [
            'driver' => 'fake',
            'models' => ['fast' => 'fake-fast', 'advanced' => 'fake-advanced'],
            'external' => false,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Task routing and model tiers
    |--------------------------------------------------------------------------
    | Classification and straightforward extraction use the inexpensive "fast"
    | model. Complex documents (discharge summaries, consultation notes, other
    | mixed documents) and summaries use the "advanced" model.
    */
    'tasks' => [
        'classification' => ['provider' => env('AI_CLASSIFY_PROVIDER'), 'model_tier' => 'fast', 'max_tokens' => 300, 'temperature' => 0.0],
        'extraction_simple' => ['provider' => env('AI_EXTRACT_PROVIDER'), 'model_tier' => 'fast', 'max_tokens' => 2200, 'temperature' => 0.1],
        'extraction_complex' => ['provider' => env('AI_EXTRACT_PROVIDER'), 'model_tier' => 'advanced', 'max_tokens' => 3500, 'temperature' => 0.1],
        'summary' => ['provider' => env('AI_SUMMARY_PROVIDER'), 'model_tier' => 'advanced', 'max_tokens' => 1500, 'temperature' => 0.2],
        'comparison' => ['provider' => env('AI_SUMMARY_PROVIDER'), 'model_tier' => 'fast', 'max_tokens' => 1200, 'temperature' => 0.2],
        'doctor_questions' => ['provider' => env('AI_SUMMARY_PROVIDER'), 'model_tier' => 'fast', 'max_tokens' => 1200, 'temperature' => 0.2],
    ],

    'document_types' => [
        'prescription' => ['label' => 'Prescription', 'strategy' => 'simple'],
        'lab_report' => ['label' => 'Laboratory report', 'strategy' => 'simple'],
        'discharge_summary' => ['label' => 'Discharge summary', 'strategy' => 'complex'],
        'consultation_note' => ['label' => 'Consultation note', 'strategy' => 'complex'],
        'other' => ['label' => 'Other medical document', 'strategy' => 'complex'],
    ],

    'prompt_version' => '2026-12-v1',

    /*
    |--------------------------------------------------------------------------
    | Cost estimation (USD per million tokens unless set to 0)
    |--------------------------------------------------------------------------
    */
    'pricing' => [
        'openai' => [
            'gpt-4o-mini' => ['input_per_million' => 0.15, 'output_per_million' => 0.60, 'image' => 0.0],
            'gpt-4o' => ['input_per_million' => 2.50, 'output_per_million' => 10.00, 'image' => 0.0],
        ],
        'anthropic' => [
            'claude-3-5-haiku-latest' => ['input_per_million' => 0.80, 'output_per_million' => 4.00, 'image' => 0.0],
            'claude-3-5-sonnet-latest' => ['input_per_million' => 3.00, 'output_per_million' => 15.00, 'image' => 0.0],
        ],
        'gemini' => [
            'gemini-2.0-flash' => ['input_per_million' => 0.10, 'output_per_million' => 0.40, 'image' => 0.0],
            'gemini-2.5-pro' => ['input_per_million' => 1.25, 'output_per_million' => 10.00, 'image' => 0.0],
        ],
        'ollama' => [],
        'template' => [],
        'fake' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Per-document limits and caching
    |--------------------------------------------------------------------------
    */
    'limits' => [
        'max_pages_per_document' => (int) env('AI_MAX_PAGES_PER_DOCUMENT', 25),
        'max_ai_pages' => (int) env('AI_MAX_AI_PAGES', 12),
        'max_chars_per_page' => (int) env('AI_MAX_CHARS_PER_PAGE', 12000),
        'max_input_chars' => (int) env('AI_MAX_INPUT_CHARS', 48000),
        'max_images_per_document' => (int) env('AI_MAX_IMAGES_PER_DOCUMENT', 10),
        'max_tokens_per_document' => (int) env('AI_MAX_TOKENS_PER_DOCUMENT', 30000),
        'max_cost_per_document_usd' => (float) env('AI_MAX_COST_PER_DOCUMENT_USD', 1.00),
        'max_attempts' => (int) env('AI_MAX_ATTEMPTS', 3),
        'cache_ttl_days' => (int) env('AI_EXTRACTION_CACHE_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Local PDF text detection / page rendering
    |--------------------------------------------------------------------------
    */
    'pdf' => [
        'pdftotext_binary' => env('AI_PDFTOTEXT_BINARY', 'pdftotext'),
        'pdftoppm_binary' => env('AI_PDFTOPPM_BINARY', 'pdftoppm'),
        'min_text_chars_per_page' => (int) env('AI_MIN_TEXT_CHARS_PER_PAGE', 30),
        'render_dpi' => (int) env('AI_PDF_RENDER_DPI', 150),
        'timeout' => (int) env('AI_PDF_TIMEOUT', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | OCR provider (replaceable)
    |--------------------------------------------------------------------------
    | driver: "null"    -> OCR disabled, returns a clear error.
    |         "http"    -> POSTs page image/file to an OCR service expecting JSON.
    |         "command" -> local Tesseract command (no external data transfer).
    |         "fake"    -> deterministic test provider (tests only).
    */
    'ocr' => [
        'driver' => env('AI_OCR_DRIVER', 'null'),
        'endpoint' => env('AI_OCR_ENDPOINT'),
        'api_key' => env('AI_OCR_API_KEY'),
        'model' => env('AI_OCR_MODEL'),
        'timeout' => (int) env('AI_OCR_TIMEOUT', 90),
        'tesseract_binary' => env('AI_OCR_TESSERACT_BINARY', 'tesseract'),
        'language' => env('AI_OCR_LANGUAGE', 'eng'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Legacy LLM keys (summary/comparison/questions provider)
    |--------------------------------------------------------------------------
    */
    'llm' => [
        'driver' => env('AI_LLM_DRIVER', 'template'),
        'base_url' => env('AI_LLM_BASE_URL', 'https://api.openai.com/v1'),
        'api_key' => env('AI_LLM_API_KEY'),
        'model' => env('AI_LLM_MODEL', 'gpt-4o-mini'),
        'timeout' => (int) env('AI_LLM_TIMEOUT', 90),
        'max_tokens' => (int) env('AI_LLM_MAX_TOKENS', 1500),
    ],

    'max_upload_kb' => (int) env('AI_MAX_UPLOAD_KB', 20480),

    'disclaimer' => 'AI-assisted output. This is not a diagnosis, prescription or medical advice. Always confirm with a qualified healthcare professional.',

    'fake_ocr_response' => null,
    'fake_classification' => null,
    'fake_extraction' => null,
];
