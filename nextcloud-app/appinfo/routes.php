<?php

return [
    'routes' => [
        ['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
        // Conversation API
        ['name' => 'conversation#index',   'url' => '/api/conversations',              'verb' => 'GET'],
        ['name' => 'conversation#create',  'url' => '/api/conversations',              'verb' => 'POST'],
        ['name' => 'conversation#show',    'url' => '/api/conversations/{id}',          'verb' => 'GET'],
        ['name' => 'conversation#update',  'url' => '/api/conversations/{id}',          'verb' => 'PUT'],
        ['name' => 'conversation#destroy', 'url' => '/api/conversations/{id}',          'verb' => 'DELETE'],
        ['name' => 'conversation#message',   'url' => '/api/conversations/{id}/messages',  'verb' => 'POST'],
        ['name' => 'conversation#messageStream', 'url' => '/api/conversations/{id}/messages/stream', 'verb' => 'POST'],
        // Diagnostic SSE endpoint measured by the StreamingNotBuffered setup check.
        ['name' => 'streamProbe#probe', 'url' => '/api/stream-probe', 'verb' => 'GET'],
        ['name' => 'conversation#setModel',  'url' => '/api/conversations/{id}/model',      'verb' => 'PUT'],
        ['name' => 'conversation#thinking',  'url' => '/api/conversations/{id}/thinking',   'verb' => 'GET'],
        ['name' => 'conversation#duplicate', 'url' => '/api/conversations/{id}/duplicate', 'verb' => 'POST'],
        ['name' => 'conversation_stats#show', 'url' => '/api/conversations/{id}/stats',   'verb' => 'GET'],
        ['name' => 'conversation#search',    'url' => '/api/conversations/search',         'verb' => 'GET'],

        // Project API
        ['name' => 'project#index',      'url' => '/api/projects',                        'verb' => 'GET'],
        ['name' => 'project#create',     'url' => '/api/projects',                        'verb' => 'POST'],
        ['name' => 'project#show',       'url' => '/api/projects/{id}',                   'verb' => 'GET'],
        ['name' => 'project#update',     'url' => '/api/projects/{id}',                   'verb' => 'PUT'],
        ['name' => 'project#destroy',    'url' => '/api/projects/{id}',                   'verb' => 'DELETE'],
        ['name' => 'project#addPath',    'url' => '/api/projects/{id}/paths',             'verb' => 'POST'],
        ['name' => 'project#removePath', 'url' => '/api/projects/{id}/paths/{pathId}',    'verb' => 'DELETE'],

        // Project templates: copied into a new project, never linked to it.
        ['name' => 'project_template#index',         'url' => '/api/project-templates',                 'verb' => 'GET'],
        ['name' => 'project_template#create',        'url' => '/api/project-templates',                 'verb' => 'POST'],
        ['name' => 'project_template#update',        'url' => '/api/project-templates/{id}',            'verb' => 'PUT'],
        ['name' => 'project_template#destroy',       'url' => '/api/project-templates/{id}',            'verb' => 'DELETE'],
        ['name' => 'project_template#createProject', 'url' => '/api/project-templates/{id}/project',    'verb' => 'POST'],
        ['name' => 'project_template#adminIndex',    'url' => '/api/admin/project-templates',           'verb' => 'GET'],
        ['name' => 'project_template#adminCreate',   'url' => '/api/admin/project-templates',           'verb' => 'POST'],
        ['name' => 'project_template#adminUpdate',   'url' => '/api/admin/project-templates/{id}',      'verb' => 'PUT'],
        ['name' => 'project_template#adminDestroy',  'url' => '/api/admin/project-templates/{id}',      'verb' => 'DELETE'],

        // Prompt library: the caller's own prompts, plus instance prompts
        // that only admins write.
        ['name' => 'prompt#index',        'url' => '/api/prompts',             'verb' => 'GET'],
        ['name' => 'prompt#create',       'url' => '/api/prompts',             'verb' => 'POST'],
        ['name' => 'prompt#update',       'url' => '/api/prompts/{id}',        'verb' => 'PUT'],
        ['name' => 'prompt#destroy',      'url' => '/api/prompts/{id}',        'verb' => 'DELETE'],
        ['name' => 'prompt#adminIndex',   'url' => '/api/admin/prompts',       'verb' => 'GET'],
        ['name' => 'prompt#adminCreate',  'url' => '/api/admin/prompts',       'verb' => 'POST'],
        ['name' => 'prompt#adminUpdate',  'url' => '/api/admin/prompts/{id}',  'verb' => 'PUT'],
        ['name' => 'prompt#adminDestroy', 'url' => '/api/admin/prompts/{id}',  'verb' => 'DELETE'],

        // Sequences: tool chains the MCP server runs in one call. The caller's
        // own, plus the organization's read-only; `effective` is what the MCP
        // server reads (with an ETag). Admin routes for the organization's.
        ['name' => 'sequence#index',        'url' => '/api/sequences',                  'verb' => 'GET'],
        ['name' => 'sequence#catalog',      'url' => '/api/sequences/catalog',          'verb' => 'GET'],
        ['name' => 'sequence#effective',    'url' => '/api/sequences/effective',        'verb' => 'GET'],
        ['name' => 'sequence#create',       'url' => '/api/sequences',                  'verb' => 'POST'],
        ['name' => 'sequence#setBuiltin',   'url' => '/api/sequences/builtins/{slug}',  'verb' => 'PUT'],
        ['name' => 'sequence#update',       'url' => '/api/sequences/{id}',             'verb' => 'PUT'],
        ['name' => 'sequence#destroy',      'url' => '/api/sequences/{id}',             'verb' => 'DELETE'],
        ['name' => 'sequence#adminIndex',   'url' => '/api/admin/sequences',            'verb' => 'GET'],
        ['name' => 'sequence#adminCreate',  'url' => '/api/admin/sequences',            'verb' => 'POST'],
        ['name' => 'sequence#adminUpdate',  'url' => '/api/admin/sequences/{id}',       'verb' => 'PUT'],
        ['name' => 'sequence#adminDestroy', 'url' => '/api/admin/sequences/{id}',       'verb' => 'DELETE'],
        ['name' => 'sequence#adminPolicy',  'url' => '/api/admin/sequence-policy',      'verb' => 'PUT'],

        // Instance instructions, in front of every user's system prompt.
        ['name' => 'instructions#get',    'url' => '/api/admin/instructions',  'verb' => 'GET'],
        ['name' => 'instructions#update', 'url' => '/api/admin/instructions',  'verb' => 'PUT'],

        ['name' => 'chat#ask', 'url' => '/api/ask', 'verb' => 'POST'],
        ['name' => 'chat#chat', 'url' => '/api/chat', 'verb' => 'POST'],
        ['name' => 'chat#summarize', 'url' => '/api/summarize', 'verb' => 'POST'],
        ['name' => 'chat#analyzeFile', 'url' => '/api/analyze-file', 'verb' => 'POST'],
        ['name' => 'settings#save', 'url' => '/api/settings', 'verb' => 'POST'],
        ['name' => 'settings#get', 'url' => '/api/settings', 'verb' => 'GET'],
        ['name' => 'settings#saveAdmin', 'url' => '/api/admin/settings', 'verb' => 'POST'],
        ['name' => 'settings#nativeMcpStatus', 'url' => '/api/admin/native-mcp/status', 'verb' => 'GET'],

        // Schema-driven provider settings. The per-provider save endpoints take
        // {fieldId: value} pairs matching the schema each provider declares, so
        // adding a provider needs no new route.
        ['name' => 'provider_settings#index',       'url' => '/api/providers',                        'verb' => 'GET'],
        ['name' => 'provider_settings#update',      'url' => '/api/providers/{providerId}',           'verb' => 'POST'],
        ['name' => 'provider_settings#adminIndex',  'url' => '/api/admin/providers',                  'verb' => 'GET'],
        ['name' => 'provider_settings#adminUpdate', 'url' => '/api/admin/providers/{providerId}',     'verb' => 'POST'],
        ['name' => 'provider_settings#test',        'url' => '/api/admin/providers/{providerId}/test', 'verb' => 'POST'],
        // Schema-declared buttons (ProviderSettingsSchema::action()) — no stored value.
        ['name' => 'provider_settings#adminAction', 'url' => '/api/admin/providers/{providerId}/action/{actionId}', 'verb' => 'POST'],
        // Live health behind the status light on a provider card. The user-scope
        // route probes what that user actually gets, so the personal page shows
        // the same four states the admin page does.
        ['name' => 'provider_settings#status',      'url' => '/api/providers/{providerId}/status',       'verb' => 'GET'],
        ['name' => 'provider_settings#adminStatus', 'url' => '/api/admin/providers/{providerId}/status', 'verb' => 'GET'],
        // Backs the user/group pickers on the per-provider access lists.
        ['name' => 'provider_settings#principals',  'url' => '/api/admin/principals',                 'verb' => 'GET'],
        ['name' => 'occ#execute', 'url' => '/api/occ', 'verb' => 'POST'],
        // The setup checks and the doctor's required steps, for monitoring.
        ['name' => 'health#index', 'url' => '/api/admin/health', 'verb' => 'GET'],

        // Token usage as a CSV / JSON download: the caller's own, or (admin) anyone's.
        ['name' => 'usage_export#export',      'url' => '/api/usage/export',       'verb' => 'GET'],
        ['name' => 'usage_export#adminExport', 'url' => '/api/admin/usage/export', 'verb' => 'GET'],
        // Estimated cost of that usage, and the model pricing table it comes from.
        ['name' => 'usage_cost#cost',          'url' => '/api/usage/cost',         'verb' => 'GET'],
        ['name' => 'usage_cost#adminCost',     'url' => '/api/admin/usage/cost',   'verb' => 'GET'],
        ['name' => 'usage_cost#pricing',       'url' => '/api/admin/pricing',      'verb' => 'GET'],
        ['name' => 'usage_cost#setPricing',    'url' => '/api/admin/pricing',      'verb' => 'PUT'],
        ['name' => 'usage_cost#deletePricing', 'url' => '/api/admin/pricing',      'verb' => 'DELETE'],

        // MCP Server Admin API
        ['name' => 'mcp_server#index',   'url' => '/api/admin/mcp-servers',           'verb' => 'GET'],
        ['name' => 'mcp_server#create',  'url' => '/api/admin/mcp-servers',           'verb' => 'POST'],
        ['name' => 'mcp_server#update',  'url' => '/api/admin/mcp-servers/{id}',      'verb' => 'PUT'],
        ['name' => 'mcp_server#destroy', 'url' => '/api/admin/mcp-servers/{id}',      'verb' => 'DELETE'],
        ['name' => 'mcp_server#test',    'url' => '/api/admin/mcp-servers/{id}/test', 'verb' => 'POST'],
        ['name' => 'mcp_server#tools',         'url' => '/api/admin/mcp-servers/{id}/tools',          'verb' => 'GET'],
        ['name' => 'mcp_server#authorize',     'url' => '/api/admin/mcp-servers/{id}/oauth/authorize', 'verb' => 'POST'],
        ['name' => 'mcp_server#oauthCallback', 'url' => '/api/admin/mcp-servers/{id}/oauth/callback',  'verb' => 'GET'],
        // Fixed callback for pre-registered clients and the client metadata document;
        // the server is found by `state`. The document itself is public: the
        // authorization server fetches it.
        ['name' => 'mcp_server#oauthCallbackShared', 'url' => '/api/admin/mcp-servers/oauth/callback', 'verb' => 'GET'],
        ['name' => 'mcp_server#clientMetadata',      'url' => '/oauth/mcp-client',                    'verb' => 'GET'],

        // Cowork API (persistent scheduled AI tasks)
        // Manual batch runs: one operation over files and folders picked in Files.
        ['name' => 'batch_run#operations',        'url' => '/api/batch-runs/operations',           'verb' => 'GET'],
        ['name' => 'batch_run#index',             'url' => '/api/batch-runs',                      'verb' => 'GET'],
        ['name' => 'batch_run#create',            'url' => '/api/batch-runs',                      'verb' => 'POST'],
        ['name' => 'batch_run#show',              'url' => '/api/batch-runs/{id}',                 'verb' => 'GET'],
        ['name' => 'batch_run#cancel',            'url' => '/api/batch-runs/{id}/cancel',          'verb' => 'POST'],

        ['name' => 'coworker#index',              'url' => '/api/coworkers',                       'verb' => 'GET'],
        ['name' => 'coworker#create',             'url' => '/api/coworkers',                       'verb' => 'POST'],
        ['name' => 'coworker#templates',          'url' => '/api/coworkers/templates',             'verb' => 'GET'],
        ['name' => 'coworker#createFromTemplate', 'url' => '/api/coworkers/templates',             'verb' => 'POST'],
        ['name' => 'coworker#tools',              'url' => '/api/coworkers/tools',                 'verb' => 'GET'],
        ['name' => 'coworker#triggerPolicy',      'url' => '/api/coworkers/trigger-policy',        'verb' => 'GET'],
        ['name' => 'coworker#show',               'url' => '/api/coworkers/{id}',                  'verb' => 'GET'],
        ['name' => 'coworker#update',             'url' => '/api/coworkers/{id}',                  'verb' => 'PUT'],
        ['name' => 'coworker#destroy',            'url' => '/api/coworkers/{id}',                  'verb' => 'DELETE'],
        ['name' => 'coworker#pause',              'url' => '/api/coworkers/{id}/pause',            'verb' => 'POST'],
        ['name' => 'coworker#resume',             'url' => '/api/coworkers/{id}/resume',           'verb' => 'POST'],
        ['name' => 'coworker#enable',             'url' => '/api/coworkers/{id}/enable',           'verb' => 'POST'],
        ['name' => 'coworker#disable',            'url' => '/api/coworkers/{id}/disable',          'verb' => 'POST'],
        ['name' => 'coworker#run',                'url' => '/api/coworkers/{id}/run',              'verb' => 'POST'],
        ['name' => 'coworker#runs',               'url' => '/api/coworkers/{id}/runs',             'verb' => 'GET'],
        ['name' => 'coworker#runDetail',          'url' => '/api/coworkers/{id}/runs/{runId}',     'verb' => 'GET'],
        ['name' => 'coworker#stop',               'url' => '/api/coworkers/{id}/stop',             'verb' => 'POST'],
        ['name' => 'coworker#createTriggerUrl',   'url' => '/api/coworkers/{id}/trigger-url',      'verb' => 'POST'],
        ['name' => 'coworker#deleteTriggerUrl',   'url' => '/api/coworkers/{id}/trigger-url',      'verb' => 'DELETE'],
        ['name' => 'coworker_trigger#trigger',    'url' => '/api/coworkers/{id}/trigger',          'verb' => 'POST'],
        ['name' => 'coworker#adminTriggerPolicy', 'url' => '/api/admin/coworker-triggers',         'verb' => 'GET'],
        ['name' => 'coworker#setAdminTriggerPolicy', 'url' => '/api/admin/coworker-triggers',      'verb' => 'PUT'],
        ['name' => 'coworker#adminTemplates',     'url' => '/api/admin/coworker-templates',        'verb' => 'GET'],
        ['name' => 'coworker#publishTemplate',    'url' => '/api/admin/coworker-templates',        'verb' => 'POST'],
        ['name' => 'coworker#deleteTemplate',     'url' => '/api/admin/coworker-templates/{templateId}', 'verb' => 'DELETE'],
        ['name' => 'coworker#getDashboardCoworker', 'url' => '/api/dashboard/coworker-output',     'verb' => 'GET'],
        ['name' => 'coworker#setDashboardCoworker', 'url' => '/api/dashboard/coworker-output',     'verb' => 'PUT'],

        // File API
        ['name' => 'file#info',     'url' => '/api/files/info',     'verb' => 'GET'],
        ['name' => 'file#listDir',  'url' => '/api/files/list',     'verb' => 'GET'],
        ['name' => 'file#content',  'url' => '/api/files/content',  'verb' => 'GET'],
        ['name' => 'file#download', 'url' => '/api/files/download', 'verb' => 'GET'],
        ['name' => 'file#search',   'url' => '/api/files/search',   'verb' => 'GET'],
        ['name' => 'file#preview',  'url' => '/api/files/preview',  'verb' => 'GET'],
        ['name' => 'file#compress',    'url' => '/api/files/zip',      'verb' => 'POST'],
        ['name' => 'file#extract',     'url' => '/api/files/unzip',    'verb' => 'POST'],
        ['name' => 'file#listArchive', 'url' => '/api/files/zip/list', 'verb' => 'GET'],
    ],
];
