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

<div class="relative">
    {{-- Cloud / Autotranslate Banner --}}
    <div wire:key="cloud-banner-{{ (int) $autoTranslateEnabled }}-{{ (string) $wordBalance }}"
        class="flex justify-between items-center gap-4 mb-8 p-3 rounded-sm border transition-colors duration-200 {{ $autoTranslateEnabled ? 'bg-[#10b981]/10 border-[#10b981]/40 text-[#10b981]' : 'bg-[#f59e0b]/10 border-[#f59e0b]/40 text-[#f59e0b]' }}">
        <div class="flex items-center gap-3">
            <label class="relative inline-flex items-center cursor-pointer select-none">
                <input type="checkbox"
                    wire:key="cloud-toggle-input-{{ (int) $autoTranslateEnabled }}"
                    wire:click="toggleApi"
                    @checked($autoTranslateEnabled)
                    class="sr-only peer">
                <div
                    class="w-8 h-4 rounded-full transition-colors relative after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:rounded-full after:h-3 after:w-3 after:transition-all {{ $autoTranslateEnabled ? 'bg-[#10b981] after:translate-x-full' : 'bg-[#f59e0b] after:translate-x-0' }}">
                </div>
                <span class="ml-2 text-[10px] font-black uppercase tracking-wider {{ $autoTranslateEnabled ? 'text-[#10b981]' : 'text-[#f59e0b]' }}">
                    {{ $autoTranslateEnabled ? 'Cloud Translation Active' : 'Cloud Translation Inactive (Setup Required)' }}
                </span>
            </label>

            <button type="button" wire:click="openApiKeyModal"
                class="text-[10px] font-bold uppercase underline underline-offset-2 text-[#9da4af] hover:text-white transition-colors cursor-pointer">
                {{ __t('API Key') }}
            </button>
        </div>

        <div class="flex items-center gap-3">
            @if ($autoTranslateEnabled)
                <span class="text-[10px] font-bold uppercase text-[#9da4af]">
                    Remaining chars: <span
                        class="text-[#10b981] font-mono font-black ml-1 text-lg">{{ $wordBalance }}</span>
                </span>
            @else
                <span class="text-[10px] italic text-[#f59e0b]">
                    {{ __t('Connect your L7 Translation Hub Account to unlock Cloud Features.') }}
                </span>
                <a href="{{ rtrim($apiUrl, '/') }}/register" target="_blank" rel="noopener noreferrer"
                    class="shrink-0 text-[10px] font-black uppercase px-2.5 py-1 rounded-sm bg-[#f59e0b] hover:bg-amber-400 text-[#080e20] transition-colors">
                    {{ __t('Get free 15k chars on register') }} &rarr;
                </a>
            @endif
        </div>
    </div>

    {{-- Quota Exceeded Warning Modal --}}
    @if ($showQuotaModal)
        <div wire:key="quota-modal" class="fixed inset-0 z-50 flex items-center justify-center bg-[#010413]/85 backdrop-blur-xs p-4">
            <div class="bg-[#161426] border border-[#f43f5e]/60 rounded-sm w-full max-w-md p-6 shadow-2xl font-sans">
                <div class="flex items-center gap-2 text-sm font-black uppercase tracking-wider text-[#f43f5e] mb-2">
                    <span>⚠️</span>
                    <span>{{ __t('Cloud Quota Exceeded') }}</span>
                </div>

                <p class="text-xs text-[#f8fafc] mb-3 leading-relaxed">
                    {{ $quotaErrorMessage ?: __t('Your character balance is insufficient or depleted. Cloud translation has been automatically disabled.') }}
                </p>

                <p class="text-[11px] text-[#9da4af] mb-5 leading-relaxed">
                    {{ __t('Cloud translation was automatically turned off to prevent further failed requests. Top up your balance and reconnect your API key when ready.') }}
                </p>

                <div class="flex justify-end gap-2 pt-3 border-t border-[#374151]">
                    <button type="button" wire:click="$set('showQuotaModal', false)"
                        class="text-[10px] font-bold px-3 py-2 rounded-sm uppercase bg-[#1c1a2e] hover:bg-[#374151] text-white transition-colors cursor-pointer">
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
        <div wire:key="api-key-modal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-xs p-4">
            <div class="bg-[#161426] border border-[#374151] rounded-sm w-full max-w-md p-6 shadow-2xl font-sans">
                <div class="text-sm font-black uppercase tracking-wider text-white mb-2">
                    {{ __t('L7 Translation Hub Cloud-Setup') }}
                </div>

                <p class="text-[11px] text-[#9da4af] mb-4 leading-relaxed">
                    {{ __t('Enter your API Key to enable automatic cloud translation.') }}
                </p>

                <div class="mb-5 p-3 rounded-sm bg-[#080e20] border border-[#374151] flex items-center justify-between gap-3">
                    <div class="flex flex-col">
                        <span class="text-[10px] font-bold text-white uppercase">{{ __t("Don't have a Key?") }}</span>
                        <span class="text-[9px] text-[#9da4af]">{{ __t('Register for Free & Secure Your Quota.') }}</span>
                    </div>
                    <a href="{{ rtrim($apiUrl, '/') }}/register" target="_blank" rel="noopener noreferrer"
                        class="link shrink-0 text-[10px] font-black uppercase px-3 py-1.5 rounded-sm bg-[#4f46e5] hover:bg-indigo-500 text-white transition-colors shadow-sm">
                        &rarr; {{ __t('Get Free Key') }}
                    </a>
                </div>

                <div class="flex flex-col gap-1 mb-5">
                    <label class="text-[9px] font-bold uppercase text-[#9da4af]">{{ __t('Your API Key') }}</label>
                    <input type="password" wire:model="apiKeyInput" placeholder="l7_live_..."
                        class="text-xs px-3 py-2 rounded-sm border border-[#374151] bg-[#0c0b16] text-[#f8fafc] focus:border-[#4f46e5] focus:outline-none w-full" />
                    @if ($apiErrorMessage)
                        <span class="text-[10px] text-[#f43f5e] font-bold uppercase mt-1">⚠️ {{ $apiErrorMessage }}</span>
                    @endif
                </div>

                <div class="flex justify-end gap-2 pt-3 border-t border-[#374151]">
                    <button type="button" wire:click="$set('showApiKeyModal', false)"
                        class="text-[10px] font-bold px-3 py-2 rounded-sm uppercase bg-[#1c1a2e] hover:bg-[#374151] text-white transition-colors cursor-pointer">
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
