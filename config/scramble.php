<?php

use Dedoc\Scramble\Http\Middleware\RestrictedDocsAccess;
use Dedoc\Scramble\OpenApiVersion;
use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;

return [
    /*
     * 掃描並產出文件之 API 路徑前綴。
     */
    'api_path' => 'api',

    'api_domain' => null,

    'export_path' => 'api.json',

    'cache' => [
        'key' => 'scramble.openapi',
        'store' => 'file',
    ],

    /*
     * 產出 OpenAPI 3.1 規格文件。
     */
    'openapi_version' => OpenApiVersion::V3_1,

    'info' => [
        'version' => env('API_VERSION', '1.0.0'),
        'description' => '企業採購多層簽核與 ERP 對帳中心對外 RESTful API（v1）。採購單端點採用 Laravel Sanctum Bearer Token 認證與物件層級權限控管（PurchaseOrderPolicy）；ERP 回呼端點採用 X-Webhook-Signature（HMAC-SHA256）驗簽與 event_id 冪等防重。',
    ],

    'ui' => [
        'title' => '企業採購多層簽核與 ERP 對帳中心 API 文件',
    ],

    'dev_tools' => [
        'enabled' => env('SCRAMBLE_DEV_TOOLS', false),
    ],

    'renderer' => 'elements',

    'renderers' => [
        'elements' => [
            'view' => 'scramble::docs',
            'theme' => 'light',
            'hideTryIt' => false,
            'hideSchemas' => false,
            'logo' => '',
            'tryItCredentialsPolicy' => 'include',
            'layout' => 'responsive',
            'router' => 'hash',
        ],
        'scalar' => [
            'view' => 'scramble::scalar',
            'cdn' => 'https://cdn.jsdelivr.net/npm/@scalar/api-reference',
            'theme' => 'laravel',
            'proxyUrl' => 'https://proxy.scalar.com',
            'darkMode' => false,
            'showDeveloperTools' => 'never',
            'agent' => ['disabled' => true],
            'credentials' => 'include',
        ],
        'fabric' => [
            'view' => 'scramble::fabric',
        ],
    ],

    'servers' => null,

    'enum_cases_description_strategy' => 'description',

    'enum_cases_names_strategy' => false,

    'enum_cases_auto_description_strategy' => false,

    'flatten_deep_query_parameters' => true,

    'middleware' => [
        'web',
        RestrictedDocsAccess::class,
    ],

    'extensions' => [],

    /*
     * 依路由 middleware 自動標記認證方式：
     * auth:sanctum 端點自動套用 HTTP Bearer Token，Webhook 端點自動標示為公開（改走 HMAC 簽章）。
     */
    'security_strategy' => MiddlewareAuthSecurityStrategy::class,
];
