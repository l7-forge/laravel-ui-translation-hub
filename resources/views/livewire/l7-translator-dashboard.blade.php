<?php
/**
 * Package: l7-forge / laravel-ui-translation-hub
 * Author: Lars Wendt (L7-Labs)
 * Copyright (c) 2026. All rights reserved.
 * 
 * Notice: Unauthorized redistribution or adaptation for third-party backends is strictly prohibited.
 */

use Livewire\Volt\Component;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Attributes\On;

new class extends Component {
    public $baseLocaleIso = 'en';
    public $targetLocaleIso;
    public $baseLanguageData = [];
    public $targetLanguageData = [];
    public $availableLocales = [];
    public $filter = 'all';
    public $search = '';

    public $languagesTable;

    // Formular-Properties
    public $showAddForm = false;
    public $newLanguageName = '';
    public $newLanguageIso = '';
    public $errorMessage = '';

    // Autotranslate SaaS Properties
    public $apiUrl = '';
    public $autoTranslateEnabled = false;
    public $showApiKeyModal = false;
    public $apiKeyInput = '';
    public $wordBalance = '---';
    public $apiErrorMessage = '';

    // API Debug / Radar Properties
    public $apiDebugEnabled = false;
    public $lastApiInspect = null;

    // Batch Translation Modal & Queue Properties
    public $isTranslatingAll = false;
    public $missingQueue = [];
    public $totalQueueCount = 0;
    public $remainingTranslations = 0;
    public $batchCharsTranslated = 0;
    public array $failedQueue = [];
    public int $retryPasses = 0;
    public int $retryTotalCount = 0;

    // Quota Exceeded Modal Properties
    public bool $showQuotaModal = false;
    public string $quotaErrorMessage = '';
    public bool $lastRequestQuotaExceeded = false;
//------------------------------------------------------------------------------------------------------------
    protected function getConfigPath()
    {
        return lang_path('hub-config.json');
    }
//------------------------------------------------------------------------------------------------------------
    protected function ensureConfigExists()
    {
        $path = $this->getConfigPath();
        if (!File::exists($path)) {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }

            $defaultConfig = [
                'table_name' => 'l7languages',
                'api_url' => 'https://l7-labs.com/api/v1',
                'api_debug' => false,
                'api_key' => '',
                'last_known_quota' => 0,
                'status' => 'inactive',
            ];

            File::put($path, json_encode($defaultConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }
//------------------------------------------------------------------------------------------------------------
    protected function readHubConfig()
    {
        $this->ensureConfigExists();
        $path = $this->getConfigPath();
        return json_decode(File::get($path), true) ?? [];
    }
//------------------------------------------------------------------------------------------------------------
    protected function writeHubConfig(array $data)
    {
        $path = $this->getConfigPath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        File::put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    //------------------------------------------------------------------------------------------------------------

    public function mount()
    {
        $configData = $this->readHubConfig();

        $this->apiUrl = $configData['api_url'] ?? 'https://l7-labs.com/api/v1';

        if (blank($this->apiUrl)) {
            throw new \RuntimeException('Translation Hub Error: "api_url" is not configured. Please check your hub-config.json.');
        }

        $this->languagesTable = $configData['table_name'] ?? 'l7languages';
        $this->apiDebugEnabled = $configData['api_debug'] ?? false;

        $this->baseLocaleIso = 'en';
        $this->baseLanguageData = $this->loadIso($this->baseLocaleIso);

        $this->availableLocales = DB::table($this->languagesTable)->where('code', '!=', $this->baseLocaleIso)->pluck('name', 'code')->toArray();

        $this->targetLocaleIso = !empty($this->availableLocales) ? array_key_first($this->availableLocales) : null;
        $this->targetLanguageData = $this->targetLocaleIso ? $this->loadIso($this->targetLocaleIso) : [];

        $savedKey = $configData['api_key'] ?? '';

        if (!empty($savedKey)) {
            $this->apiKeyInput = $savedKey;
            $this->wordBalance = (int) ($configData['last_known_quota'] ?? 0);
            $this->checkApiBalance();
        }
    }
    //------------------------------------------------------------------------------------------------------------

    public function checkApiBalance()
    {
        $configData = $this->readHubConfig();
        $savedKey = $configData['api_key'] ?? '';

        if (empty($savedKey)) {
            $this->disableApi();
            return;
        }

        $fullEndpoint = rtrim($this->apiUrl, '/') . '/verify-key';

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->asJson()
                ->post($fullEndpoint, [
                    'api_key' => $savedKey,
                ]);

            $responseData = $response->json();

            if ($response->successful() && ($responseData['status'] ?? '') === 'success') {
                $balance = (int) ($responseData['remaining_balance'] ?? 0);
                $this->wordBalance = $balance;
                $this->autoTranslateEnabled = $balance > 0;

                $configData['last_known_quota'] = $balance;
                $configData['project_name'] = $responseData['project'] ?? ($responseData['project_name'] ?? 'Standard Project');
                $configData['status'] = $balance > 0 ? 'active' : 'quota_exceeded';
                $this->writeHubConfig($configData);
            } else {
                $this->disableApi();
            }
        } catch (\Throwable $e) {
            $cachedQuota = (int) ($configData['last_known_quota'] ?? 0);
            $this->wordBalance = $cachedQuota;
            $this->autoTranslateEnabled = $cachedQuota > 0;
        }
    }
    //------------------------------------------------------------------------------------------------------------

    public function disableApi()
    {
        $configData = $this->readHubConfig();
        $configData['status'] = 'inactive';
        $this->writeHubConfig($configData);

        $this->autoTranslateEnabled = false;
        $this->wordBalance = (int) ($configData['last_known_quota'] ?? 0);
    }
    //------------------------------------------------------------------------------------------------------------

    public function openApiKeyModal()
    {
        $configData = $this->readHubConfig();
        $this->apiKeyInput = (string) ($configData['api_key'] ?? '');
        $this->apiErrorMessage = '';
        $this->showQuotaModal = false;
        $this->showApiKeyModal = true;
    }
    //------------------------------------------------------------------------------------------------------------

    public function toggleApi()
    {
        if ($this->autoTranslateEnabled) {
            $this->disableApi();
            return;
        }

        $configData = $this->readHubConfig();
        $savedKey = trim((string) ($configData['api_key'] ?? ''));

        if ($savedKey === '') {
            $this->apiKeyInput = '';
            $this->apiErrorMessage = '';
            $this->showApiKeyModal = true;
            return;
        }

        $this->apiKeyInput = $savedKey;
        $this->verifyAndEnableApi();
    }
    //------------------------------------------------------------------------------------------------------------

    public function verifyAndEnableApi()
    {
        $this->apiErrorMessage = '';

        if (empty($this->apiKeyInput)) {
            $this->apiErrorMessage = __t('Please enter your API Key.');
            return;
        }

        $fullEndpoint = rtrim($this->apiUrl, '/') . '/verify-key';
        $startTime = microtime(true);

        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->asJson()
                ->post($fullEndpoint, [
                    'api_key' => $this->apiKeyInput,
                ]);

            $durationMs = (int) round((microtime(true) - $startTime) * 1000);

            $responseData = $response->json();
            if ($responseData === null) {
                $responseData = ['raw_output' => $response->body()];
            }

            if ($this->apiDebugEnabled) {
                $this->lastApiInspect = [
                    'timestamp' => now()->format('H:i:s.v'),
                    'status' => $response->status(),
                    'successful' => $response->successful(),
                    'duration_ms' => $durationMs,
                    'request' => [
                        'method' => 'POST',
                        'url' => $fullEndpoint,
                        'payload' => ['api_key' => substr($this->apiKeyInput, 0, 6) . '...***'],
                    ],
                    'response' => $responseData,
                    'error' => $response->failed() ? "HTTP Error {$response->status()}" : null,
                ];
            }

            if ($response->successful() && ($responseData['status'] ?? '') === 'success') {
                $balance = (int) ($responseData['remaining_balance'] ?? 0);

                session(['UI_TRANSLATION_HUB_API_KEY' => $this->apiKeyInput]);

                $configData = $this->readHubConfig();
                $configData['api_url'] = $this->apiUrl;
                $configData['api_key'] = $this->apiKeyInput;
                $configData['last_known_quota'] = $balance;
                $configData['project_name'] = $responseData['project_name'] ?? ($responseData['project'] ?? 'Standard Project');
                $configData['last_checked_at'] = now()->toDateTimeString();
                $configData['status'] = $balance > 0 ? 'active' : 'quota_exceeded';

                $this->writeHubConfig($configData);

                $this->wordBalance = $balance;
                $this->showApiKeyModal = false;

                if ($balance > 0) {
                    $this->autoTranslateEnabled = true;
                } else {
                    $this->autoTranslateEnabled = false;
                    $this->quotaErrorMessage = __t('Quota exceeded. Please top up your balance.');
                    $this->showQuotaModal = true;
                }
            } else {
                $this->apiErrorMessage = $responseData['message'] ?? 'The route verify-key could not be found.';
            }
        } catch (\Throwable $e) {
            $durationMs = (int) round((microtime(true) - $startTime) * 1000);

            if ($this->apiDebugEnabled) {
                $this->lastApiInspect = [
                    'timestamp' => now()->format('H:i:s.v'),
                    'status' => 500,
                    'successful' => false,
                    'duration_ms' => $durationMs,
                    'request' => [
                        'method' => 'POST',
                        'url' => $fullEndpoint,
                        'payload' => ['api_key' => substr($this->apiKeyInput, 0, 6) . '...***'],
                    ],
                    'response' => [
                        'exception' => get_class($e),
                        'message' => $e->getMessage(),
                    ],
                    'error' => $e->getMessage(),
                ];
            }

            $this->apiErrorMessage = 'Connection to API server failed: ' . $e->getMessage();
        }
    }
    //------------------------------------------------------------------------------------------------------------

    public function loadAvailableLocales()
    {
        $this->availableLocales = DB::table($this->languagesTable)->where('code', '!=', $this->baseLocaleIso)->pluck('name', 'code')->toArray();
    }
    //------------------------------------------------------------------------------------------------------------

    public function loadIso($iso)
    {
        $path = lang_path("{$iso}.json");
        return File::exists($path) ? json_decode(File::get($path), true) : [];
    }
    //------------------------------------------------------------------------------------------------------------

    public function saveKey($key, $newText)
    {
        $this->targetLanguageData[$key] = bin2hex($newText);
        $this->persistData();
    }
    //------------------------------------------------------------------------------------------------------------

    private function persistData()
    {
        if (empty($this->targetLocaleIso)) {
            return;
        }

        $path = lang_path($this->targetLocaleIso . '.json');
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        File::put($path, json_encode($this->targetLanguageData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        Cache::forget("lang_json_{$this->targetLocaleIso}");
    }
    //------------------------------------------------------------------------------------------------------------

    public function requestTranslation($hexKey, $autoSave = true)
    {
        $this->lastRequestQuotaExceeded = false;

        if (!$this->autoTranslateEnabled) {
            return;
        }

        $apiKey = session('UI_TRANSLATION_HUB_API_KEY');
        if (empty($apiKey)) {
            $configData = $this->readHubConfig();
            $apiKey = $configData['api_key'] ?? '';
        }

        $hexKey = (string) $hexKey;

        $payloadData = [
            'api_key' => $apiKey,
            'from_code' => $this->baseLocaleIso,
            'to_code' => $this->targetLocaleIso,
            'source_hex' => $hexKey,
        ];

        $startTime = microtime(true);
        $fullEndpoint = rtrim($this->apiUrl, '/') . '/translate';

        try {
            $response = Http::timeout(30)->acceptJson()->asJson()->post($fullEndpoint, $payloadData);

            $durationMs = (int) round((microtime(true) - $startTime) * 1000);
            $httpCode = $response->status();
            $responseData = $response->json() ?? ['raw' => $response->body()];

            if ($this->apiDebugEnabled) {
                $maskedPayload = $payloadData;
                if (isset($maskedPayload['api_key'])) {
                    $maskedPayload['api_key'] = substr($maskedPayload['api_key'], 0, 6) . '...***';
                }

                $this->lastApiInspect = [
                    'timestamp' => now()->format('H:i:s.v'),
                    'status' => $httpCode,
                    'successful' => $response->successful(),
                    'duration_ms' => $durationMs,
                    'request' => [
                        'method' => 'POST',
                        'url' => $fullEndpoint,
                        'payload' => $maskedPayload,
                    ],
                    'response' => $responseData,
                    'error' => $response->failed() ? "HTTP Error {$httpCode}" : null,
                ];
            }

            if ($httpCode === 402 || (($responseData['code'] ?? '') === 'QUOTA_EXCEEDED')) {
                $this->lastRequestQuotaExceeded = true;
                $this->quotaErrorMessage = (string) ($responseData['error'] ?? __t('Quota exceeded. Please top up your balance.'));
                $this->wordBalance = 0;

                $configData = $this->readHubConfig();
                $configData['last_known_quota'] = 0;
                $configData['status'] = 'quota_exceeded';
                $this->writeHubConfig($configData);

                $this->disableApi();
                $this->showQuotaModal = true;
                return;
            }

            if ($response->successful() && isset($responseData['translation_hex'])) {
                $this->targetLanguageData[$hexKey] = (string) $responseData['translation_hex'];
                $this->batchCharsTranslated += mb_strlen((string) hex2bin($hexKey));

                if ($autoSave) {
                    $this->persistData();
                }

                $remaining = $responseData['remaining_balance'] ?? null;
                if ($remaining !== null) {
                    $remaining = (int) $remaining;
                    $this->wordBalance = $remaining;

                    $configData = $this->readHubConfig();
                    $configData['last_known_quota'] = $remaining;
                    if ($remaining <= 0) {
                        $configData['status'] = 'quota_exceeded';
                        $this->writeHubConfig($configData);
                        $this->disableApi();
                    } else {
                        $this->writeHubConfig($configData);
                    }
                }
            }
        } catch (\Throwable $e) {
            $durationMs = (int) round((microtime(true) - $startTime) * 1000);

            if ($this->apiDebugEnabled) {
                $this->lastApiInspect = [
                    'timestamp' => now()->format('H:i:s'),
                    'status' => 0,
                    'successful' => false,
                    'duration_ms' => $durationMs,
                    'request' => [
                        'method' => 'POST',
                        'url' => $fullEndpoint,
                        'payload' => $payloadData,
                    ],
                    'response' => null,
                    'error' => $e->getMessage(),
                ];
            }
        }
    }

    public function updatedTargetLocaleIso()
    {
        if ($this->targetLocaleIso === 'ADD_NEW_LOCALE') {
            $this->showAddForm = true;
            $this->targetLocaleIso = $this->baseLocaleIso;
            return;
        }

        $this->targetLanguageData = $this->loadIso($this->targetLocaleIso);
    }
    //------------------------------------------------------------------------------------------------------------

    public function startTranslateAll()
    {
        $this->missingQueue = [];
        $this->failedQueue = [];
        $this->retryPasses = 0;
        $this->retryTotalCount = 0;

        foreach ($this->baseLanguageData as $hexKey => $value) {
            $hexKey = (string) $hexKey;
            if (empty($this->targetLanguageData[$hexKey])) {
                $this->missingQueue[] = $hexKey;
            }
        }

        $this->totalQueueCount = count($this->missingQueue);
        $this->remainingTranslations = $this->totalQueueCount;
        $this->batchCharsTranslated = 0;

        if ($this->totalQueueCount > 0) {
            $this->isTranslatingAll = true;
            $this->dispatch('process-next');
        }
    }

    #[On('process-next')]
    public function processNextQueueItem()
    {
        if (!$this->isTranslatingAll) {
            return;
        }

        if (empty($this->missingQueue) || !$this->autoTranslateEnabled) {
            $this->finishBatchTranslation();
            return;
        }

        $hexKey = (string) array_shift($this->missingQueue);

        $this->requestTranslation($hexKey, false);

        if ($this->lastRequestQuotaExceeded || !$this->autoTranslateEnabled) {
            $this->finishBatchTranslation();
            return;
        }

        if (empty($this->targetLanguageData[$hexKey])) {
            $this->failedQueue[] = $hexKey;
        }

        $this->remainingTranslations = count($this->missingQueue);

        if ($this->remainingTranslations > 0 && $this->autoTranslateEnabled) {
            $this->dispatch('process-next');
        } else {
            $this->finishBatchTranslation();
        }
    }

    private function finishBatchTranslation()
    {
        if (!empty($this->failedQueue) && $this->retryPasses < 3 && $this->autoTranslateEnabled) {
            $this->retryPasses++;
            $this->missingQueue = $this->failedQueue;
            $this->failedQueue = [];
            $this->retryTotalCount = count($this->missingQueue);
            $this->remainingTranslations = $this->retryTotalCount;
            $this->dispatch('process-next');
            return;
        }

        $this->persistData();

        $this->isTranslatingAll = false;
        $this->remainingTranslations = 0;
        $this->failedQueue = [];
        $this->retryPasses = 0;
        $this->retryTotalCount = 0;
    }
    //------------------------------------------------------------------------------------------------------------

    public function addNewLanguage()
    {
        $this->errorMessage = '';
        $iso = strtolower(trim($this->newLanguageIso));
        $name = trim($this->newLanguageName);

        if (empty($iso) || empty($name)) {
            $this->errorMessage = 'Please fill out all fields.';
            return;
        }

        if ($iso === $this->baseLocaleIso) {
            $this->errorMessage = 'ISO matches the base language.';
            return;
        }

        $exists = DB::table($this->languagesTable)->where('code', $iso)->exists();

        if ($exists) {
            $this->errorMessage = 'ISO already exists.';
            return;
        }

        DB::table($this->languagesTable)->insert([
            'name' => $name,
            'code' => $iso,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->newLanguageName = '';
        $this->newLanguageIso = '';
        $this->showAddForm = false;

        $this->loadAvailableLocales();
        $this->targetLocaleIso = $iso;
        $this->targetLanguageData = $this->loadIso($iso);
    }
    //------------------------------------------------------------------------------------------------------------

    public function deleteIndex($hexKey)
    {
        $langPath = lang_path();
        if (!File::exists($langPath)) {
            return;
        }

        $files = File::files($langPath);
        foreach ($files as $file) {
            if ($file->getExtension() === 'json' && $file->getFilename() !== 'hub-config.json') {
                $locale = $file->getFilenameWithoutExtension();
                $path = $file->getPathname();

                if (File::exists($path)) {
                    $data = json_decode(File::get($path), true) ?? [];
                    if (isset($data[$hexKey])) {
                        unset($data[$hexKey]);
                        File::put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                        Cache::forget("lang_json_{$locale}");
                    }
                }
            }
        }

        $this->baseLanguageData = $this->loadIso($this->baseLocaleIso);
        $this->targetLanguageData = $this->targetLocaleIso ? $this->loadIso($this->targetLocaleIso) : [];
    }
    //------------------------------------------------------------------------------------------------------------
};
?>

<div class="relative space-y-6">
    {{-- Cloud / Autotranslate Banner --}}
    <div wire:key="cloud-banner-{{ (int) $autoTranslateEnabled }}-{{ (string) $wordBalance }}"
        class="flex justify-between items-center gap-4 p-3 rounded-sm border transition-colors duration-200 {{ $autoTranslateEnabled ? 'bg-emerald-500/10 border-emerald-500/40 text-emerald-400' : 'bg-amber-500/10 border-amber-500/40 text-amber-400' }}">
        <div class="flex items-center gap-3">
            <label class="relative inline-flex items-center cursor-pointer select-none">
                <input type="checkbox"
                    wire:key="cloud-toggle-input-{{ (int) $autoTranslateEnabled }}"
                    wire:click="toggleApi"
                    @checked($autoTranslateEnabled)
                    class="sr-only peer">
                <div
                    class="w-8 h-4 rounded-full transition-colors relative after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:rounded-full after:h-3 after:w-3 after:transition-all {{ $autoTranslateEnabled ? 'bg-emerald-500 after:translate-x-full' : 'bg-amber-500 after:translate-x-0' }}">
                </div>
                <span class="ml-2 text-[10px] font-black uppercase tracking-wider {{ $autoTranslateEnabled ? 'text-emerald-400' : 'text-amber-400' }}">
                    {{ $autoTranslateEnabled ? 'Cloud Translation Active' : 'Cloud Translation Inactive (Setup Required)' }}
                </span>
            </label>

            <button type="button" wire:click="openApiKeyModal"
                class="text-[10px] font-bold uppercase underline underline-offset-2 text-slate-400 hover:text-white transition-colors cursor-pointer">
                {{ __t('API Key') }}
            </button>
        </div>

        <div class="flex items-center gap-3">
            @if ($autoTranslateEnabled)
                <span class="text-[10px] font-bold uppercase text-slate-400">
                    {{ __t('Remaining chars:') }}
                    <span class="text-emerald-400 font-mono font-black ml-1 text-lg">{{ $wordBalance }}</span>
                </span>
            @else
                <span class="text-[10px] italic text-amber-400">
                    {{ __t('Connect your L7 Translation Hub Account to unlock Cloud Features.') }}
                </span>
                <a href="{{ rtrim($apiUrl, '/') }}/register" target="_blank" rel="noopener noreferrer"
                    class="shrink-0 text-[10px] font-black uppercase px-2.5 py-1 rounded-sm bg-amber-500 hover:bg-amber-400 text-slate-950 transition-colors">
                    {{ __t('Get free 15k chars on register') }} &rarr;
                </a>
            @endif
        </div>
    </div>

    {{-- Header & Target Locale Controls --}}
    <div class="flex flex-wrap items-center justify-between gap-4 p-4 rounded-sm border border-slate-700/70 bg-slate-900/60">
        <div>
            <h2 class="text-base font-black uppercase tracking-wider text-white">
                {{ __t('Translation Keys') }}
            </h2>
            <p class="text-xs text-slate-400">
                {{ __t('Base locale:') }} <span class="font-mono uppercase text-slate-200">{{ $baseLocaleIso }}</span>
                &middot; {{ count($baseLanguageData) }} {{ __t('keys') }}
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <select wire:model.live="targetLocaleIso"
                class="text-xs px-3 py-2 rounded-sm border border-slate-700 bg-slate-950 text-slate-100 focus:border-indigo-500 focus:outline-none">
                @foreach ($availableLocales as $code => $name)
                    <option value="{{ $code }}">{{ $name }} ({{ $code }})</option>
                @endforeach
                <option value="ADD_NEW_LOCALE">+ {{ __t('Add new language') }}</option>
            </select>

            <button type="button" wire:click="startTranslateAll"
                @disabled(!$autoTranslateEnabled || $isTranslatingAll)
                class="text-[10px] font-black uppercase px-3 py-2 rounded-sm bg-indigo-600 hover:bg-indigo-500 disabled:opacity-40 text-white transition-colors cursor-pointer">
                {{ __t('Translate Missing') }}
            </button>
        </div>
    </div>

    {{-- Search & Filter --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <input type="text" wire:model.live.debounce.250ms="search"
            placeholder="{{ __t('Search source or translation...') }}"
            class="text-xs px-3 py-2 rounded-sm border border-slate-700 bg-slate-950 text-slate-100 focus:border-indigo-500 focus:outline-none w-full sm:w-80" />

        <div class="flex items-center gap-1">
            @foreach (['all' => 'All', 'missing' => 'Missing', 'translated' => 'Translated'] as $mode => $label)
                <button type="button" wire:click="$set('filter', '{{ $mode }}')"
                    class="text-[10px] font-bold uppercase px-3 py-1.5 rounded-sm border transition-colors cursor-pointer {{ $filter === $mode ? 'bg-indigo-600 border-indigo-500 text-white' : 'bg-slate-900 border-slate-700 text-slate-400 hover:text-white' }}">
                    {{ __t($label) }}
                </button>
            @endforeach
        </div>
    </div>

    {{-- Translation Table --}}
    <div class="overflow-x-auto rounded-sm border border-night-border-hard dark:border-night-border-soft">
        <table class="w-full text-left border-collapse text-xs">
            <thead class="bg-night-casts text-night-text uppercase text-[10px] tracking-wider">
                <tr>
                    <th class="p-3 border-b border-night-border-hard dark:border-night-border-soft">
                        {{ __t('Source') }} ({{ $baseLocaleIso }})
                    </th>
                    <th class="p-3 border-b border-night-border-hard dark:border-night-border-soft w-36 text-right">
                        {{ __t('Actions') }}
                    </th>
                </tr>
            </thead>
            @forelse ($baseLanguageData as $hexKey => $baseHexValue)
                @php
                    $hexKey = (string) $hexKey;
                    $sourceText = (string) hex2bin($hexKey);
                    $targetHex = $targetLanguageData[$hexKey] ?? '';
                    $targetText = !empty($targetHex) ? (string) hex2bin($targetHex) : '';
                    $isMissing = $targetText === '';

                    if ($filter === 'missing' && !$isMissing) {
                        continue;
                    }
                    if ($filter === 'translated' && $isMissing) {
                        continue;
                    }
                    if ($search !== '' && !str_contains(mb_strtolower($sourceText), mb_strtolower($search)) && !str_contains(mb_strtolower($targetText), mb_strtolower($search))) {
                        continue;
                    }
                @endphp
                <tbody wire:key="group-{{ $hexKey }}" class="divide-y-0 border-b border-night-border-hard dark:border-night-border-soft bg-night-void/50 hover:bg-night-flare/40">
                    <tr>
                        <td class="pt-3 px-3 pb-1.5 align-top text-night-text font-mono break-words">
                            {{ $sourceText }}
                        </td>
                        <td class="pt-3 px-3 pb-1.5 align-top text-right whitespace-nowrap">
                            <button type="button" wire:click="requestTranslation('{{ $hexKey }}')"
                                @disabled(!$autoTranslateEnabled)
                                class="text-[10px] font-bold uppercase px-2 py-1 rounded-sm bg-night-casts hover:bg-state-primary disabled:opacity-40 text-white transition-colors cursor-pointer">
                                {{ __t('Auto') }}
                            </button>
                            <button type="button" wire:click="deleteIndex('{{ $hexKey }}')"
                                class="text-[10px] font-bold uppercase px-2 py-1 rounded-sm bg-state-error/20 hover:bg-state-error text-state-error hover:text-white transition-colors cursor-pointer ml-1">
                                {{ __t('Del') }}
                            </button>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="2" class="pt-0 px-3 pb-3">
                            <label class="sr-only" for="target-{{ $targetLocaleIso }}-{{ $hexKey }}">
                                {{ __t('Translation') }} ({{ $targetLocaleIso ?? '-' }})
                            </label>
                            <textarea
                                id="target-{{ $targetLocaleIso }}-{{ $hexKey }}"
                                wire:key="textarea-{{ $targetLocaleIso }}-{{ $hexKey }}"
                                rows="2"
                                x-on:change="$wire.saveKey('{{ $hexKey }}', $event.target.value)"
                                class="w-full px-2.5 py-2 rounded-sm border bg-night-canvas text-night-text font-sans text-xs leading-relaxed resize-y focus:border-state-primary focus:outline-none {{ $isMissing ? 'border-state-warning/60' : 'border-night-border-hard dark:border-night-border-soft' }}">{{ $targetText }}</textarea>
                        </td>
                    </tr>
                </tbody>
            @empty
                <tbody>
                    <tr>
                        <td colspan="2" class="p-6 text-center text-night-text">
                            {{ __t('No translation keys found.') }}
                        </td>
                    </tr>
                </tbody>
            @endforelse
        </table>
    </div>


    {{-- API Radar / Debug Panel --}}
    @if ($apiDebugEnabled && $lastApiInspect)
        <div class="p-3 rounded-sm border border-slate-700 bg-slate-950 text-[11px] font-mono text-slate-300 overflow-x-auto">
            <div class="text-[10px] font-black uppercase text-indigo-400 mb-1">API Radar</div>
            <pre>{{ json_encode($lastApiInspect, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
        </div>
    @endif

{{-- Batch Progress Modal --}}
    @if ($isTranslatingAll)
        @php
            $doneCount = max(0, $totalQueueCount - $remainingTranslations);
            $progressPercent = $totalQueueCount > 0 ? min(100, (int) round(($doneCount / $totalQueueCount) * 100)) : 0;
        @endphp
        <div wire:key="batch-modal" class="fixed inset-0 z-50 flex items-center justify-center backdrop p-4">
            <div class="bg-night-canvas border border-night-border-hard dark:border-night-border-soft rounded-sm w-full max-w-md p-6 shadow-2xl">
                <div class="flex items-center justify-between gap-2 mb-2">
                    <div class="text-sm font-black uppercase tracking-wider text-white">
                        {{ __t('Translating missing keys...') }}
                    </div>
                    <span class="text-xs font-mono font-bold text-state-primary">
                        {{ $progressPercent }}%
                    </span>
                </div>

                <p class="text-xs text-night-text mb-3">
                    {{ __t('Remaining:') }} <span class="font-mono font-bold text-state-ok">{{ $remainingTranslations }}</span>
                    / {{ $totalQueueCount }}
                    &middot; {{ __t('Chars:') }} <span class="font-mono">{{ $batchCharsTranslated }}</span>
                </p>

                <div class="w-full h-2 rounded-sm bg-night-void border border-night-border-hard dark:border-night-border-soft overflow-hidden mb-5">
                    <div class="h-full bg-state-primary transition-all duration-300"
                        style="width: {{ $progressPercent }}%">
                    </div>
                </div>

                <div class="flex justify-end">
                    <button type="button" wire:click="$set('isTranslatingAll', false)"
                        class="text-[10px] font-bold px-3 py-2 rounded-sm uppercase bg-night-casts hover:bg-night-flare border border-night-border-hard dark:border-night-border-soft text-white cursor-pointer">
                        {{ __t('Stop') }}
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- Add Language Modal --}}
    @if ($showAddForm)
        <div wire:key="add-lang-modal" class="fixed inset-0 z-50 flex items-center justify-center bg-[#010413]/85 backdrop-blur-xs p-4">
            <div class="bg-slate-900 border border-slate-700 rounded-sm w-full max-w-md p-6 shadow-2xl">
                <div class="text-sm font-black uppercase tracking-wider text-white mb-4">
                    {{ __t('Add new language') }}
                </div>
                <div class="space-y-3 mb-4">
                    <input type="text" wire:model="newLanguageName" placeholder="German"
                        class="w-full text-xs px-3 py-2 rounded-sm border border-slate-700 bg-slate-950 text-white" />
                    <input type="text" wire:model="newLanguageIso" placeholder="de"
                        class="w-full text-xs px-3 py-2 rounded-sm border border-slate-700 bg-slate-950 text-white" />
                    @if ($errorMessage)
                        <div class="text-[10px] text-rose-400 font-bold uppercase">{{ $errorMessage }}</div>
                    @endif
                </div>
                <div class="flex justify-end gap-2">
                    <button type="button" wire:click="$set('showAddForm', false)"
                        class="text-[10px] font-bold px-3 py-2 rounded-sm uppercase bg-slate-800 text-white cursor-pointer">
                        {{ __t('Cancel') }}
                    </button>
                    <button type="button" wire:click="addNewLanguage"
                        class="text-[10px] font-bold px-4 py-2 rounded-sm uppercase bg-indigo-600 text-white cursor-pointer">
                        {{ __t('Save') }}
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- Quota Exceeded Warning Modal --}}
    @if ($showQuotaModal)
        <div wire:key="quota-modal" class="fixed inset-0 z-50 flex items-center justify-center bg-[#010413]/85 backdrop-blur-xs p-4">
            <div class="bg-slate-900 border border-rose-500/60 rounded-sm w-full max-w-md p-6 shadow-2xl font-sans">
                <div class="flex items-center gap-2 text-sm font-black uppercase tracking-wider text-rose-400 mb-2">
                    <span>⚠️</span>
                    <span>{{ __t('Cloud Quota Exceeded') }}</span>
                </div>

                <p class="text-xs text-slate-100 mb-3 leading-relaxed">
                    {{ $quotaErrorMessage ?: __t('Your character balance is insufficient or depleted. Cloud translation has been automatically disabled.') }}
                </p>

                <p class="text-[11px] text-slate-400 mb-5 leading-relaxed">
                    {{ __t('Cloud translation was automatically turned off to prevent further failed requests. Top up your balance and reconnect your API key when ready.') }}
                </p>

                <div class="flex justify-end gap-2 pt-3 border-t border-slate-700">
                    <button type="button" wire:click="$set('showQuotaModal', false)"
                        class="text-[10px] font-bold px-3 py-2 rounded-sm uppercase bg-slate-800 hover:bg-slate-700 text-white transition-colors cursor-pointer">
                        {{ __t('Close') }}
                    </button>
                    <button type="button" wire:click="openApiKeyModal"
                        class="text-[10px] font-bold px-4 py-2 rounded-sm uppercase bg-indigo-600 hover:bg-indigo-500 text-white transition-colors shadow-sm cursor-pointer">
                        {{ __t('API Key / Top Up') }}
                    </button>
                </div>
            </div>
        </div>
    @endif

    {{-- API Key Modal --}}
    @if ($showApiKeyModal)
        <div wire:key="api-key-modal" class="fixed inset-0 z-50 flex items-center justify-center bg-[#010413]/80 backdrop-blur-xs p-4">
            <div class="bg-slate-900 border border-slate-700 rounded-sm w-full max-w-md p-6 shadow-2xl font-sans">
                <div class="text-sm font-black uppercase tracking-wider text-white mb-2">
                    {{ __t('L7 Translation Hub Cloud-Setup') }}
                </div>

                <p class="text-[11px] text-slate-400 mb-4 leading-relaxed">
                    {{ __t('Enter your API Key to enable automatic cloud translation.') }}
                </p>

                <div class="mb-5 p-3 rounded-sm bg-slate-950 border border-slate-700 flex items-center justify-between gap-3">
                    <div class="flex flex-col">
                        <span class="text-[10px] font-bold text-white uppercase">{{ __t("Don't have a Key?") }}</span>
                        <span class="text-[9px] text-slate-400">{{ __t('Register for Free & Secure Your Quota.') }}</span>
                    </div>
                    <a href="{{ rtrim($apiUrl, '/') }}/register" target="_blank" rel="noopener noreferrer"
                        class="shrink-0 text-[10px] font-black uppercase px-3 py-1.5 rounded-sm bg-indigo-600 hover:bg-indigo-500 text-white transition-colors shadow-sm">
                        &rarr; {{ __t('Get Free Key') }}
                    </a>
                </div>

                <div class="flex flex-col gap-1 mb-5">
                    <label class="text-[9px] font-bold uppercase text-slate-400">{{ __t('Your API Key') }}</label>
                    <input type="password" wire:model="apiKeyInput" placeholder="l7_live_..."
                        class="text-xs px-3 py-2 rounded-sm border border-slate-700 bg-slate-950 text-slate-100 focus:border-indigo-500 focus:outline-none w-full" />
                    @if ($apiErrorMessage)
                        <span class="text-[10px] text-rose-400 font-bold uppercase mt-1">⚠️ {{ $apiErrorMessage }}</span>
                    @endif
                </div>

                <div class="flex justify-end gap-2 pt-3 border-t border-slate-700">
                    <button type="button" wire:click="$set('showApiKeyModal', false)"
                        class="text-[10px] font-bold px-3 py-2 rounded-sm uppercase bg-slate-800 hover:bg-slate-700 text-white transition-colors cursor-pointer">
                        {{ __t('Cancel') }}
                    </button>
                    <button type="button" wire:click="verifyAndEnableApi"
                        class="text-[10px] font-bold px-4 py-2 rounded-sm uppercase bg-indigo-600 hover:bg-indigo-500 text-white transition-colors shadow-sm cursor-pointer">
                        {{ __t('Verify & Enable') }}
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
